<?php

namespace Dagstuhl\Latex\Tests\Bibliography;

use Dagstuhl\Latex\Bibliography\PdfTextExtractor;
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
}
