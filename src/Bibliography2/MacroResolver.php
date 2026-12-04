<?php

namespace Dagstuhl\Latex\Bibliography2;

/*
The edit-distance resolver: the cheapest mapping of a bbl entry's tokens onto the
text the page shows, and the accounting that says whether that mapping explains
every token the typesetter had in hand.
*/
class MacroResolver
{
    public const EQUIVALENT_CHARACTERS = [
        'dash' => [ '-', '–', '—', '−', '‐', '‑', '--', '---' ],
        'apostrophe' => [ "'", '’', '‘', 'ʼ', '`' ],
        'quote' => [ '"', '“', '”', '„', '``', "''" ],
        'space' => [ ' ', ' ', ' ', ' ', '~' ]
    ];

    /*
     * Characters the source spells out and the page never shows.
     *
     * A soft hyphen is TeX's \-, a place the word may break; where the line does not
     * break there nothing is printed, and the extractor gives the word back whole.
     */
    private const INVISIBLE_CHARACTERS = [ "\u{00AD}" ];

    /*
     * The three spellings of one character: as the source writes it, raised, lowered.
     *
     * The extractor reads a raised glyph off the page as the unicode superscript, so
     * the page says x squared where the source says x^2. The caret and the underscore
     * are invisible above, which leaves the digit to be matched, and this is what it
     * is allowed to match. Built from the same characters PdfTextExtractor raises and
     * lowers; a base character absent from one of those tables simply has no entry.
     */
    private const MATH_DELIMITERS = [ '\\(', '\\)', '\\[', '\\]' ];

    private const RAISED = 1;
    private const LOWERED = 2;

    public const SCRIPT_CHARACTERS = [
        [ '0', "\u{2070}", "\u{2080}" ], [ '1', "\u{00B9}", "\u{2081}" ],
        [ '2', "\u{00B2}", "\u{2082}" ], [ '3', "\u{00B3}", "\u{2083}" ],
        [ '4', "\u{2074}", "\u{2084}" ], [ '5', "\u{2075}", "\u{2085}" ],
        [ '6', "\u{2076}", "\u{2086}" ], [ '7', "\u{2077}", "\u{2087}" ],
        [ '8', "\u{2078}", "\u{2088}" ], [ '9', "\u{2079}", "\u{2089}" ],
        [ '+', "\u{207A}", "\u{208A}" ], [ '-', "\u{207B}", "\u{208B}" ],
        [ '=', "\u{207C}", "\u{208C}" ], [ '(', "\u{207D}", "\u{208D}" ],
        [ ')', "\u{207E}", "\u{208E}" ], [ 'n', "\u{207F}", "\u{2099}" ],
        [ 'i', "\u{2071}" ],
        [ 'a', "\u{2090}" ], [ 'e', "\u{2091}" ], [ 'o', "\u{2092}" ],
        [ 'x', "\u{2093}" ], [ 'h', "\u{2095}" ], [ 'k', "\u{2096}" ],
        [ 'l', "\u{2097}" ], [ 'm', "\u{2098}" ], [ 'p', "\u{209A}" ],
        [ 's', "\u{209B}" ], [ 't', "\u{209C}" ]
    ];

    /*
     * The macros whose presence tells us nothing about the page.
     *
     * Every one of them is in GLYPHLESS_MACROS, but not the other way round: the
     * math fonts and the scripts set no glyph of their own either, and still decide
     * which glyph appears -- \mathbb{F} is F in the source and a blackboard F on the
     * page. An entry built only from the list below spells out everything the page
     * can show of it, so there is nothing for an alignment to find.
     *
     * A macro missing from here costs an alignment we might not have needed, never a
     * wrong answer, which is why it does not have to be complete.
     *
     * \url, \href and \path set no glyph either and are still not here: the bbl
     * reader rewrites them -- stripping \path, turning \arxiv into a url, appending
     * "URL:" -- so what it prints and what the page prints are not the same text, and
     * only an alignment can say so.
     */
    public const PAGE_NEUTRAL_MACROS = [
        '\\newblock', '\\bibitem', '\\linebreak', '\\mbox',
        '\\em', '\\emph', '\\underline',
        '\\bf', '\\it', '\\rm', '\\tt', '\\sc', '\\sl', '\\sf',
        '\\textbf', '\\textit', '\\textrm', '\\texttt', '\\textsc', '\\textsl',
        '\\textsf', '\\textmd', '\\textup', '\\textnormal'
    ];

    private const MACROS_BY_ARGUMENT_COUNT = BblTokenizer::MACROS_BY_ARGUMENT_COUNT;

    /*
     * Control sequences that set no glyph of their own.
     *
     * What such a macro shows on the page comes from its argument, which the source
     * spells out in tokens of its own. A free replace would let one of them stand in
     * for printed text that nothing in the source accounts for, so they are denied it
     * and have to take a deletion. A macro absent from this list may still expand to
     * text the source never spells out -- \LNCS and friends are defined per paper --
     * and keeps the free replace that recovers it from the page.
     */
    private const GLYPHLESS_MACROS = [
        '\\newblock', '\\bibitem', '\\linebreak', '\\mbox', '\\path', '\\url', '\\href',
        '\\(', '\\)', '\\[', '\\]',
        '\\em', '\\emph', '\\underline', '\\textsuperscript', '\\textsubscript',
        '\\bf', '\\it', '\\rm', '\\tt', '\\sc', '\\sl', '\\sf',
        '\\textbf', '\\textit', '\\textrm', '\\texttt', '\\textsc', '\\textsl',
        '\\textsf', '\\textmd', '\\textup', '\\textnormal',
        '\\mathbb', '\\mathcal', '\\mathrm', '\\mathbf', '\\mathit', '\\mathsf', '\\mathtt'
    ];

    private function pathString($grid, $j, $i, $pdf, $srcTokens) {

        $cell = $grid[$j][$i];
        $s = $cell->operation;

        $srcToken = $i > 0 ? $srcTokens[$i-1] : '-';
        $pdfToken = mb_substr($pdf, $j - $cell->pdfTokenLength, $cell->pdfTokenLength);

        if ($s === DpCell::OP_NOOP) {
            return '';
        }

        if ($s === DpCell::OP_INSERT) {
            $s .= ' ['.$pdfToken.']';
        } elseif ($s === DpCell::OP_DELETE) {
            $s .= ' ['.$srcToken.']';
        } else {
            $s .= ' ['.$srcToken.'] <-> ['.$pdfToken.']';
        }

        $j -= $cell->pdfTokenLength;
        $i -= $cell->srcTokenLength;

        if ($j >= 0 AND $i >= 0 AND ($j !== 0 OR $i !== 0)) {
            $s = $this->pathString($grid, $j, $i, $pdf, $srcTokens) . ' ' . $s;
        }

        return $s;
    }

    private function &getPath($grid, $j, $i, $pdf, $srcTokens): array
    {
        if ($j === 0 AND $i === 0) {
            $cells = [];
            return $cells;
        } else {
            $cell = $grid[$j][$i];

            $srcToken = $i > 0 ? $srcTokens[$i - 1] : '';
            $pdfToken = mb_substr($pdf, $j - $cell->pdfTokenLength, $cell->pdfTokenLength);

            $cells = $this->getPath($grid, $j - $cell->pdfTokenLength, $i - $cell->srcTokenLength, $pdf, $srcTokens);
            $cells[] = [$srcToken, $pdfToken, $cell->operation];
            return $cells;
        }
    }

    public function resolveMacros($srcTokens, $pdf): array {
        # dynamic programming algorithm to compute edit distance

        /*
         * The page as an array of characters, counted once.
         *
         * mb_strlen and mb_substr both walk the string from its start to find a
         * character offset, so asking for one near the end of a long reference costs
         * as much as the reference is long. Asked once per cell, that puts back the
         * very factor the span scan gave up. An array is indexed in constant time.
         */
        $pdfLength = mb_strlen($pdf);
        $pdfChars = mb_str_split($pdf);

        $grid = [];
        for ($j = 0; $j <= $pdfLength; $j++) {
            for ($i = 0; $i <= count($srcTokens); $i++) {
                $grid[$j][$i] = new DpCell();
            }
        }
        for ($j = 1; $j <= $pdfLength; $j++) {
            $grid[$j][0] = new DpCell($j, $j, 0, DpCell::OP_INSERT);
        }
        $demanding = $this->getDemandingTokens($srcTokens);
        $deleteCosts = $this->getDeleteCosts($srcTokens);

        $deleteCost = 0;
        $deleteFlaws = 0;
        for ($i = 1; $i <= count($srcTokens); $i++) {
            $srcToken = $srcTokens[$i - 1];

            $deleteCost += $deleteCosts[$i - 1];

            if ($demanding[$i - 1]) {
                $deleteFlaws++;
            }

            $grid[0][$i] = new DpCell($deleteCost, 0, 1, DpCell::OP_DELETE, $deleteFlaws);
        }

        for ($i = 1; $i <= count($srcTokens); $i++) {
            $srcToken = $srcTokens[$i - 1];
            $srcTokenLength = mb_strlen($srcToken);
            $isGlyphless = in_array($srcToken, self::GLYPHLESS_MACROS, true);

            /*
             * What this token is, decided once instead of in every cell.
             *
             * Which characters may stand in for the token, and how long each of them
             * is, are properties of the token and cannot change as the page advances.
             * Read in the cell, they cost four scans of the equivalence table for
             * every character of every reference.
             */
            $trimmedSrc = trim($srcToken);
            $equivalents = [];

            foreach ([ self::RAISED, self::LOWERED ] as $level) {

                $script = $this->scriptForm($srcToken, $level);

                if ($script !== NULL) {
                    $equivalents[] = [ $script, mb_strlen($script) ];
                }
            }
            foreach (static::EQUIVALENT_CHARACTERS as $equivalentCharacters) {
                if (in_array($srcToken, $equivalentCharacters)) {
                    foreach ($equivalentCharacters as $eqChar) {
                        $equivalents[] = [ $eqChar, mb_strlen($eqChar) ];
                    }
                }
            }

            $bestInsertKey = PHP_INT_MAX;
            $bestInsertFlaws = PHP_INT_MAX;
            $bestInsertK = 0;
            $bestFreeCost = PHP_INT_MAX;
            $bestFreeFlaws = PHP_INT_MAX;
            $bestFreeK = 0;

            for ($j = 1; $j <= $pdfLength; $j++) {
                $matchType = DpCell::OP_MATCH;
                $matchLength = $srcTokenLength;
                $tokensMatch = ($j >= $srcTokenLength and
                    ($trimmedSrc === trim($srcTokenLength === 1
                        ? $pdfChars[$j - 1]
                        : implode('', array_slice($pdfChars, $j - $srcTokenLength, $srcTokenLength)))));

                if (!$tokensMatch) {
                    foreach ($equivalents as [ $eqChar, $eqCharLength ]) {

                        if ($j - $eqCharLength < 0) {
                            continue;
                        }

                        $printedHere = $eqCharLength === 1
                            ? $pdfChars[$j - 1]
                            : implode('', array_slice($pdfChars, $j - $eqCharLength, $eqCharLength));

                        if ($printedHere === $eqChar) {
                            $tokensMatch = true;
                            $matchLength = $eqCharLength;
                            break;
                        }
                    }
                }

                /*
                 * The best span to insert or to replace, without looking at every span.
                 *
                 * An insert over [k, j) costs grid[k][i] + (j - k), which is (grid[k][i] - k)
                 * plus a term the candidates share, so the winner does not depend on j and a
                 * running minimum carries it from one column to the next. A macro replaces any
                 * span for nothing, so there the running minimum is over grid[k][i - 1] alone.
                 * Anything else has to spell the span out, which fixes its length, so there is
                 * one candidate to test. Ties keep the shortest span, as the backward scan did.
                 */
                $k = $j - 1;

                $insertKey = $grid[$k][$i]->cost - $k;
                $insertFlaws = $grid[$k][$i]->unaccounted;
                if ($insertKey < $bestInsertKey
                    OR ($insertKey == $bestInsertKey AND $insertFlaws <= $bestInsertFlaws)) {
                    $bestInsertKey = $insertKey;
                    $bestInsertFlaws = $insertFlaws;
                    $bestInsertK = $k;
                }

                $freeCost = $grid[$k][$i - 1]->cost;
                $freeFlaws = $grid[$k][$i - 1]->unaccounted;
                if ($freeCost < $bestFreeCost
                    OR ($freeCost == $bestFreeCost AND $freeFlaws <= $bestFreeFlaws)) {
                    $bestFreeCost = $freeCost;
                    $bestFreeFlaws = $freeFlaws;
                    $bestFreeK = $k;
                }

                $bestTotalInsertCost = $bestInsertKey + $j;
                $bestTotalInsertFlaws = $bestInsertFlaws;
                $bestTotalInsertLength = $j - $bestInsertK;

                $bestTotalReplaceCost = PHP_INT_MAX;
                $bestTotalReplaceFlaws = PHP_INT_MAX;
                $bestTotalReplaceLength = 0;

                if ($isGlyphless) {
                    // no replacement: a macro that sets no glyph has to be deleted
                } elseif (str_starts_with($srcToken, '\\')) {
                    $bestTotalReplaceCost = $bestFreeCost;
                    $bestTotalReplaceFlaws = $bestFreeFlaws;
                    $bestTotalReplaceLength = $j - $bestFreeK;
                } else {
                    $spanStart = $j - $srcTokenLength;
                    if ($spanStart >= 0 AND $spanStart < $j
                        AND implode('', array_slice($pdfChars, $spanStart, $srcTokenLength)) === $srcToken) {
                        $bestTotalReplaceCost = $grid[$spanStart][$i - 1]->cost + $srcTokenLength;
                        $bestTotalReplaceFlaws = $grid[$spanStart][$i - 1]->unaccounted;
                        $bestTotalReplaceLength = $srcTokenLength;
                    }
                }

                $deleteCost = $deleteCosts[$i - 1];

                // An insert consumes no source token, so it leaves nothing newly unexplained.
                $flaw = $demanding[$i - 1] ? 1 : 0;

                $insertion = [$bestTotalInsertCost, DpCell::OP_INSERT, $bestTotalInsertFlaws];
                $deletion = [
                    $grid[$j][$i - 1]->cost + $deleteCost,
                    DpCell::OP_DELETE,
                    $grid[$j][$i - 1]->unaccounted + $flaw,
                ];
                $match = $tokensMatch
                    ? [
                        $grid[$j - $matchLength][$i - 1]->cost,
                        $matchType,
                        $grid[$j - $matchLength][$i - 1]->unaccounted,
                    ]
                    : [$bestTotalReplaceCost, DpCell::OP_REPLACE, $bestTotalReplaceFlaws + $flaw];

                $cellArray = $this->isBetter($deletion, $match) ? $deletion : $match;
                $cellArray = $this->isBetter($insertion, $cellArray) ? $insertion : $cellArray;

                $cell = $grid[$j][$i];
                $cell->cost = $cellArray[0];
                $cell->operation = $cellArray[1];
                $cell->unaccounted = $cellArray[2];
                if ($cell->operation === DpCell::OP_INSERT) {
                    $cell->srcTokenLength = 0;
                    $cell->pdfTokenLength = $bestTotalInsertLength;
                } else {
                    if ($cell->operation === DpCell::OP_DELETE) {
                        $cell->pdfTokenLength = 0;
                    } else {
                        $cell->pdfTokenLength = $tokensMatch ? $matchLength : $bestTotalReplaceLength;
                    }
                }

//                echo "\033[1mpdfToken($j): ["
//                    . mb_substr($pdf, $j - max(1, $cell->pdfTokenLength), max(1, $cell->pdfTokenLength))
//                    . "], srcToken($i): [$srcToken], currentMacro: [$currentMacro]\033[0m\n";
//                echo "- insertCost:  $insertCost | $insertion[0]\n";
//                echo "- deleteCost:  $deleteCost | $deletion[0]\n";
//                if ($tokensMatch) {
//                    echo "- matchCost:   0 | $match[0]\n";
//                } else {
//                    echo "- replaceCost: $replaceCost | $match[0]\n";
//                }
//
//                echo "==> $j,$i: " . $grid[$j][$i]->cost . ' ' . $grid[$j][$i]->operation . "\n\n";
//                echo $grid[$j][$i]->cost . ' [ ' . $this->pathString($grid, $j, $i, $pdf, $srcTokens) . " ]\n\n";
            }
        }

//        echo "\033[1m"
//            . "Final result: \n" . $this->pathString($grid, $pdfLength, count($srcTokens), $pdf, $srcTokens)
//            . "\033[0m\n\n";

        return [
            $grid[$pdfLength][count($srcTokens)],
            $this->getPath($grid, $pdfLength, count($srcTokens), $pdf, $srcTokens)
        ];
    }

    /*
     * Whether this entry could say anything the bbl does not already say.
     *
     * Control symbols count: \" and \' are where a letter the page spells one way
     * and the source another comes from, and a check that only looked for control
     * words would walk straight past them.
     */
    /*
     * The token as the page would show it raised or lowered, if it can show it so.
     *
     * A whole token at once, because the tokenizer reads a run of digits as one: the
     * source writes ^{500} and the page carries three raised characters. Any character
     * the tables cannot raise or lower makes the whole form impossible, which is the
     * honest answer -- a half-raised token is not something the page can print.
     */
    private function scriptForm(string $token, int $level): ?string
    {
        if ($token === '') {
            return NULL;
        }

        $form = '';

        foreach (mb_str_split($token) as $character) {

            $script = NULL;

            foreach (self::SCRIPT_CHARACTERS as $spellings) {
                if ($spellings[0] === $character) {
                    $script = $spellings[$level] ?? NULL;
                    break;
                }
            }

            if ($script === NULL) {
                return NULL;
            }

            $form .= $script;
        }

        return $form;
    }

    public function needsThePage(string $entry): bool
    {
        /*
         * A ligature is not a macro and so cannot appear in the match below, yet it is
         * exactly where the source and the page part company: --- is converted to " - "
         * while the page prints an em dash. An entry carrying one has to be read off the
         * page even when every macro in it is page-neutral, or two references in one
         * bibliography render their dashes differently depending on whether they
         * happen to carry a DOI.
         */
        foreach (BblTokenizer::LIGATURES as $ligature) {
            if (str_contains($entry, $ligature)) {
                return true;
            }
        }

        preg_match_all('/\\\\([a-zA-Z]+|.)/su', $entry, $matches);

        return array_diff(array_unique($matches[0]), self::PAGE_NEUTRAL_MACROS) !== [];
    }

    public function isValidMapping(array $mapping): bool
    {
        return $this->getUnaccountedTokens($mapping) === [];
    }

    /*
     * The source tokens a mapping leaves unexplained.
     *
     * An insert consumes no source token, so its row carries a neighbour's text and
     * is passed over: counting it would condemn a token that matched.
     */
    private function getUnaccountedTokens(array $mapping): array
    {
        $rows = array_values(array_filter(
            $mapping,
            fn(array $row): bool => $row[2] !== DpCell::OP_INSERT));

        $demanding = $this->getDemandingTokens(array_column($rows, 0));

        $unaccounted = [];

        foreach ($rows as $index => [$srcToken, $pdfToken, $operation]) {
            if ($demanding[$index] AND $operation !== DpCell::OP_MATCH) {
                $unaccounted[] = $srcToken;
            }
        }

        return $unaccounted;
    }

    /*
     * What deleting each source token costs, in the order they stand.
     *
     * A macro, a brace, and the whitespace a macro swallows all print nothing, so
     * losing them costs nothing. Which whitespace a macro swallows depends on how many
     * arguments it is still owed, so this walks the tokens rather than judging them one
     * at a time -- and that is why the first column of the grid, filled before any of
     * that is known, cannot price a deletion for itself.
     *
     * The argument count is kept at brace level 0, where a group counts as one argument,
     * so inside {\em ...} there is no macro in hand. TeX skips what follows a control
     * word wherever it stands, though, so that case is settled from the token before.
     */
    private function getDeleteCosts(array $srcTokens): array
    {
        $costs = [];

        $currentMacro = '';
        $expectedMacroArgs = -1;
        $macroArgs = 0;
        $parenContext = [];
        $previous = '';

        foreach ($srcTokens as $index => $srcToken) {

            $costs[$index] = (
                str_starts_with($srcToken, '\\')
                or $srcToken === '{'
                or $srcToken === '}'
                or in_array($srcToken, self::INVISIBLE_CHARACTERS, true)
                or (trim($srcToken) === ''
                    and ($currentMacro !== ''
                        or preg_match('/\\A\\\\[A-Za-z]+\\z/', $previous) === 1))
            ) ? 0 : mb_strlen($srcToken);

            if (trim($srcToken) !== '') {
                $previous = $srcToken;
            }

            if (str_starts_with($srcToken, '\\') and empty($parenContext)) {
                $currentMacro = $srcToken;
                $macroArgs = 0;
                $expectedMacroArgs = -1;

                foreach (self::MACROS_BY_ARGUMENT_COUNT as $arity => $macros) {
                    if (in_array($currentMacro, $macros)) {
                        $expectedMacroArgs = $arity;
                        break;
                    }
                }
            } else if ($currentMacro !== '' and empty($parenContext) and trim($srcToken) !== '') {
                $macroArgs += strlen(trim($srcToken));

                if ($expectedMacroArgs > -1 and $expectedMacroArgs < $macroArgs) {
                    $currentMacro = '';
                }
            }

            if ($srcToken === '[' or $srcToken === '{') {
                $parenContext[] = $srcToken;
            } elseif (
                ($srcToken === ']' and end($parenContext) === '[')
                or ($srcToken === '}' and end($parenContext) === '{')
            ) {
                array_pop($parenContext);
                $macroArgs++;
            }
        }

        return $costs;
    }

    /*
     * Which source tokens the page has to show for a mapping to explain them.
     *
     * One pass, carrying the state the macro case used to walk forward for: how many
     * arguments the macro in hand may still claim, and how deep inside one we are.
     * Exempt whatever the mapping does with it is the rest: whatever a macro swallowed,
     * and whatever never reaches the page -- the braces, and the whitespace TeX drops
     * after a control word, at the head of a continuation line and between the spaces
     * it collapses.
     *
     * None of that state reads the mapping, so the question is settled before the grid
     * is filled and the answer can ride along in the cost.
     */
    private function getDemandingTokens(array $srcTokens): array
    {
        $demanding = [];

        $inMath = false;
        $pending = 0;
        $frames = [];
        $inArgument = 0;

        foreach ($srcTokens as $index => $srcToken) {

            $demanding[$index] = false;

            if ($srcToken === '$') {
                $inMath = !$inMath;
                continue;
            }

            /*
             * \( opens what \) closes, where $ does both, and \[ \] are the same
             * pair for display math. They have to be read here rather than below: a
             * macro absent from the arity table is assumed to take the most arguments
             * it could, so \) was claiming the words after a formula and excusing the
             * page from showing them.
             */
            if (in_array($srcToken, self::MATH_DELIMITERS, true)) {
                $inMath = ($srcToken === '\(' OR $srcToken === '\[');
                continue;
            }

            if ($inMath OR trim($srcToken) === '') {
                continue;
            }

            if (in_array($srcToken, self::INVISIBLE_CHARACTERS, true)) {
                continue;
            }

            if (str_starts_with($srcToken, '\\')) {
                $pending = $this->getArgumentCount($srcToken);
                continue;
            }

            /*
             * One frame per open group, so a macro inside a group does not lose it.
             *
             * A group opened while a macro still wants an argument is that argument, and
             * what it holds is the macro's business rather than text the page owes us.
             * Closing it hands back the count the macro had on the way in, one lower.
             */
            if ($srcToken === '{' OR $srcToken === '[') {
                $isArgument = $pending > 0;
                $frames[] = [ $isArgument, $pending ];
                if ($isArgument) {
                    $inArgument++;
                }
                $pending = 0;
                continue;
            }

            if ($srcToken === '}' OR $srcToken === ']') {
                if ($frames === []) {
                    continue;
                }
                [ $isArgument, $outerPending ] = array_pop($frames);
                if ($isArgument) {
                    $inArgument--;
                    $outerPending--;
                }
                $pending = $outerPending;
                continue;
            }

            if ($inArgument > 0) {
                continue;
            }

            if ($pending > 0) {
                $pending--;
                continue;
            }

            $demanding[$index] = true;
        }

        return $demanding;
    }

    /*
     * Cost first, then the tokens the reading leaves unexplained.
     *
     * Two readings the page charges the same for are not equally good: the one that
     * accounts for its own tokens is the one the typesetter actually had in hand.
     */
    private function isBetter(array $candidate, array $incumbent): bool
    {
        return $candidate[0] < $incumbent[0]
            OR ($candidate[0] == $incumbent[0] AND $candidate[2] < $incumbent[2]);
    }

    private function getArgumentCount(string $macro): int
    {
        foreach (self::MACROS_BY_ARGUMENT_COUNT as $arity => $macros) {
            if (in_array($macro, $macros, true)) {
                return $arity;
            }
        }

        return BblTokenizer::MAX_UNKNOWN_MACRO_ARGUMENTS;
    }

    public function toString(array $mapping, bool $debug = false): string
    {
        $s = '';

        if ($debug) {
            foreach ($mapping as [$srcToken, $pdfToken, $operation]) {
                $s .= "  $operation ";
                if (in_array($operation, [DpCell::OP_MATCH, DpCell::OP_REPLACE, DpCell::OP_DELETE])) {
                    $s .= "[$srcToken]";
                }
                if ($operation === DpCell::OP_MATCH || $operation === DpCell::OP_REPLACE) {
                    $s .= " <-> ";
                }
                if (in_array($operation, [DpCell::OP_MATCH, DpCell::OP_REPLACE, DpCell::OP_INSERT])) {
                    $s .= "[$pdfToken]";
                }
            }

            if (mb_strlen($s) > 2) {
                $s = mb_substr($s, 2);
            }
        } else {
            /*
             * Outside math the page has the last word; inside it the source does.
             *
             * A formula is handed on exactly as the bbl spelled it, delimiters and
             * all, so that the conversion downstream makes of it precisely what it
             * makes of the bbl reader's own text. Taking the page's rendering here
             * instead would mean our math had been through nothing, and no two
             * routes to the same reference would agree on it.
             */
            $inMath = false;
            $afterMath = false;
            $unanchored = '';

            foreach ($mapping as [$srcToken, $pdfToken, $operation]) {

                $delimiter = (
                    $operation !== DpCell::OP_INSERT
                    AND ($srcToken === '$' OR in_array($srcToken, self::MATH_DELIMITERS, true))
                );

                if ($delimiter) {
                    $opening = $srcToken === '$'
                        ? !$inMath
                        : ($srcToken === '\\(' OR $srcToken === '\\[');

                    /*
                     * What a formula printed is let go with the rest of its span. The
                     * page has no delimiters, so they are deletions, and the alignment
                     * is free to leave the rendering on either side of them at the same
                     * cost -- where, outside math, it would be written a second time
                     * beside the source's own spelling of the formula.
                     */
                    if ($opening) {
                        $unanchored = '';
                    }

                    $inMath = $opening;
                    $afterMath = !$opening;

                    // One spelling downstream, because reviseMath() reads dollars.
                    $s .= '$';
                    continue;
                }

                if ($inMath) {
                    if ($operation !== DpCell::OP_INSERT) {
                        $s .= $srcToken;
                    }
                    continue;
                }

                /*
                 * Page text with no source token to hold it waits here: until something
                 * anchors it, it may yet turn out to belong to a formula.
                 */
                if ($operation === DpCell::OP_INSERT) {
                    if (!$afterMath) {
                        $unanchored .= $pdfToken;
                    }
                    continue;
                }

                if ($operation === DpCell::OP_DELETE) {
                    /*
                     * An invisible character prints nothing, so the page can never
                     * account for it and it takes a free deletion. That is about the
                     * accounting, not about the text: the bbl reader keeps it, so it
                     * is written out here rather than dropped.
                     */
                    if (in_array($srcToken, self::INVISIBLE_CHARACTERS, true)) {
                        $s .= $srcToken;
                    }

                    continue;
                }

                $afterMath = false;

                /*
                 * A ligature is handed on as the bbl spelled it, for the same reason a
                 * formula is. The page shows the glyph it printed, but MetadataString
                 * downstream is what turns -- into "-" and --- into " - ", and taking
                 * the page's dash here would put a spelling in the finished reference
                 * that the bbl reader never produces for the very same entry.
                 */
                $s .= $unanchored.(in_array($srcToken, BblTokenizer::LIGATURES, true)
                    ? $srcToken
                    : $pdfToken);

                $unanchored = '';
            }

            $s .= $unanchored;
        }

        return $s;
    }
}
