<?php

namespace Dagstuhl\Latex\Bibliography\Pdf;

use Dagstuhl\Latex\LatexStructures\LatexMacro;
use Dagstuhl\Latex\LatexStructures\LatexString;
use Dagstuhl\Latex\Strings\MetadataString;
use Dagstuhl\Latex\Utilities\Filesystem;
use DOMDocument;

/*
The text the page actually shows, cut into one word list per bibliography entry.

pdftotext gives every word a box; everything here is the work of turning those boxes
back into reading order -- lines, columns, the bibliography's own region of the page,
and the words a line break or a font change had split apart.
*/
class PdfTextExtractor
{
    private const LINE_TOLERANCE = 2.5;
    private const BIBLIOGRAPHY_HEADING = 'References';
    private const MINIMUM_GAP_SAMPLE = 200;
    private const GAP_BIN_COUNT = 30;
    private const GLUE_CLUSTER_SHARE = 0.01;
    private const TROUGH_PEAK_SHARE = 0.01;
    private const SCRIPT_OFFSET_RATIO = 0.03;
    private const LABEL_HEIGHT_TOLERANCE = 0.2;
    private const SIZE_SAMPLE = 12;
    private const TOUCHING_SHARE = 0.02;
    private const MAX_TAIL_PAGES = 10;
    private const TAIL_SHARE = 0.35;
    public const SUPERSCRIPTS = [
        '0' => "\u{2070}", '1' => "\u{00B9}", '2' => "\u{00B2}", '3' => "\u{00B3}", '4' => "\u{2074}",
        '5' => "\u{2075}", '6' => "\u{2076}", '7' => "\u{2077}", '8' => "\u{2078}", '9' => "\u{2079}",
        '+' => "\u{207A}", '-' => "\u{207B}", '=' => "\u{207C}", '(' => "\u{207D}", ')' => "\u{207E}",
        'n' => "\u{207F}", 'i' => "\u{2071}"
    ];

    public const SUBSCRIPTS = [
        '0' => "\u{2080}", '1' => "\u{2081}", '2' => "\u{2082}", '3' => "\u{2083}", '4' => "\u{2084}",
        '5' => "\u{2085}", '6' => "\u{2086}", '7' => "\u{2087}", '8' => "\u{2088}", '9' => "\u{2089}",
        '+' => "\u{208A}", '-' => "\u{208B}", '=' => "\u{208C}", '(' => "\u{208D}", ')' => "\u{208E}",
        'a' => "\u{2090}", 'e' => "\u{2091}", 'o' => "\u{2092}", 'x' => "\u{2093}", 'h' => "\u{2095}",
        'k' => "\u{2096}", 'l' => "\u{2097}", 'm' => "\u{2098}", 'n' => "\u{2099}", 'p' => "\u{209A}",
        's' => "\u{209B}", 't' => "\u{209C}"
    ];

    /*
     * $lineEnds comes back alongside the tokens: for each entry, the indices of the
     * tokens the page set last on their line. Only there did TeX break anything, and
     * only there may a hyphen be read as a break rather than as the author's own.
     */
    public function getPdfTokens(?string $pdfPath, array $bblEntries, array &$lineEnds = []): array
    {
        $lineEnds = [];

        $byEntry = $this->joinBrokenTokens(
            $this->getTokensByEntry($pdfPath, count($bblEntries), $lineEnds), $bblEntries, $lineEnds
        );

        return array_map(fn(array $words): array => array_map($this->composed(...), $words), $byEntry);
    }

    private function composed(string $word): string
    {
        $normalized = \Normalizer::normalize($word, \Normalizer::FORM_C);

        return $normalized === false ? $word : $normalized;
    }

    /*
     * The entry written the way the page would show it, so the two can be compared.
     * Which characters count as the same is Normalization's table, the one the
     * matcher anchors with: the extractor kept its own until the two drifted apart
     * over which spaces to fold.
     *
     * A tilde is a space here although it is not in that table, because the text
     * this is given comes straight from the entry and has not been through
     * tildes().
     */
    private function canonicalize(string $text): string
    {
        foreach (Normalization::EQUIVALENT as $target => $characters) {
            $text = str_replace($characters, $target, $text);
        }

        foreach (Normalization::SEQUENCES as $target => $sequences) {
            $text = str_replace($sequences, $target, $text);
        }

        return preg_replace('/-+/', '-', str_replace('~', ' ', $text));
    }

    private function getDashPattern(): string
    {
        return '~['.preg_quote('-'.implode('', Normalization::EQUIVALENT['-']), '~').']$~u';
    }

    private function normalizedEntry(string $entry): string
    {
        try {
            return (new MetadataString($entry))->normalizeMacro(true)->getString();
        }
        catch (\Throwable $exception) {
            return $entry;
        }
    }

    private function joinBrokenTokens(array $tokensByEntry, array $entries, array &$lineEnds = []): array
    {
        foreach ($tokensByEntry as $number => $tokens) {

            $ends = $lineEnds[$number] ?? [];
            $joinedEnds = [];

            $latexString = new LatexString($entries[$number - 1] ?? '');

            $unbreakables = array_map(
                fn(LatexMacro $macro): string => $macro->getArgument(),
                array_merge($latexString->getMacros('path'), $latexString->getMacros('url'))
            );

            /*
             * A break macro with nothing but word characters on either side says the
             * author split one word to make it fit. The page then shows the halves on
             * two lines and pdftotext hands back two words, so only the entry still
             * knows they belong together. A break with a space beside it is left
             * alone: the page shows a space there too.
             */
            if (preg_match_all(
                '/([^\s{}\\\\]+)\\\\(?:linebreak|newline|break)([^\s{}\\\\]+)/',
                $entries[$number - 1] ?? '',
                $broken,
                PREG_SET_ORDER
            )) {
                foreach ($broken as $match) {
                    $unbreakables[] = $match[1].$match[2];
                }
            }

            $converted = $this->normalizedEntry($entries[$number - 1] ?? '');

            $stripped = preg_replace('/\\\\[a-zA-Z]+|[{}]/', '', $converted);

            $squashed = $this->canonicalize(preg_replace('/\s+/', '', $stripped));

            /*
             * The entry as it was written, spacing and all, for the candidate that
             * keeps its dash. Squashed, "bi- and" and "bi-and" are one string, so the
             * two cannot be told apart and joining them spends the space between
             * them. The conversion above is no help either: it sets its own spacing
             * around a dash. Only the entry itself still knows.
             */
            $spaced = $this->canonicalize(preg_replace(
                '/\s+/', ' ',
                preg_replace('/\\\\[a-zA-Z]+|[{}$]/', '', $entries[$number - 1] ?? '')
            ));

            $joined = [];

            for ($i = 0; $i < count($tokens); $i++) {

                $token = $tokens[$i];

                foreach ($unbreakables as $unbreakable) {

                    if ($token === $unbreakable OR !str_starts_with($unbreakable, $token)) {
                        continue;
                    }

                    $candidate = $token;
                    $last = $i;

                    while (strlen($candidate) < strlen($unbreakable) AND isset($tokens[$last + 1])) {
                        $candidate .= $tokens[++$last];
                    }

                    if (str_starts_with($candidate, $unbreakable)) {
                        $token = $candidate;
                        $i = $last;
                        break;
                    }
                }

                if (preg_match($this->getDashPattern(), $token) === 1 AND isset($tokens[$i + 1])) {

                    $trimmed = preg_replace($this->getDashPattern(), '', $token);

                    $candidates = $trimmed === '' ? [] : [
                        [ $trimmed.$tokens[$i + 1], $squashed ],
                        [ $token.$tokens[$i + 1], $spaced ],
                    ];

                    foreach ($candidates as [ $candidate, $haystack ]) {

                        if (str_contains($haystack, $this->canonicalize(preg_replace('/[^\w]+$/u', '', $candidate)))) {
                            $token = $candidate;
                            $i++;
                            break;
                        }
                    }
                }

                $joined[] = $token;
                $joinedEnds[] = in_array($i, $ends, true);
            }

            $lineEnds[$number] = array_keys(array_filter($joinedEnds));
            $tokensByEntry[$number] = $joined;
        }

        return $tokensByEntry;
    }

    private function getTokensByEntry(?string $pdfPath, int $entryCount, array &$lineEnds = []): array
    {
        $pages = $this->getPageCount($pdfPath);
        $window = $pages === NULL ? 0 : max(1, (int) floor(min(self::MAX_TAIL_PAGES, self::TAIL_SHARE * $pages)));

        $partial = ($window > 0 AND $window < $pages);

        $allLines = $partial
            ? $this->getPdfLines($pdfPath, $pages - $window + 1, $pages)
            : $this->getPdfLines($pdfPath);

        $lines = $this->getBibliographyLines($allLines, $entryCount);

        /*
         * A miss reads the document again, whole. Reading only the pages not yet read
         * and putting the two together was cheaper, but which columns a page has is
         * decided from the bibliography's heading, and a tail that does not reach back
         * to the heading gets no columns at all -- the bibliography then came back
         * split on the pages before the cut and merged on the pages after it.
         */
        if (count($lines) === 0 AND $partial) {
            $allLines = $this->getPdfLines($pdfPath);
            $lines = $this->getBibliographyLines($allLines, $entryCount);
        }

        $threshold = $this->getGlueThreshold($allLines);

        $labelColumns = [];

        foreach ($lines as $line) {
            foreach ($line as $word) {
                if (ctype_digit($word['text'])) {
                    $labelColumns[$word['page']] = min($labelColumns[$word['page']] ?? $word['x'], $word['x']);
                }
            }
        }

        $tokens = [];
        $lineEnds = [];
        $number = 0;

        foreach ($lines as $line) {

            $startOfLine = true;
            $previous = NULL;
            $baseline = $this->getLineMedian($line, 'bottom');
            $height = $this->getLineMedian($line, 'height');

            foreach ($line as $word) {

                if ($word['x'] < ($labelColumns[$word['page']] ?? INF)) {
                    continue;
                }

                if ($startOfLine AND $word['text'] === (string)($number + 1)) {
                    $tokens[++$number] = [];
                    $startOfLine = false;
                    continue;
                }

                $startOfLine = false;

                if ($number > 0) {

                    $last = count($tokens[$number]) - 1;

                    if ($last >= 0 AND $previous !== NULL AND $this->isGlued($previous, $word, $threshold)) {
                        $tokens[$number][$last] .= $this->getScriptText($word, $baseline, $height);
                    }
                    else {
                        $tokens[$number][] = $word['text'];
                    }
                }

                $previous = $word;
            }

            /*
             * Whatever this line left behind ends it. A line that contributed nothing
             * -- its words all stood left of the label column -- ends nothing.
             */
            if ($number > 0 AND count($tokens[$number]) > 0) {
                $lineEnds[$number][count($tokens[$number]) - 1] = TRUE;
            }
        }

        foreach ($lineEnds as $entry => $marks) { $lineEnds[$entry] = array_keys($marks); }

        return $tokens;
    }

    private function getGlueThreshold(array $lines): ?float
    {
        $gaps = [];

        foreach ($lines as $line) {

            for ($i = 1; $i < count($line); $i++) {

                $gap = $line[$i]['x'] - $line[$i - 1]['right'];

                if ($gap > -$line[$i - 1]['height']) {
                    $gaps[] = max(0.0, $gap);
                }
            }
        }

        if (count($gaps) < self::MINIMUM_GAP_SAMPLE) {
            return NULL;
        }

        sort($gaps);

        $median = $gaps[(int) floor(count($gaps) / 2)];
        $width = $median / self::GAP_BIN_COUNT;

        if ($width <= 0) {
            return NULL;
        }

        $bins = [];

        foreach ($gaps as $gap) {

            if ($gap <= $median) {
                $bins[(int) floor($gap / $width)] = ($bins[(int) floor($gap / $width)] ?? 0) + 1;
            }
        }

        if (count($bins) === 0) {
            return NULL;
        }

        // The glue cluster is itself bimodal -- boxes touch at zero and kern at
        // half a unit -- so an empty bin alone does not mark the boundary. Among
        // the near-empty bins, the trough is the one that leaves most weight on
        // both sides; an accidental hole inside either cluster leaves little on
        // one of them. That is why a short window and the whole document agree.
        $limit = max(1.0, max($bins) * self::TROUGH_PEAK_SHARE);
        $trough = NULL;
        $balance = 0;

        // Only well below a typical space: the median gap is one, so the trough
        // cannot be near it. Without this the balance drifts to the median and
        // whole sentences glue into a single token.
        for ($i = 1; $i < self::GAP_BIN_COUNT / 3; $i++) {

            if (($bins[$i] ?? 0) > $limit) {
                continue;
            }

            $below = 0;
            $above = 0;

            foreach ($bins as $index => $count) {

                if ($index < $i) {
                    $below += $count;
                }
                elseif ($index > $i) {
                    $above += $count;
                }
            }

            if (min($below, $above) > $balance) {
                $balance = min($below, $above);
                $trough = $i;
            }
        }

        if ($trough === NULL OR $balance < self::GLUE_CLUSTER_SHARE * count($gaps)) {
            return NULL;
        }

        return $trough * $width;
    }

    private function isGlued(array $previous, array $word, ?float $threshold): bool
    {
        if ($word['page'] !== $previous['page']) {
            return false;
        }

        $gap = $word['x'] - $previous['right'];

        // Overlapping boxes are glued harder than touching ones, so a small
        // negative gap counts; a large one is a line-wrap artefact.
        if ($gap <= -$previous['height']) {
            return false;
        }

        // Boxes set hard against each other leave no room for a space, which takes
        // no threshold to see. A fifth of the corpus yields none -- too few gaps, or
        // too evenly spread to find a trough -- and there a raised ® set against the
        // word before it came back as a word of its own. A space here runs about a
        // quarter of the glyph height and the kerning about a twentieth, while boxes
        // meant to touch come within a thousandth.
        return $threshold === NULL
            ? $gap < self::TOUCHING_SHARE * $previous['height']
            : $gap < $threshold;
    }

    private function getScriptText(array $word, float $baseline, float $height): string
    {
        $offset = ($word['bottom'] - $baseline) / max(0.1, $height);

        if (abs($offset) < self::SCRIPT_OFFSET_RATIO) {
            return $word['text'];
        }

        return $this->toScript($word['text'], $offset < 0) ?? $word['text'];
    }

    private function getLineMedian(array $line, string $key): float
    {
        return $this->getMedian(array_column($line, $key));
    }

    private function toScript(string $text, bool $raised): ?string
    {
        $map = $raised ? self::SUPERSCRIPTS : self::SUBSCRIPTS;
        $script = '';

        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $character) {

            if (!isset($map[$character])) {
                return NULL;
            }

            $script .= $map[$character];
        }

        return $script;
    }

    /*
     * The words of a page grouped by the line they sit on, the lines in reading
     * order and each line's words from left to right.
     */
    /*
     * Whether two lines are set one under the other, which a column break ends just
     * as a page break does: the next line starts again at the top, so the distance
     * between them says nothing about whether the bibliography carries on.
     */
    private function flowsOn(?array $previous, ?array $line): bool
    {
        return $previous !== NULL AND $line !== NULL
            AND $previous[0]['page'] === $line[0]['page']
            AND ($previous[0]['column'] ?? 0) === ($line[0]['column'] ?? 0);
    }

    private function byBaseline(array $words): array
    {
        usort($words, fn(array $a, array $b) => $a['center'] <=> $b['center']);

        $baselines = [];
        $center = NULL;

        foreach ($words as $word) {
            if ($center === NULL OR abs($word['center'] - $center) > self::LINE_TOLERANCE) {
                $baselines[] = [];
                $center = $word['center'];
            }

            $baselines[count($baselines) - 1][] = $word;
        }

        return array_map(function (array $line): array {
            usort($line, fn(array $a, array $b) => $a['x'] <=> $b['x']);

            return $line;
        }, $baselines);
    }

    /*
     * How far each line sits below the line above it in the same column -- the
     * nearest line above that shares some of its width. NULL where there is none.
     *
     * Measured along a column so that two columns set on offset baselines do not
     * read as one column at half the spacing.
     */
    private function gapsAbove(array $baselines): array
    {
        $gaps = [];

        foreach ($baselines as $index => $line) {

            $gaps[$index] = NULL;
            $from = $line[0]['x'];
            $to = end($line)['right'];

            for ($above = $index - 1; $above >= 0; $above--) {
                if ($baselines[$above][0]['x'] < $to AND end($baselines[$above])['right'] > $from) {
                    $gaps[$index] = $line[0]['center'] - $baselines[$above][0]['center'];
                    break;
                }
            }
        }

        return $gaps;
    }

    /*
     * The size the bibliography is set in and the spacing it is set at, both measured
     * from the lines that follow its heading.
     *
     * The size tells the references from the running header and the paper's own text.
     * The spacing tells them from whatever comes after: italics are measured taller
     * than the roman around them, often taller than an appendix is, but they keep the
     * spacing of the lines they sit among.
     */
    private function bibliographySize(array $words): ?array
    {
        $byPage = [];

        foreach ($words as $word) { $byPage[$word['page']][] = $word; }

        ksort($byPage);
        $baselines = [];

        foreach ($byPage as $pageWords) {
            foreach ($this->byBaseline($pageWords) as $line) { $baselines[] = $line; }
        }

        foreach ($baselines as $index => $line) {

            if (count($line) !== 1 OR $line[0]['text'] !== self::BIBLIOGRAPHY_HEADING) {
                continue;
            }

            $sample = array_slice($baselines, $index + 1, self::SIZE_SAMPLE);

            if (count($sample) < 2) { return NULL; }

            $heights = array_map(fn(array $entry): float => $this->getLineMedian($entry, 'height'), $sample);
            $gaps = array_values(array_filter($this->gapsAbove($sample), fn(?float $gap): bool => $gap !== NULL));

            return $gaps === [] ? NULL : [ $this->getMedian($heights), $this->getMedian($gaps) ];
        }

        return NULL;
    }

    /*
     * The stretch of a page the references hold.
     *
     * It starts at the first line set in their size -- below the heading, on the page
     * the heading is on, since what stands above it is the paper. It ends where two
     * lines in a row are set apart from the ones above them by more than the
     * bibliography's own spacing: an appendix opens with a gap and keeps a wider one,
     * and a footnote sits apart at the foot of the page.
     *
     * Size does not end it. Italics are measured taller than the roman around them --
     * taller, often, than an appendix -- and a run of them would read as different
     * material. Their spacing is the bibliography's, which is why spacing decides.
     *
     * One line set apart is let through and two are not: a single wider gap inside a
     * bibliography is an oddity, two in a row are the page turning to something else.
     */
    private function referenceBox(array $baselines, array $set): array
    {
        [ $size, $leading ] = $set;

        foreach ($baselines as $index => $line) {
            if (count($line) === 1 AND $line[0]['text'] === self::BIBLIOGRAPHY_HEADING) {
                $baselines = array_values(array_slice($baselines, $index + 1));
                break;
            }
        }

        $gaps = $this->gapsAbove($baselines);
        $apart = fn(int $index): bool
            => $gaps[$index] !== NULL AND $gaps[$index] > (1 + self::LABEL_HEIGHT_TOLERANCE) * $leading;

        /*
         * The first line of the references' size that the next line follows at their
         * spacing. A running header can be set in that size too -- in one paper it is --
         * but it stands apart from everything under it, and opening the box there lays
         * its full width across the gutter.
         */
        $first = NULL;

        foreach ($baselines as $index => $line) {

            if (abs($this->getLineMedian($line, 'height') - $size) > self::LABEL_HEIGHT_TOLERANCE * $size) {
                continue;
            }

            if (isset($baselines[$index + 1]) AND $apart($index + 1)) {
                continue;
            }

            $first = $index;
            break;
        }

        if ($first === NULL) { return []; }

        $last = count($baselines) - 1;

        for ($i = $first + 1; $i < count($baselines); $i++) {
            if ($apart($i) AND isset($baselines[$i + 1]) AND $apart($i + 1)) {
                $last = $i - 1;
                break;
            }
        }

        return array_slice($baselines, $first, $last - $first + 1);
    }

    /*
     * The numbers that open a line on one side of a band, in the order they are read.
     */
    private function openingNumbers(array $baselines, ?float $from, ?float $to): array
    {
        $numbers = [];

        foreach ($baselines as $line) {

            $side = array_values(array_filter(
                $line,
                fn(array $word): bool => ($from === NULL OR $word['right'] <= $from)
                    AND ($to === NULL OR $word['x'] >= $to)
            ));

            if ($side !== [] AND ctype_digit($side[0]['text'])) {
                $numbers[] = (int) $side[0]['text'];
            }
        }

        return $numbers;
    }

    /*
     * The longest stretch of those numbers that counts up one at a time.
     *
     * Not every line that opens with a number opens an entry: a continuation line can
     * begin with a page number, and one did -- 2838 sits between 104 and 105 in the
     * left column of page 34. Asking for the run rather than for the whole list steps
     * over it, which is what getLabelPositions() does when it looks for the number it
     * is waiting for and passes over everything else.
     */
    private function longestRun(array $numbers): array
    {
        $best = [];

        foreach ($numbers as $start => $first) {

            $run = [ $first ];

            for ($i = $start + 1; $i < count($numbers); $i++) {
                if ($numbers[$i] === end($run) + 1) { $run[] = $numbers[$i]; }
            }

            if (count($run) > count($best)) { $best = $run; }
        }

        return $best;
    }

    /*
     * Where the references on this page are set in two columns: the x the second
     * column begins at, and the heights between which that holds.
     *
     * Nothing is assumed about where the gutter runs or how wide it is. Every stretch
     * of the box carrying no ink is a candidate, and the enumeration settles it: the
     * entries right of the gutter carry on from the ones left of it. A hanging indent
     * is such a stretch too, with labels on one side and nothing but text on the
     * other, so it is never taken for a gutter.
     *
     * Labels are left out of the sweep, because a label belongs to its column and
     * reaches left into the gutter -- which is why both sides are then counted from
     * where the band opens, the band having run on over them.
     */
    private function columnSplit(array $words, array $set): ?array
    {
        $box = $this->referenceBox($this->byBaseline($words), $set);

        if (count($box) < 2) {
            return NULL;
        }

        $covered = [];

        foreach ($box as $line) {
            foreach ($line as $word) {

                if (ctype_digit($word['text'])) { continue; }

                for ($i = (int) floor($word['x']); $i <= (int) ceil($word['right']); $i++) {
                    $covered[$i] = true;
                }
            }
        }

        if ($covered === []) { return NULL; }

        $keys = array_keys($covered);
        $bands = [];
        $start = NULL;

        for ($i = min($keys); $i <= max($keys); $i++) {
            if (!isset($covered[$i])) { $start ??= $i; }
            elseif ($start !== NULL) { $bands[] = [ $start, $i - 1 ]; $start = NULL; }
        }

        usort($bands, fn(array $a, array $b) => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));

        foreach ($bands as [ $from, $to ]) {

            $left = $this->longestRun($this->openingNumbers($box, $from, NULL));
            $right = $this->longestRun($this->openingNumbers($box, NULL, $from));

            if ($left !== [] AND $right !== [] AND $right[0] === end($left) + 1) {
                /*
                 * The cut is where the band opens, not its middle. The band runs on over
                 * the right column's labels, which hang out into it, so its middle lies
                 * right of them -- and a label filed with the left column joins the end
                 * of the line before it and stops opening anything.
                 */
                /*
                 * The heights are those of every word in the box, not of the first word
                 * on its first and last lines: the words of one line differ a little in
                 * height, and the top line of the right column sat a fraction above the
                 * word the range had been measured from.
                 */
                $centers = [];

                foreach ($box as $line) {
                    foreach ($line as $word) { $centers[] = $word['center']; }
                }

                return [ (float) $from, min($centers), max($centers) ];
            }
        }

        return NULL;
    }

    /*
     * Each word told which column of its page it belongs to. One column everywhere
     * means column 0 everywhere, and the ordering below is then the one this has
     * always used.
     */
    /*
     * The heights a page's references run between, NULL where it has none.
     */
    private function boxExtent(array $box): ?array
    {
        $centers = [];

        foreach ($box as $line) {
            foreach ($line as $word) { $centers[] = $word['center']; }
        }

        return $centers === [] ? NULL : [ min($centers), max($centers) ];
    }

    /*
     * Whether a word of the box is set across this x, which no column may be cut at.
     */
    private function crosses(array $box, float $x): bool
    {
        foreach ($box as $line) {
            foreach ($line as $word) {
                if ($word['x'] < $x AND $word['right'] > $x) { return true; }
            }
        }

        return false;
    }

    /*
     * Each word told which column of its page it belongs to. One column everywhere
     * means column 0 everywhere, and the ordering is then the one this has always
     * used.
     *
     * A page that cannot answer for itself is answered by the rest of the document.
     * Where the references run out after a few lines there is no gutter left to find
     * -- the entries are too short to open one -- although every full page before it
     * is set in the same two columns and says where they divide. The division is the
     * layout's, not the page's, so it is carried over, from the pages of like parity
     * because the margins are mirrored.
     *
     * Only a document that has shown its gutter somewhere has one to carry, so a
     * bibliography set in one column has nothing to borrow and nothing changes. The
     * carried division is refused where a word of the page is set across it.
     */
    private function inColumns(array $words): array
    {
        $set = $this->bibliographySize($words);
        $byPage = [];

        foreach ($words as $index => $word) {
            $byPage[$word['page']][$index] = $word;
        }

        $boxes = [];
        $extents = [];
        $splits = [];

        if ($set !== NULL) {
            foreach ($byPage as $page => $pageWords) {

                $box = $this->referenceBox($this->byBaseline($pageWords), $set);
                $extent = $this->boxExtent($box);

                if ($extent === NULL) { continue; }

                $boxes[$page] = $box;
                $extents[$page] = $extent;
                $split = $this->columnSplit($pageWords, $set);

                if ($split !== NULL) { $splits[$page] = $split[0]; }
            }
        }

        foreach ($extents as $page => [ $top, $bottom ]) {

            if (isset($splits[$page])) { continue; }

            $alike = [];

            foreach ($splits as $other => $x) {
                if ($other % 2 === $page % 2) { $alike[] = $x; }
            }

            if ($alike === []) { continue; }

            $carried = $this->getMedian($alike);

            if (!$this->crosses($boxes[$page], $carried)) { $splits[$page] = $carried; }
        }

        foreach ($byPage as $page => $pageWords) {

            [ $top, $bottom ] = $extents[$page] ?? [ NULL, NULL ];

            foreach ($pageWords as $index => $word) {
                $words[$index]['column'] = (isset($splits[$page])
                    && $word['x'] >= $splits[$page]
                    && $word['center'] >= $top
                    && $word['center'] <= $bottom) ? 1 : 0;
            }
        }

        return $words;
    }

    private function getPdfLines(?string $pdfPath, ?int $first = NULL, ?int $last = NULL): array
    {
        if ($pdfPath === NULL OR !Filesystem::fileExists($pdfPath)) {
            return [];
        }

        $range = $first === NULL ? '' : '-f '.$first.' -l '.$last.' ';

        $command = config('latex.paths.pdf-to-text-bin', 'pdftotext');

        exec($command.' -bbox '.$range.escapeshellarg(Filesystem::storagePath($pdfPath)).' -', $output);

        $internalErrors = libxml_use_internal_errors(true);

        $dom = new DOMDocument();
        $dom->loadXML(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', implode("\n", $output)));

        libxml_use_internal_errors($internalErrors);

        $words = [];

        foreach ($dom->getElementsByTagName('page') as $pageNumber => $page) {
            foreach ($page->getElementsByTagName('word') as $word) {
                $words[] = [
                    'page' => $pageNumber + ($first ?? 1) - 1,
                    'center' => ((float)$word->getAttribute('yMin') + (float)$word->getAttribute('yMax')) / 2,
                    'x' => (float)$word->getAttribute('xMin'),
                    'right' => (float)$word->getAttribute('xMax'),
                    'bottom' => (float)$word->getAttribute('yMax'),
                    'height' => (float)$word->getAttribute('yMax') - (float)$word->getAttribute('yMin'),
                    'text' => $word->textContent
                ];
            }
        }

        $words = $this->inColumns($words);

        usort($words, fn(array $a, array $b) =>
            [ $a['page'], $a['column'], $a['center'] ] <=> [ $b['page'], $b['column'], $b['center'] ]);

        $lines = [];
        $index = -1;
        $center = NULL;
        $page = NULL;
        $column = NULL;

        foreach ($words as $word) {

            if ($word['page'] !== $page OR $word['column'] !== $column
                OR abs($word['center'] - $center) > self::LINE_TOLERANCE) {
                $index++;
                $center = $word['center'];
                $page = $word['page'];
                $column = $word['column'];
            }

            $lines[$index][] = $word;
        }

        return array_map(function (array $line): array {
            usort($line, fn(array $a, array $b) => $a['x'] <=> $b['x']);

            return $line;
        }, $lines);
    }

    private function getPageCount(?string $pdfPath): ?int
    {
        if ($pdfPath === NULL OR !Filesystem::fileExists($pdfPath)) {
            return NULL;
        }

        $command = config('latex.paths.pdf-info-bin', 'pdfinfo');

        exec($command.' '.escapeshellarg(Filesystem::storagePath($pdfPath)), $output);

        foreach ($output as $line) {

            if (preg_match('/^Pages:\s+(\d+)/', $line, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return NULL;
    }

    private function getBibliographyLines(array $lines, int $entryCount): array
    {
        if ($entryCount < 1) {
            return [];
        }

        foreach ($this->getHeadingPositions($lines) as $position) {

            $candidate = array_values(array_slice($lines, $position + 1));
            $labels = $this->getLabelPositions($candidate, $entryCount);

            if (count($labels) === $entryCount) {
                $labels = $this->withoutMissizedLabels($candidate, $labels, $entryCount);

                return $this->getRegion($candidate, $labels, $entryCount);
            }
        }

        $labels = $this->getLabelPositions($lines, $entryCount);

        if (count($labels) !== $entryCount) {
            return [];
        }

        return $this->getRegion($lines, $this->withoutMissizedLabels($lines, $labels, $entryCount), $entryCount);
    }

    private function getHeadingPositions(array $lines): array
    {
        $positions = [];

        foreach ($lines as $index => $line) {
            if (count($line) === 1 AND $line[0]['text'] === self::BIBLIOGRAPHY_HEADING) {
                $positions[] = $index;
            }
        }

        return $positions;
    }

    /*
     * A line opening with the next number in sequence starts that entry.
     *
     * A footnote marker is a number at the start of a line too, and one whose number
     * happens to be the next one takes the entry's place and hands the resolver the
     * footnote's text. What separates them is size: a footnote is set smaller than the
     * bibliography. $height is the size the entries themselves are set in, measured
     * from a first pass, and a candidate that does not match it is not a label.
     */
    private function getLabelPositions(array $lines, int $entryCount, ?float $height = NULL): array
    {
        $labels = [];
        $expected = 1;

        foreach ($lines as $index => $line) {

            if ($line[0]['text'] !== (string)$expected) {
                continue;
            }

            if ($height !== NULL
                AND abs($this->getLineMedian($line, 'height') - $height) > self::LABEL_HEIGHT_TOLERANCE * $height) {
                continue;
            }

            $labels[$expected] = $index;

            if ($expected++ === $entryCount) {
                break;
            }
        }

        return $labels;
    }

    /*
     * The first pass takes whatever opens with the right number. Its labels give the
     * size the bibliography is set in -- one wrong line cannot move a median of many --
     * and the second pass asks for that size, so a footnote marker loses the entry back
     * to the line that really starts it. A second pass that cannot find every entry is
     * discarded: better the first answer than a shorter one.
     */
    private function withoutMissizedLabels(array $lines, array $labels, int $entryCount): array
    {
        $heights = [];

        foreach ($labels as $index) {
            $heights[] = $this->getLineMedian($lines[$index], 'height');
        }

        $height = $this->getMedian($heights);

        if ($height <= 0) {
            return $labels;
        }

        $refined = $this->getLabelPositions($lines, $entryCount, $height);

        return count($refined) === $entryCount ? $refined : $labels;
    }

    private function getRegion(array $lines, array $labels, int $entryCount): array
    {
        $region = array_slice($lines, $labels[1], $labels[$entryCount] - $labels[1] + 1);
        $median = $this->getMedianLineGap($region);
        $threshold = 2 * $median;
        $labelKeys = [];

        foreach ($labels as $index) {
            $label = $lines[$index][0];
            $labelKeys[$label['page'].':'.$label['center']] = true;
        }

        $columns = $this->getColumns($this->removeDetachedLines($region, $threshold), $labelKeys);

        $region = array_values(array_filter(
            $region,
            fn(array $line): bool => !$this->isMarginLine($line, $columns)
        ));

        for ($index = $labels[$entryCount] + 1; isset($lines[$index]); $index++) {

            $gap = $this->flowsOn($lines[$index - 1] ?? NULL, $lines[$index])
                ? $lines[$index][0]['center'] - $lines[$index - 1][0]['center']
                : INF;

            if ($gap > $threshold OR $this->isOutsideBibliography($lines[$index], $columns)) {
                break;
            }

            $region[] = $lines[$index];
        }

        $region = $this->removeDetachedBlocks($region, $threshold, $labelKeys);

        return $this->mergeSubLines($this->removeDetachedLines($region, $threshold), $median);
    }

    private function mergeSubLines(array $lines, float $median): array
    {
        $merged = [];

        foreach ($lines as $index => $line) {

            $previous = $lines[$index - 1] ?? NULL;

            if ($previous !== NULL
                AND $this->flowsOn($previous, $line)
                AND $line[0]['center'] - $previous[0]['center'] < $median / 2) {

                $line = array_merge(array_pop($merged), $line);

                usort($line, fn(array $a, array $b) => $a['x'] <=> $b['x']);
            }

            $merged[] = $line;
        }

        return $merged;
    }

    private function getMedianLineGap(array $lines): float
    {
        $gaps = [];

        foreach ($lines as $index => $line) {
            if ($this->flowsOn($lines[$index - 1] ?? NULL, $line)) {
                $gaps[] = $line[0]['center'] - $lines[$index - 1][0]['center'];
            }
        }

        return $this->getMedian($gaps);
    }

    private function getMedian(array $values): float
    {
        sort($values);

        return count($values) > 0 ? $values[intdiv(count($values), 2)] : INF;
    }

    /*
     * Where each page puts a label and where it puts the lines a label carries.
     *
     * Which lines are labels is known rather than guessed: they are the ones whose
     * number continued the sequence, found when the region was located. Reading it
     * off the first token instead counts a continuation that opens with a volume or
     * a page number as a label, and in a bibliography that is common enough to drag
     * the two columns together until they cannot be told apart.
     */
    /*
     * What a line's indents are measured against: its own column of its own page.
     *
     * Measuring a page as one piece puts the medians of two columns together, and
     * then every line of the left column starts left of them and reads as a margin
     * note. That is how the entries of a left column were lost.
     */
    private function block(array $line): string
    {
        return $line[0]['page'].':'.($line[0]['column'] ?? 0);
    }

    private function getColumns(array $lines, array $labelKeys): array
    {
        $columns = [];

        foreach ($lines as $line) {
            $kind = isset($labelKeys[$line[0]['page'].':'.$line[0]['center']]) ? 'label' : 'continuation';
            $columns[$this->block($line)][$kind][] = $line[0]['x'];
        }

        return array_map(
            fn(array $page): array => array_map(fn(array $positions): float => $this->getMedian($positions), $page),
            $columns
        );
    }

    /*
     * A line that starts left of every column on its page, which no reference does.
     *
     * A running header sits inside the bibliography rather than after it, so the gap
     * tests never reach it: it is the first line of its page, which gives it no gap
     * above, and the reference beneath it is close, which keeps it. What gives it
     * away is horizontal -- it is out in the margin, left of the labels and left of
     * the lines they carry. A label is excused, since it defines the left column and
     * would otherwise be measured against its own median.
     */
    private function isMarginLine(array $line, array $columns): bool
    {
        $page = $columns[$this->block($line)] ?? [];

        if (!isset($page['label'], $page['continuation']) OR ctype_digit($line[0]['text'])) {
            return false;
        }

        return $line[0]['x'] < min($page['label'], $page['continuation']);
    }

    private function isOutsideBibliography(array $line, array $columns): bool
    {
        $page = $columns[$this->block($line)] ?? [];

        if (!isset($page['label'], $page['continuation'])) {
            return false;
        }

        return abs($line[0]['x'] - $page['label']) < abs($line[0]['x'] - $page['continuation']);
    }

    /*
     * A block the bibliography left behind, which is how a footnote gets in.
     *
     * removeDetachedLines() asks of each line whether a neighbour is close, so a run
     * of foreign lines always survives: only its first line is detached, and the rest
     * hold each other in. Asked of the run instead, a footnote is plain -- it opens
     * with a gap far past the usual one and carries none of the numbers the entries
     * are counted by.
     *
     * A run that opens at a page break is left alone however it looks: a reference
     * can spill onto a fresh page and the next label follow much later, and that run
     * carries no label either.
     */
    private function removeDetachedBlocks(array $lines, float $threshold, array $labelKeys): array
    {
        $runs = [];
        $run = [];
        $openedByGap = false;
        $previous = NULL;

        foreach ($lines as $line) {

            $samePage = (
                $this->flowsOn($previous, $line)
            );

            $breaks = (
                $previous !== NULL
                AND (!$samePage OR $line[0]['center'] - $previous[0]['center'] > $threshold)
            );

            if ($breaks AND $run !== []) {
                $runs[] = [ $run, $openedByGap ];
                $run = [];
                $openedByGap = $samePage;
            }

            $run[] = $line;
            $previous = $line;
        }

        if ($run !== []) {
            $runs[] = [ $run, $openedByGap ];
        }

        $kept = [];

        foreach ($runs as [ $lines, $afterGap ]) {

            if ($afterGap AND !$this->carriesLabel($lines, $labelKeys)) {
                continue;
            }

            foreach ($lines as $line) {
                $kept[] = $line;
            }
        }

        return $kept;
    }

    private function carriesLabel(array $lines, array $labelKeys): bool
    {
        foreach ($lines as $line) {
            if (isset($labelKeys[$line[0]['page'].':'.$line[0]['center']])) {
                return true;
            }
        }

        return false;
    }

    private function removeDetachedLines(array $lines, float $threshold): array
    {
        $gaps = [];

        foreach ($lines as $index => $line) {
            $gaps[$index] = $this->flowsOn($lines[$index - 1] ?? NULL, $line)
                ? $line[0]['center'] - $lines[$index - 1][0]['center']
                : INF;
        }

        return array_values(array_filter($lines, fn(array $line, int $index): bool =>
            $gaps[$index] <= $threshold || ($gaps[$index + 1] ?? INF) <= $threshold,
            ARRAY_FILTER_USE_BOTH));
    }
}
