<?php

namespace App\Modules\Bibliography;

use Dagstuhl\Latex\Parser\LatexParser;
use Dagstuhl\Latex\Parser\ParseTreeNode;
use Dagstuhl\Latex\Parser\TreeNodes\ArgumentNode;
use Dagstuhl\Latex\Parser\TreeNodes\CommandNode;
use Dagstuhl\Latex\Parser\TreeNodes\CommentNode;
use Dagstuhl\Latex\Parser\TreeNodes\EnvelopeNode;
use Dagstuhl\Latex\Parser\TreeNodes\EnvironmentNode;
use Dagstuhl\Latex\Parser\TreeNodes\GroupNode;
use Dagstuhl\Latex\Parser\TreeNodes\MathNode;
use Dagstuhl\Latex\Parser\TreeNodes\VerbNode;
use Throwable;

/*
 * Every plausible tokenization of a LaTeX string.
 *
 * Where the commands, the balanced groups and the comments are is already answered by
 * Dagstuhl\Latex\Parser\LatexParser, so this class parses the input once, turns the
 * tree into an index keyed by byte offset, and keeps for itself only what is genuinely
 * ambiguous: which branch a conditional took, and how many arguments an unknown macro
 * swallowed.
 */
final class LatexTokenizer
{
    /*
     * ================================================================
     * Configuration
     * ================================================================
     */

    public const MACROS_BY_ARGUMENT_COUNT = EntryTokenizer::MACROS_BY_ARGUMENT_COUNT;

    /**
     * Number of possible interpretations of an unknown command.
     *
     * Four means:
     *   0 arguments
     *   1 argument
     *   2 arguments
     *   3 arguments
     */
    public const MAX_UNKNOWN_COMMAND_VARIANTS = 4;


    /*
     * ================================================================
     * Conditional commands
     * ================================================================
     */

    /**
     * Classic TeX82 conditional primitives.
     */
    public const TEX_CONDITIONALS = [
        '\if',
        '\ifcat',
        '\ifnum',
        '\ifdim',
        '\ifodd',
        '\ifvmode',
        '\ifhmode',
        '\ifmmode',
        '\ifinner',
        '\ifvoid',
        '\ifhbox',
        '\ifvbox',
        '\ifx',
        '\ifeof',
        '\iftrue',
        '\iffalse',
        '\ifcase',
    ];

    /**
     * e-TeX conditional primitives.
     */
    public const ETEX_CONDITIONALS = [
        '\ifdefined',
        '\ifcsname',
        '\iffontchar',
        '\ifincsname',
    ];

    /**
     * Common engine and package conditionals.
     *
     * Some of these are macros provided by packages such as iftex,
     * ifpdf and ifxetex, rather than actual engine primitives.
     */
    public const ENGINE_CONDITIONALS = [
        // pdfTeX / ifpdf
        '\ifpdf',
        '\ifPDFTeX',
        '\ifpdftex',

        // XeTeX / ifxetex / iftex
        '\ifxetex',
        '\ifXeTeX',
        '\ifXetex',

        // LuaTeX / ifluatex / iftex
        '\ifluatex',
        '\ifLuaTeX',
        '\ifLuaTeX',
        '\ifluatex',

        // e-TeX
        '\ifetex',

        // pTeX family
        '\ifptex',
        '\ifpTeX',
        '\ifuptex',
        '\ifupTeX',
        '\ifptexng',

        // Other engines
        '\ifvtex',
        '\ifVTeX',
        '\ifalephtex',
        '\ifTectonic',
    ];

    /**
     * All conditionals recognized by default.
     */
    public const CONDITIONALS = [
        ...self::TEX_CONDITIONALS,
        ...self::ETEX_CONDITIONALS,
        ...self::ENGINE_CONDITIONALS,
    ];

    /**
     * Commands that terminate or separate conditional branches.
     */
    public const CONDITIONAL_TERMINATORS = [
        '\else',
        '\fi',
        '\or',
    ];

    /**
     * Conditionals whose name is the whole condition.
     *
     * Two occurrences of one of these cannot resolve differently, so a branch chosen
     * for the first is imposed on the rest and the mixed readings never arise. A
     * conditional that takes a test -- \ifnum, \ifx, \ifcase -- shares nothing but
     * its name with the next occurrence and stays independent.
     */
    public const CORRELATED_CONDITIONALS = [
        '\ifvmode',
        '\ifhmode',
        '\ifmmode',
        '\ifinner',
        '\iftrue',
        '\iffalse',
        '\ifincsname',
        ...self::ENGINE_CONDITIONALS,
    ];

    /**
     * Conditionals whose branch is not a choice at all.
     */
    public const DETERMINED_CONDITIONALS = [
        '\iftrue' => 0,
        '\iffalse' => 1,
    ];

    /*
     * ================================================================
     * Public API
     * ================================================================
     */

    /**
     * Tokenize a string, returning all possible tokenizations.
     *
     * An input the parser rejects yields [], which an empty input does not: that
     * returns [[]], one tokenization holding no tokens.
     *
     * @param string   $input
     * @param string[] $additionalConditionals
     *
     * @return array<int, array<int, string>>
     */
    public static function tokenize(
        string $input,
        array $additionalConditionals = []
    ): array {
        $conditionals = array_unique([
            ...self::CONDITIONALS,
            ...$additionalConditionals,
        ]);

        try {
            $results = [];

            foreach (self::expandConditionals($input, $conditionals) as $variant) {
                foreach (self::tokenizeSingle($variant['source'], $variant['index']) as $tokenization) {
                    $results[] = $tokenization;
                }
            }

            return $results;
        }
        catch (Throwable $exception) {
            return [];
        }
    }


    /*
     * ================================================================
     * The index
     * ================================================================
     */

    /**
     * Parse one string and index its tree by byte offset.
     *
     * The offsets are into $source, which is what the tree serializes back to. That
     * is the input itself, except where the parser normalized carriage returns or
     * repaired an unbalanced group.
     *
     * @return array{source: string, index: array}
     */
    private static function index(string $input): array
    {
        $tree = (new LatexParser())->parse($input);

        $source = $tree->root->toLatex();

        $index = [
            'commands' => [],
            'groups' => [],
            'comments' => [],
            'verbs' => [],
        ];

        $end = self::indexNode($tree->root, 0, $index);

        if ($end !== strlen($source)) {
            throw new \LogicException('Parse tree length disagrees with its own serialization.');
        }

        ksort($index['commands']);

        return [ 'source' => $source, 'index' => $index ];
    }


    /**
     * Record one node and its descendants, returning the offset just past them.
     */
    private static function indexNode(ParseTreeNode $node, int $offset, array &$index): int
    {
        $end = $offset + strlen($node->toLatex());

        if ($node instanceof CommandNode) {
            $index['commands'][$offset] = [
                'name' => $node->getName(),
                'nameEnd' => $offset + strlen($node->getName()),
                'boundEnd' => $end,
                'fixed' => self::fixedEnd($node, $offset, $end),
            ];
        }
        elseif ($node instanceof ArgumentNode OR $node instanceof GroupNode) {
            $index['groups'][$offset] = $end;
        }
        elseif ($node instanceof CommentNode) {
            $index['comments'][$offset] = $end;
            return $end;
        }
        elseif ($node instanceof VerbNode) {
            $index['verbs'][$offset] = $end;
            return $end;
        }

        foreach ($node->getChildren() as $child) {
            $offset = self::indexNode($child, $offset, $index);
        }

        return $end;
    }


    /**
     * The single interpretation of a command that is not open to the arity rules.
     *
     * A math delimiter takes nothing, and the \begin and \end of an environment take
     * exactly what the parser bound to them -- the tree has already decided both, and
     * reading them as unknown macros would invent interpretations the typesetter
     * never had. This is the delimiters only: a command standing inside math or
     * inside an environment body is as open to the arity rules as any other.
     */
    private static function fixedEnd(CommandNode $node, int $offset, int $end): ?int
    {
        $parent = $node->parent;

        if (!$parent instanceof EnvelopeNode) {
            return NULL;
        }

        if ($parent->getOpening() !== $node AND $parent->getClosing() !== $node) {
            return NULL;
        }

        if ($parent instanceof MathNode) {
            return $offset + strlen($node->getName());
        }

        return $parent instanceof EnvironmentNode ? $end : NULL;
    }


    /*
     * ================================================================
     * Conditional expansion
     * ================================================================
     */

    /**
     * Generate every reachable reading of the conditionals.
     *
     * Each queue entry carries the branches already chosen, so a conditional whose
     * name is its whole condition is answered the same way throughout.
     *
     * @return array<int, array{source: string, index: array}>
     */
    private static function expandConditionals(
        string $input,
        array $conditionals
    ): array {
        $queue = [ [ 'text' => $input, 'choices' => [] ] ];
        $results = [];

        for ($head = 0; $head < count($queue); ++$head) {
            $choices = $queue[$head]['choices'];

            $parsed = self::index($queue[$head]['text']);
            $source = $parsed['source'];

            $conditional = self::findFirstConditional(
                self::commandList($parsed['index']),
                $conditionals
            );

            if ($conditional === NULL) {
                $results[] = $parsed;
                continue;
            }

            $prefix = substr($source, 0, $conditional['start']);
            $suffix = substr($source, $conditional['end']);

            $command = $conditional['command'];
            $count = count($conditional['branches']);

            /*
             * \unless inverts the test, so neither the determined branch nor an
             * earlier choice for the same name carries over to it.
             */
            $correlated = !$conditional['unless']
                && in_array($command, self::CORRELATED_CONDITIONALS, true);

            $wanted = range(0, $count - 1);

            if ($correlated) {
                if (isset(self::DETERMINED_CONDITIONALS[$command])
                    && self::DETERMINED_CONDITIONALS[$command] < $count) {
                    $wanted = [ self::DETERMINED_CONDITIONALS[$command] ];
                }
                elseif (isset($choices[$command])
                    && $choices[$command]['count'] === $count) {
                    $wanted = [ $choices[$command]['branch'] ];
                }
            }

            foreach ($wanted as $chosen) {
                [ $start, $end ] = $conditional['branches'][$chosen];

                $next = $choices;

                if ($correlated) {
                    $next[$command] = [ 'branch' => $chosen, 'count' => $count ];
                }

                $queue[] = [
                    'text' => $prefix . substr($source, $start, $end - $start) . $suffix,
                    'choices' => $next,
                ];
            }
        }

        return $results;
    }


    /**
     * The control sequences of one tree, in document order.
     *
     * Comments hold no commands, because their text never leaves the CommentNode,
     * and the active character ~ is not a control sequence however the parser models
     * it.
     *
     * @return array<int, array{command: string, offset: int, end: int}>
     */
    private static function commandList(array $index): array
    {
        $commands = [];

        foreach ($index['commands'] as $offset => $command) {
            if (!str_starts_with($command['name'], '\\')) {
                continue;
            }

            $commands[] = [
                'command' => $command['name'],
                'offset' => $offset,
                'end' => $command['nameEnd'],
            ];
        }

        return $commands;
    }


    /**
     * Find the first conditional expression.
     *
     * Nested conditionals are counted, so only the outermost \else, \or and \fi
     * commands are considered.
     *
     * @return array{
     *     start: int,
     *     end: int,
     *     command: string,
     *     unless: bool,
     *     branches: array<int, array{int, int}>
     * }|null
     */
    private static function findFirstConditional(
        array $commands,
        array $conditionals
    ): ?array {
        $depth = 0;

        $start = null;
        $branchStart = null;

        $branches = [];

        $opening = null;
        $unless = false;

        $isCase = false;
        $hasElse = false;

        foreach ($commands as $index => $token) {
            $command = $token['command'];
            $offset = $token['offset'];
            $commandEnd = $token['end'];

            /*
             * Look for the beginning of a conditional.
             */
            if ($depth === 0) {
                if (!in_array($command, $conditionals, true)) {
                    continue;
                }

                $start = $offset;
                $unless = false;

                /*
                 * Handle \unless\if...
                 *
                 * \unless belongs to the conditional opener and must disappear
                 * together with the conditional.
                 */
                if ($index > 0) {
                    $previous = $commands[$index - 1];

                    if (
                        $previous['command'] === '\unless'
                        && $previous['end'] === $offset
                    ) {
                        $start = $previous['offset'];
                        $unless = true;
                    }
                }

                $branchStart = $commandEnd;
                $depth = 1;

                $opening = $command;

                $isCase = ($command === '\ifcase');
                $hasElse = false;

                continue;
            }

            /*
             * Another conditional starts.
             */
            if (in_array($command, $conditionals, true)) {
                ++$depth;
                continue;
            }

            /*
             * End of a conditional.
             */
            if ($command === '\fi') {
                --$depth;

                if ($depth === 0) {
                    $branches[] = [
                        $branchStart,
                        $offset,
                    ];

                    /*
                     * An omitted \else implies an empty alternative.
                     */
                    if (!$hasElse) {
                        $branches[] = [
                            $offset,
                            $offset,
                        ];
                    }

                    return [
                        'start' => $start,
                        'end' => $commandEnd,
                        'command' => $opening,
                        'unless' => $unless,
                        'branches' => $branches,
                    ];
                }

                continue;
            }

            /*
             * Only separators belonging to the current outermost conditional are
             * relevant.
             */
            if ($depth !== 1) {
                continue;
            }

            if ($command === '\else') {
                $branches[] = [
                    $branchStart,
                    $offset,
                ];

                $branchStart = $commandEnd;
                $hasElse = true;
            } elseif ($isCase && $command === '\or') {
                $branches[] = [
                    $branchStart,
                    $offset,
                ];

                $branchStart = $commandEnd;
            }
        }

        /*
         * An unbalanced conditional is left untouched.
         */
        return null;
    }


    /*
     * ================================================================
     * Ordinary tokenization
     * ================================================================
     */

    /**
     * Tokenize one string whose conditionals are already resolved.
     *
     * @return array<int, array<int, string>>
     */
    private static function tokenizeSingle(string $source, array $index): array
    {
        $length = strlen($source);

        /*
         * Build command => arity lookup.
         */
        $knownMacros = [];

        foreach (self::MACROS_BY_ARGUMENT_COUNT as $arity => $macros) {
            foreach ($macros as $macro) {
                $knownMacros[$macro] = $arity;
            }
        }

        /*
         * Queue of partial tokenizations.
         */
        $queue = [
            [
                'offset' => 0,
                'tokens' => [],
            ],
        ];

        $results = [];

        for ($head = 0; $head < count($queue); ++$head) {
            $state = $queue[$head];

            $offset = $state['offset'];
            $tokens = $state['tokens'];

            /*
             * Finished tokenization.
             */
            if ($offset >= $length) {
                $results[] = $tokens;
                continue;
            }

            /*
             * 0. A comment or a \verb is one token. Nothing inside either reaches
             *    the page, and nothing inside either may reach past its own end.
             */
            $opaque = $index['comments'][$offset] ?? $index['verbs'][$offset] ?? NULL;

            if ($opaque !== NULL) {
                $queue[] = [
                    'offset' => $opaque,
                    'tokens' => [ ...$tokens, substr($source, $offset, $opaque - $offset) ],
                ];

                continue;
            }

            $remaining = substr($source, $offset);

            /*
             * 1. Sequence of letters.
             */
            if (preg_match('/\A[A-Za-z]+/', $remaining, $matches)) {
                $token = $matches[0];

                $queue[] = [
                    'offset' => $offset + strlen($token),
                    'tokens' => [...$tokens, $token],
                ];

                continue;
            }

            /*
             * 2. Sequence of digits.
             */
            if (preg_match('/\A[0-9]+/', $remaining, $matches)) {
                $token = $matches[0];

                $queue[] = [
                    'offset' => $offset + strlen($token),
                    'tokens' => [...$tokens, $token],
                ];

                continue;
            }

            /*
             * 3. LaTeX command.
             *
             *    The parser recognizes control symbols and the active character ~
             *    alike; only a control sequence takes arguments, and ~ falls through
             *    to rule 4 as the single character it prints.
             */
            $command = $index['commands'][$offset] ?? NULL;

            if ($command !== NULL && str_starts_with($command['name'], '\\')) {

                if ($command['fixed'] !== NULL) {
                    $end = $command['fixed'];

                    $queue[] = [
                        'offset' => $end,
                        'tokens' => [...$tokens, substr($source, $offset, $end - $offset)],
                    ];

                    continue;
                }

                $commandEnd = $command['nameEnd'];

                if (isset($knownMacros[$command['name']])) {
                    /*
                     * Known command: fixed arity.
                     */
                    $end = self::consumeArguments(
                        $source,
                        $index,
                        $commandEnd,
                        $knownMacros[$command['name']]
                    );

                    $queue[] = [
                        'offset' => $end,
                        'tokens' => [...$tokens, substr($source, $offset, $end - $offset)],
                    ];
                } else {
                    /*
                     * Unknown command: multiple interpretations.
                     */
                    $maxArguments = self::MAX_UNKNOWN_COMMAND_VARIANTS - 1;

                    $end = $commandEnd;

                    for ($arity = 0; $arity <= $maxArguments; ++$arity) {
                        $queue[] = [
                            'offset' => $end,
                            'tokens' => [...$tokens, substr($source, $offset, $end - $offset)],
                        ];

                        if ($arity < $maxArguments) {
                            $nextEnd = self::consumeArgument($source, $index, $end);

                            if ($nextEnd === $end) {
                                break;
                            }

                            $end = $nextEnd;
                        }
                    }
                }

                continue;
            }

            /*
             * 4. Single non-letter, non-digit character.
             */
            $token = $source[$offset];

            $queue[] = [
                'offset' => $offset + 1,
                'tokens' => [...$tokens, $token],
            ];
        }

        return $results;
    }


    /*
     * ================================================================
     * Argument consumption
     * ================================================================
     */

    /**
     * Consume up to $arity arguments.
     */
    private static function consumeArguments(
        string $source,
        array $index,
        int $offset,
        int $arity
    ): int {
        for ($i = 0; $i < $arity; ++$i) {
            $nextOffset = self::consumeArgument($source, $index, $offset);

            if ($nextOffset === $offset) {
                break;
            }

            $offset = $nextOffset;
        }

        return $offset;
    }


    /**
     * Consume exactly one argument, if possible.
     *
     * Argument types:
     *
     * 1. Optional whitespace and [...], then {...}.
     * 2. Optional whitespace and [...], then one digit.
     * 3. Whitespace and/or [...], then one character.
     *
     * The parser binds none of the undelimited forms -- \'e leaves the e a sibling --
     * so types 2 and 3 remain this class's own reading.
     */
    private static function consumeArgument(
        string $source,
        array $index,
        int $offset
    ): int {
        $length = strlen($source);

        $prefixEnd = self::consumeOptionalPrefix($source, $index, $offset);

        /*
         * Type 1: {...}
         */
        if ($prefixEnd < $length && $source[$prefixEnd] === '{') {
            $end = $index['groups'][$prefixEnd] ?? NULL;

            if ($end !== NULL) {
                return $end;
            }
        }

        /*
         * Type 2: one digit.
         */
        if ($prefixEnd < $length && ctype_digit($source[$prefixEnd])) {
            return $prefixEnd + 1;
        }

        /*
         * Type 3: a prefix that must be there, then one character.
         */
        $prefixEnd = self::consumeMandatoryPrefix($source, $index, $offset);

        if ($prefixEnd !== NULL && $prefixEnd < $length) {
            return $prefixEnd + 1;
        }

        return $offset;
    }


    /**
     * Consume optional whitespace and an optional [...] group.
     */
    private static function consumeOptionalPrefix(
        string $source,
        array $index,
        int $offset
    ): int {
        $length = strlen($source);

        while ($offset < $length && ctype_space($source[$offset])) {
            ++$offset;
        }

        if ($offset < $length && $source[$offset] === '[') {
            $end = self::balancedBracket($source, $index, $offset);

            if ($end !== NULL) {
                $offset = $end;
            }
        }

        return $offset;
    }


    /**
     * Consume whitespace and an optional [...] group, in that order.
     *
     * At least one of the two must be there, which is what keeps \fooX from reading
     * the X as an argument. They are a sequence and not alternatives: a space before
     * the bracket must not cost the macro its optional argument.
     */
    private static function consumeMandatoryPrefix(
        string $source,
        array $index,
        int $offset
    ): ?int {
        $length = strlen($source);

        $start = $offset;

        while ($offset < $length && ctype_space($source[$offset])) {
            ++$offset;
        }

        $found = $offset > $start;

        if ($offset < $length && $source[$offset] === '[') {
            $end = self::balancedBracket($source, $index, $offset);

            if ($end !== NULL) {
                $offset = $end;
                $found = true;
            }
        }

        return $found ? $offset : NULL;
    }


    /**
     * The end of the [...] group at $offset, as the parser bound it.
     *
     * A bracket the parser left as text is not a group: the arity pass then reads it
     * as the single character it is, which is what the page shows.
     */
    private static function balancedBracket(string $source, array $index, int $offset): ?int
    {
        return $index['groups'][$offset] ?? NULL;
    }
}
