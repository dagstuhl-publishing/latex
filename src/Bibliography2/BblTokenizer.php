<?php

namespace Dagstuhl\Latex\Bibliography2;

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
 * ambiguous: which branch a conditional took.
 *
 * A macro and its arguments are separate tokens, so \textbf{hello} is four of them and
 * the matcher decides where the macro ends. What this class owes the matcher is the
 * token boundaries that decision needs: after a macro it splits the text ahead into
 * single characters, as far as the macro could possibly reach.
 */
final class BblTokenizer
{
    /*
     * ================================================================
     * Configuration
     * ================================================================
     */

    // The i-th list holds the macros taking i arguments, counted over the bbl files
    // of the ten collections the didas controller tests. A macro that is absent is
    // unknown, and takes every argument that follows it.
    public const MACROS_BY_ARGUMENT_COUNT = [
        [
            '\newblock', '\em', '\rm', '\bf', '\it', '\tt', '\sc', '\sf', '\cal',
            '\ttfamily', '\rmfamily', '\sffamily', '\itshape', '\bfseries', '\scshape',
            '\upshape', '\mdseries', '\normalfont', '\selectfont',
            '\tiny', '\scriptsize', '\footnotesize', '\small', '\normalsize',
            '\large', '\Large', '\LARGE', '\huge', '\Huge',
            '\relax', '\protect', '\noindent', '\par', '\linebreak', '\newline',
            '\ifmmode', '\else', '\fi', '\nobreakdash', '\baselineskip',
            '\i', '\j', '\l', '\L', '\o', '\O', '\aa', '\AA', '\ss',
            '\ae', '\AE', '\oe', '\OE', '\dj', '\DJ', '\cprime', '\S', '\P',
            '\copyright', '\textregistered', '\texttrademark',
            '\textquoteright', '\textquoteleft', '\textless', '\textgreater',
            '\textasciitilde', '\textasciicircum', '\textbackslash', '\textbar',
            '\textendash', '\textemdash', '\textperiodcentered', '\textdollar',
            '\TeX', '\LaTeX', '\ldots', '\dots',
            '\&', '\%', '\_', '\#', '\$', '\{', '\}', '\\\\', '\ ', '\,', '\;',
            '\:', '\!', '\-', '\/',
        ],
        [
            '\bibitem', '\path', '\url', '\noopsort', '\emph', '\cite', '\eprint',
            '\text', '\mbox', '\uppercase', '\underline', '\enlargethispage',
            '\textit', '\texttt', '\textbf', '\textsf', '\textsc', '\textup', '\textrm',
            '\textsuperscript', '\textsubscript',
            '\mathsf', '\mathbb', '\mathbbm', '\mathcal', '\mathrm', '\mathbf',
            '\mathit', '\mathscr', '\mathtt', '\boldsymbol', '\bm', '\sqrt',
            '\sp', '\sb', '\big', '\left', '\right',
            '\arXiv', '\arxiv', '\farXiv', '\noop',
            "\\'", '\`', '\^', '\"', '\~', '\=', '\.', '\u', '\v', '\H',
            '\t', '\c', '\d', '\b', '\k', '\r',
            '\acute', '\grave', '\tilde', '\widetilde', '\bar', '\hat', '\check',
            '\breve', '\dot', '\ddot', '\vec',
        ],
        [ '\href', '\frac', '\prelimVersion', '\dutchPrefix', '\foreignlanguage' ],
        [ '\ECCC' ],
    ];

    /**
     * The most arguments a macro absent from the table is credited with.
     *
     * That many argument positions after it are made reachable as tokens of their
     * own, which leaves the matcher three plus one readings to choose between: no
     * arguments, one, two or three.
     */
    public const MAX_UNKNOWN_MACRO_ARGUMENTS = 3;

    /**
     * Spellings the typesetter prints as a single character.
     *
     * One printed character is one token, so these stay together instead of falling
     * to the single-character rule: --- and -- are the dashes, `` and '' the quotes
     * the page curls. Longest first, since --- is also a --.
     */
    public const LIGATURES = [ '---', '--', '``', "''" ];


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
     * Tokenize a string, returning one tokenization per reading of its conditionals.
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
                $results[] = self::tokenizeSingle($variant['source'], $variant['index']);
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

        $end = self::indexNode($tree->root, 0, strlen($source), $index);

        if ($end !== strlen($source)) {
            throw new \LogicException('Parse tree length disagrees with its own serialization.');
        }

        ksort($index['commands']);

        return [ 'source' => $source, 'index' => $index ];
    }


    /**
     * Record one node and its descendants, returning the offset just past them.
     *
     * $limit is where the enclosing group, math span or environment closes. An
     * argument may not cross it -- in {\em x}y the y is nobody's -- so every command
     * carries the limit that was in force where it stands.
     */
    private static function indexNode(ParseTreeNode $node, int $offset, int $limit, array &$index): int
    {
        $end = $offset + strlen($node->toLatex());

        if ($node instanceof CommandNode) {
            $index['commands'][$offset] = [
                'name' => $node->getName(),
                'nameEnd' => $offset + strlen($node->getName()),
                'limit' => $limit,
                'delimiter' => self::isDelimiter($node),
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

        $children = $node->getChildren();

        if ($node instanceof EnvelopeNode AND count($children) > 1) {
            $limit = $end - strlen($node->getClosing()->toLatex());
        }

        foreach ($children as $child) {
            $offset = self::indexNode($child, $offset, $limit, $index);
        }

        return $end;
    }


    /**
     * Whether the command opens or closes a math span or an environment.
     *
     * What such a command takes the tree has already decided, and reading it as an
     * unknown macro would split text the typesetter never saw as an argument. This
     * is the delimiters only: a command standing inside math or inside an environment
     * body is as open to the arity rules as any other.
     */
    private static function isDelimiter(CommandNode $node): bool
    {
        $parent = $node->parent;

        if (!$parent instanceof EnvelopeNode) {
            return false;
        }

        if ($parent->getOpening() !== $node AND $parent->getClosing() !== $node) {
            return false;
        }

        return $parent instanceof MathNode OR $parent instanceof EnvironmentNode;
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
     * @return array<int, string>
     */
    private static function tokenizeSingle(string $source, array $index): array
    {
        $length = strlen($source);

        $arities = self::arities();

        $splits = [];
        $tokens = [];

        $offset = 0;

        while ($offset < $length) {

            /*
             * 1. A comment is no token at all. It reaches no page, so the tokens of
             *    one entry concatenate to the entry less its comments.
             */
            $comment = $index['comments'][$offset] ?? NULL;

            if ($comment !== NULL) {
                $offset = $comment;

                continue;
            }

            /*
             * 2. A \verb is one token: it prints, and nothing inside it is an
             *    argument.
             */
            $verb = $index['verbs'][$offset] ?? NULL;

            if ($verb !== NULL) {
                $tokens[] = substr($source, $offset, $verb - $offset);
                $offset = $verb;

                continue;
            }

            /*
             * 3. A control sequence, on its own. Its arguments follow it as tokens
             *    of their own, so the text ahead is cut where an argument it could
             *    reach would begin.
             *
             *    The parser recognizes control symbols and the active character ~
             *    alike; only a control sequence takes arguments, and ~ falls through
             *    to rule 6 as the single character it prints.
             */
            $command = $index['commands'][$offset] ?? NULL;

            if ($command !== NULL && str_starts_with($command['name'], '\\')) {
                $tokens[] = substr($source, $offset, $command['nameEnd'] - $offset);
                $offset = $command['nameEnd'];

                if (!$command['delimiter']) {
                    $arity = $arities[$command['name']]
                        ?? self::MAX_UNKNOWN_MACRO_ARGUMENTS;

                    foreach (self::splitPoints($source, $index, $offset, $arity, $command['limit']) as $point) {
                        $splits[$point] = true;
                    }
                }

                continue;
            }

            /*
             * 4. A run of letters or of digits, unless a command before it could
             *    have taken its first character as an argument. Letters are not
             *    ascii: Ondrej is spelled with an r the page prints as one glyph.
             */
            if (!isset($splits[$offset])
                && preg_match('/\A\p{L}+|\A\p{N}+/u', substr($source, $offset), $matches)) {
                $tokens[] = $matches[0];
                $offset += strlen($matches[0]);

                continue;
            }

            /*
             * 5. A ligature, unless a command before it wants that character as an
             *    argument of its own.
             */
            if (!isset($splits[$offset])) {

                foreach (self::LIGATURES as $ligature) {

                    if (substr($source, $offset, strlen($ligature)) === $ligature) {
                        $tokens[] = $ligature;
                        $offset += strlen($ligature);

                        continue 2;
                    }
                }
            }

            /*
             * 6. A single character. The index counts bytes, but a token is compared
             *    against the page, so a multi-byte character stays whole.
             */
            $width = self::characterWidth($source, $offset);

            $tokens[] = substr($source, $offset, $width);
            $offset += $width;
        }

        return $tokens;
    }


    /**
     * Command name => the number of arguments it takes.
     *
     * @return array<string, int>
     */
    private static function arities(): array
    {
        $arities = [];

        foreach (self::MACROS_BY_ARGUMENT_COUNT as $arity => $macros) {
            foreach ($macros as $macro) {
                $arities[$macro] = $arity;
            }
        }

        return $arities;
    }


    /*
     * ================================================================
     * Argument positions
     * ================================================================
     */

    /**
     * Where the text after a command has to be cut for its arguments to be reachable.
     *
     * A braced group, a bracketed group and a control sequence are tokens already, so
     * only an argument taken from running text needs a cut. TeX skips spaces while
     * scanning an undelimited argument and wants no delimiter around it, which is why
     * \textbf{foo} barbaz offers b and then a.
     *
     * @return array<int, int>
     */
    private static function splitPoints(
        string $source,
        array $index,
        int $offset,
        int $arity,
        int $limit
    ): array {
        $points = [];

        for ($taken = 0; $taken < $arity; ++$taken) {

            $offset = self::skipBlanks($source, $index, $offset);

            /*
             * An optional argument is the command's, but it counts for nothing: a
             * command taking one argument may still be written \foo[opt]{arg}.
             */
            if ($offset < $limit && $source[$offset] === '[' && isset($index['groups'][$offset])) {
                $offset = self::skipBlanks($source, $index, $index['groups'][$offset]);
            }

            if ($offset >= $limit) {
                break;
            }

            if (isset($index['groups'][$offset])) {
                $offset = $index['groups'][$offset];
                continue;
            }

            if (isset($index['commands'][$offset])) {
                $offset = $index['commands'][$offset]['nameEnd'];
                continue;
            }

            $points[] = $offset;
            $offset += self::characterWidth($source, $offset);
        }

        return $points;
    }


    /**
     * The length in bytes of the character at $offset.
     *
     * A byte that starts no valid sequence is a character of its own, so a source
     * the parser accepted but that is not utf-8 still tokenizes.
     */
    private static function characterWidth(string $source, int $offset): int
    {
        $byte = ord($source[$offset]);

        $width = match (true) {
            $byte >= 0xF0 => 4,
            $byte >= 0xE0 => 3,
            $byte >= 0xC0 => 2,
            default => 1,
        };

        return mb_check_encoding(substr($source, $offset, $width), 'UTF-8') ? $width : 1;
    }


    /**
     * Skip what stands between a command and its argument without printing.
     */
    private static function skipBlanks(string $source, array $index, int $offset): int
    {
        $length = strlen($source);

        while ($offset < $length) {

            if (ctype_space($source[$offset])) {
                ++$offset;
                continue;
            }

            if (isset($index['comments'][$offset])) {
                $offset = $index['comments'][$offset];
                continue;
            }

            break;
        }

        return $offset;
    }
}
