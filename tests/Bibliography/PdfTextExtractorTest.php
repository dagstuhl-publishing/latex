<?php

namespace Dagstuhl\Latex\Tests\Bibliography;

use Dagstuhl\Latex\Bibliography\Pdf\PdfTextExtractor;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class PdfTextExtractorTest extends TestCase
{
    private function call(string $method, ...$arguments)
    {
        $reflection = new ReflectionMethod(PdfTextExtractor::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke(new PdfTextExtractor(), ...$arguments);
    }

    private function line(float $height, string ...$words): array
    {
        return array_map(
            fn(string $text): array => [ 'text' => $text, 'height' => $height, 'x' => 100.0, 'page' => 1 ],
            $words
        );
    }

    /*
     * 25379/6: a footnote at the foot of the page before carried the marker 6, which is
     * what the next entry was waiting for, so the entry began at the footnote and the
     * resolver was handed its text. The bibliography is set larger than a footnote.
     */
    public function testAFootnoteMarkerDoesNotTakeTheEntryFromTheLineThatStartsIt(): void
    {
        $lines = [
            $this->line(8.0, '1', 'Alpha.'),
            $this->line(8.0, '2', 'Beta.'),
            $this->line(5.2, '3', 'assuming', 'this', 'is', 'the', 'base', 'case'),
            $this->line(8.0, '3', 'Gamma.'),
        ];

        $first = $this->call('getLabelPositions', $lines, 3);

        $this->assertSame(2, $first[3], 'the first pass is expected to take the footnote');

        $refined = $this->call('withoutMissizedLabels', $lines, $first, 3);

        $this->assertSame([ 1 => 0, 2 => 1, 3 => 3 ], $refined);
    }

    public function testLabelsOfTheBibliographysOwnSizeAreLeftAlone(): void
    {
        $lines = [
            $this->line(8.0, '1', 'Alpha.'),
            $this->line(8.0, '2', 'Beta.'),
            $this->line(8.0, '3', 'Gamma.'),
        ];

        $first = $this->call('getLabelPositions', $lines, 3);

        $this->assertSame($first, $this->call('withoutMissizedLabels', $lines, $first, 3));
    }

    private function joined(string $entry, array $tokens): array
    {
        return $this->call('joinBrokenTokens', [ 1 => $tokens ], [ 0 => $entry ])[1];
    }

    /*
     * 23976/12: the author split an swh identifier with \linebreak so it would fit.
     * The page shows the halves on two lines and pdftotext hands back two words; only
     * the entry still knows they are one.
     */
    public function testAWordSplitByABreakMacroComesBackWhole(): void
    {
        $this->assertSame(
            [ 'swhId:', 'swh:1:dir:e82fa8e26998cfb', '(visited' ],
            $this->joined(
                '\bibitem{k} Software, swhId: \texttt{swh:1:dir:e82fa8e\linebreak26998cfb} (visited on 2026-02-02).',
                [ 'swhId:', 'swh:1:dir:e82fa8e', '26998cfb', '(visited' ]
            )
        );
    }

    public function testABreakWithASpaceBesideItLeavesTheWordsApart(): void
    {
        $this->assertSame(
            [ 'one', 'two' ],
            $this->joined('\bibitem{k} one \linebreak two', [ 'one', 'two' ])
        );
    }

    private function box(float $x, float $right, float $height = 12.3): array
    {
        return [ 'text' => 'x', 'x' => $x, 'right' => $right, 'height' => $height, 'page' => 1 ];
    }

    /*
     * 24311/40: a raised ® set hard against "Trends", in a paper whose gaps give no
     * threshold. Its box starts 0.0016 from where the word ends, so there is no room
     * for a space, and without this it came back as a word of its own.
     */
    public function testBoxesSetAgainstEachOtherAreGluedWithoutAThreshold(): void
    {
        $this->assertTrue($this->call('isGlued', $this->box(300.0, 331.4774), $this->box(331.479, 336.0), NULL));
    }

    public function testASpaceIsNotGluedWithoutAThreshold(): void
    {
        $this->assertFalse($this->call('isGlued', $this->box(300.0, 336.0059), $this->box(339.882, 348.1), NULL));
    }

    public function testAThresholdStillDecidesWhereThereIsOne(): void
    {
        $previous = $this->box(300.0, 331.4774);

        $this->assertTrue($this->call('isGlued', $previous, $this->box(331.9, 336.0), 0.88));
        $this->assertFalse($this->call('isGlued', $previous, $this->box(332.6, 336.0), 0.88));
    }

    private function word(string $text, float $x, float $right, float $y, float $height = 8.0): array
    {
        return [ 'text' => $text, 'x' => $x, 'right' => $right, 'center' => $y,
                 'bottom' => $y + 3, 'height' => $height, 'page' => 1 ];
    }

    /* set at size 8 and spacing 10, which is what the fixtures below are */
    private const SET = [ 8.0, 10.0 ];

    /* two columns of entries, the right one carrying on from the left */
    private function twoColumnPage(): array
    {
        $words = [];

        foreach ([ [ 10.0, '1', '3' ], [ 30.0, '2', '4' ] ] as [ $y, $leftLabel, $rightLabel ]) {
            $words[] = $this->word($leftLabel, 100, 110, $y);
            $words[] = $this->word('Author', 120, 200, $y);
            $words[] = $this->word($rightLabel, 300, 310, $y);
            $words[] = $this->word('Author', 320, 400, $y);
            $words[] = $this->word('continued', 120, 200, $y + 10);
            $words[] = $this->word('continued', 320, 400, $y + 10);
        }

        return $words;
    }

    public function testTheGutterIsFoundWhereTheEntriesCarryOnAcrossIt(): void
    {
        $this->assertSame([ 201.0, 10.0, 40.0 ], $this->call('columnSplit', $this->twoColumnPage(), self::SET));
    }

    /*
     * A hanging indent is a strip of empty page too. What it has not got is entries
     * on its left carrying on into entries on its right, so no width or balance has
     * to be named to tell the two apart.
     */
    public function testAHangingIndentIsNotMistakenForAGutter(): void
    {
        $words = [];

        foreach ([ [ 10.0, '1' ], [ 30.0, '2' ], [ 50.0, '3' ] ] as [ $y, $label ]) {
            $words[] = $this->word($label, 100, 110, $y);
            $words[] = $this->word('Author and title of the entry', 130, 400, $y);
            $words[] = $this->word('continued across a second line', 130, 400, $y + 10);
        }

        $this->assertNull($this->call('columnSplit', $words, self::SET));
    }

    /*
     * Where the bibliography opens partway down a page, the paper above it is still
     * set across the full width. Splitting those lines would tear each of them in
     * two, and the right halves would come back as a column that is not there.
     */
    /*
     * p001-Charpenay: the references end partway down the page and an appendix
     * follows; a footnote at the foot carries a URL in the references' own size that
     * runs clean across the gutter. Size cannot place it outside them. Position does:
     * the appendix opens set apart from the references, and nothing after it counts.
     */
    public function testWhatFollowsTheReferencesDoesNotCloseTheGutter(): void
    {
        $words = array_merge(
            $this->twoColumnPage(),
            [
                $this->word('Appendix', 100, 200, 70.0, 11.0),
                $this->word('the appendix runs the full width', 100, 400, 85.0, 9.0),
                $this->word('https://example.org/a-very-long-address', 100, 400, 120.0),
            ]
        );

        $this->assertSame([ 201.0, 10.0, 40.0 ], $this->call('columnSplit', $words, self::SET));
    }

    /*
     * p004-DosSantos: its running header is set in the references' own size, so size
     * does not tell them apart. It stands apart from everything below it, and opening
     * the box there would lay its full width across the gutter.
     */
    public function testARunningHeaderInTheReferencesSizeIsLeftOut(): void
    {
        $words = array_merge(
            [ $this->word('6:17 a running header across the page', 100, 400, -25.0) ],
            $this->twoColumnPage()
        );

        $this->assertSame([ 201.0, 10.0, 40.0 ], $this->call('columnSplit', $words, self::SET));
    }

    /*
     * p006-Stumme: italics are measured taller than the roman around them -- 10.36
     * against 7.04 -- and two lines of them in a row once read as an appendix and
     * ended the references there. They keep the bibliography's spacing, which is why
     * the spacing decides where the references stop, not the size.
     */
    public function testARunOfItalicsDoesNotEndTheReferences(): void
    {
        $words = array_map(
            fn(array $word): array => in_array($word['center'], [ 20.0, 30.0 ], true)
                ? array_merge($word, [ 'height' => 13.0 ])
                : $word,
            $this->twoColumnPage()
        );

        $this->assertSame([ 201.0, 10.0, 40.0 ], $this->call('columnSplit', $words, self::SET));
    }

    /*
     * The split is measured below the heading and must be applied there too. A line
     * of the paper above it runs the full width, and cutting it at the gutter leaves
     * two halves that come back as lines of a column that does not exist there.
     */
    public function testALineAboveTheHeadingIsNotTornInTwo(): void
    {
        $words = array_merge(
            [
                $this->word('full', 100, 200, 2.0),
                $this->word('width', 300, 400, 2.0),
                $this->word('References', 100, 160, 5.0),
            ],
            $this->twoColumnPage()
        );

        $assigned = $this->call('inColumns', $words);

        $this->assertSame(0, $assigned[0]['column'], 'left half of a full-width line');
        $this->assertSame(0, $assigned[1]['column'], 'right half of the same line');

        $beneath = array_filter(
            $assigned,
            fn(array $word): bool => $word['center'] >= 10.0 AND $word['x'] >= 300
        );

        $this->assertNotSame([], $beneath);

        foreach ($beneath as $word) {
            $this->assertSame(1, $word['column'], 'right of the gutter, below the heading');
        }
    }

    /*
     * p002-Bruns: its last page carries four lines of bibliography and no more, and
     * entries that short open no gutter between them. Every full page before it is
     * set in the same two columns and says where they divide, so the division is
     * carried over -- from the pages of like parity, the margins being mirrored.
     */
    public function testAPageTooShortToShowAGutterTakesTheDivisionFromTheOthers(): void
    {
        $tail = array_map(
            fn(array $word): array => array_merge($word, [ 'page' => 3 ]),
            [
                $this->word('continued', 120, 200, 10.0),
                $this->word('9', 300, 310, 10.0),
                $this->word('Author', 320, 400, 10.0),
                $this->word('continued', 120, 200, 20.0),
                $this->word('Author', 320, 400, 20.0),
            ]
        );

        $words = array_merge(
            [ $this->word('References', 100, 160, 5.0, 11.0) ],
            $this->twoColumnPage(),
            $tail
        );

        $this->assertNull(
            $this->call('columnSplit', $tail, self::SET),
            'the short page cannot find a gutter of its own'
        );

        foreach ($this->call('inColumns', $words) as $word) {
            if ($word['page'] !== 3) { continue; }

            $this->assertSame(
                $word['x'] >= 300 ? 1 : 0,
                $word['column'],
                sprintf("'%s' at x=%.0f", $word['text'], $word['x'])
            );
        }
    }

    public function testAColumnBreakEndsTheFlowJustAsAPageBreakDoes(): void
    {
        $here = [ [ 'page' => 1, 'column' => 0, 'center' => 10.0 ] ];

        $this->assertTrue($this->call('flowsOn', $here, [ [ 'page' => 1, 'column' => 0, 'center' => 20.0 ] ]));
        $this->assertFalse($this->call('flowsOn', $here, [ [ 'page' => 1, 'column' => 1, 'center' => 20.0 ] ]));
        $this->assertFalse($this->call('flowsOn', $here, [ [ 'page' => 2, 'column' => 0, 'center' => 20.0 ] ]));
    }

    public function testARunStepsOverANumberThatOpensNoEntry(): void
    {
        $this->assertSame(
            [ 96, 97, 98, 99 ],
            $this->call('longestRun', [ 96, 97, 2838, 98, 99 ])
        );
    }

    private function placed(string $text, float $x, float $y, int $column): array
    {
        $word = $this->word($text, $x, $x + 10, $y);
        $word['column'] = $column;

        return [ $word ];
    }

    /*
     * p002-Lacerda: measuring a page as one piece averages the indents of both its
     * columns, and then every line of the left column starts left of the result and
     * reads as a margin note. Three entries were lost that way, and the token walk,
     * which waits for the first label, then produced nothing for the whole paper.
     */
    public function testEachColumnIsMeasuredAgainstItsOwnIndents(): void
    {
        $lines = [
            $this->placed('1', 100.0, 10.0, 0),
            $this->placed('continued', 120.0, 20.0, 0),
            $this->placed('5', 300.0, 10.0, 1),
            $this->placed('continued', 320.0, 20.0, 1),
        ];

        $columns = $this->call('getColumns', $lines, [ '1:10' => true ]);

        $this->assertSame(
            [
                '1:0' => [ 'label' => 100.0, 'continuation' => 120.0 ],
                '1:1' => [ 'label' => 300.0, 'continuation' => 320.0 ],
            ],
            $columns
        );

        $this->assertFalse(
            $this->call('isMarginLine', $lines[1], $columns),
            'a left-column line is not a margin note for starting left of the right column'
        );
    }
}
