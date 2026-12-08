<?php

namespace Dagstuhl\Latex\Bibliography;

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

    public function getPdfTokens(?string $pdfPath, array $bblEntries): array
    {
        $byEntry = $this->joinBrokenTokens($this->getTokensByEntry($pdfPath, count($bblEntries)), $bblEntries);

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

    private function joinBrokenTokens(array $tokensByEntry, array $entries): array
    {
        foreach ($tokensByEntry as $number => $tokens) {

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
            }

            $tokensByEntry[$number] = $joined;
        }

        return $tokensByEntry;
    }

    private function getTokensByEntry(?string $pdfPath, int $entryCount): array
    {
        $pages = $this->getPageCount($pdfPath);
        $window = $pages === NULL ? 0 : max(1, (int) floor(min(self::MAX_TAIL_PAGES, self::TAIL_SHARE * $pages)));

        $partial = ($window > 0 AND $window < $pages);

        $allLines = $partial
            ? $this->getPdfLines($pdfPath, $pages - $window + 1, $pages)
            : $this->getPdfLines($pdfPath);

        $lines = $this->getBibliographyLines($allLines, $entryCount);

        // A miss only needs the pages not read yet, not the document again.
        if (count($lines) === 0 AND $partial) {
            $allLines = array_merge($this->getPdfLines($pdfPath, 1, $pages - $window), $allLines);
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
        }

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

        usort($words, fn(array $a, array $b) =>
            [ $a['page'], $a['center'] ] <=> [ $b['page'], $b['center'] ]);

        $lines = [];
        $index = -1;
        $center = NULL;
        $page = NULL;

        foreach ($words as $word) {

            if ($word['page'] !== $page OR abs($word['center'] - $center) > self::LINE_TOLERANCE) {
                $index++;
                $center = $word['center'];
                $page = $word['page'];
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

            $gap = $lines[$index][0]['page'] === $lines[$index - 1][0]['page']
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
                AND $previous[0]['page'] === $line[0]['page']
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
            if (isset($lines[$index - 1]) && $lines[$index - 1][0]['page'] === $line[0]['page']) {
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
    private function getColumns(array $lines, array $labelKeys): array
    {
        $columns = [];

        foreach ($lines as $line) {
            $kind = isset($labelKeys[$line[0]['page'].':'.$line[0]['center']]) ? 'label' : 'continuation';
            $columns[$line[0]['page']][$kind][] = $line[0]['x'];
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
        $page = $columns[$line[0]['page']] ?? [];

        if (!isset($page['label'], $page['continuation']) OR ctype_digit($line[0]['text'])) {
            return false;
        }

        return $line[0]['x'] < min($page['label'], $page['continuation']);
    }

    private function isOutsideBibliography(array $line, array $columns): bool
    {
        $page = $columns[$line[0]['page']] ?? [];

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
                $previous !== NULL AND $previous[0]['page'] === $line[0]['page']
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
            $gaps[$index] = isset($lines[$index - 1]) && $lines[$index - 1][0]['page'] === $line[0]['page']
                ? $line[0]['center'] - $lines[$index - 1][0]['center']
                : INF;
        }

        return array_values(array_filter($lines, fn(array $line, int $index): bool =>
            $gaps[$index] <= $threshold || ($gaps[$index + 1] ?? INF) <= $threshold,
            ARRAY_FILTER_USE_BOTH));
    }
}
