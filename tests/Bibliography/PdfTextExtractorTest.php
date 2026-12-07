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
}
