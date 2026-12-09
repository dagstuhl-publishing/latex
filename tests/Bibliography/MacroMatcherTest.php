<?php

namespace Dagstuhl\Latex\Tests\Bibliography;

use Dagstuhl\Latex\Bibliography\BblFile;
use Dagstuhl\Latex\Bibliography\Pdf\MacroMatcher;
use Dagstuhl\Latex\Strings\MetadataString;
use Dagstuhl\Latex\Strings\StringHelper;
use PHPUnit\Framework\TestCase;

class MacroMatcherTest extends TestCase
{
    private function resolve(string $entry, string $printed): string
    {
        return (new MacroMatcher())->resolve($entry, $printed);
    }

    /* what Bibliography::converted() makes of a resolved reference */
    private function converted(string $text): string
    {
        $meta = new MetadataString($text);
        $meta->expandMacros(true)->expandMacros(true)->normalizeMacro(true);

        return BblFile::finishedText(
            StringHelper::replaceMultipleWhitespacesByOneBlank(trim($meta->getString()))
        );
    }

    public function testAReferenceThePageAgreesWithComesBackAsPrinted(): void
    {
        $this->assertSame(
            'Smith, J. A Title. Journal, 2020.',
            $this->resolve('\bibitem{k} Smith, J. A Title. Journal, 2020.', 'Smith, J. A Title. Journal, 2020.')
        );
    }

    public function testAnAccentTakesItsLetterFromThePage(): void
    {
        $this->assertSame(
            'Löwe, M. A Title.',
            $this->resolve('\bibitem{k} L\"owe, M. A Title.', 'Löwe, M. A Title.')
        );
    }

    public function testASourceDoubleHyphenIsHandedOnAsTheBblSpelledIt(): void
    {
        $this->assertSame(
            'pages 1--10, 2020.',
            $this->resolve('\bibitem{k} pages 1--10, 2020.', 'pages 1–10, 2020.')
        );
    }

    public function testAnUnknownMacroTakesAnExpansionOnlyThePageHas(): void
    {
        $this->assertSame(
            'In Lecture Notes in Computer Science, 2020.',
            $this->resolve('\bibitem{k} In \LNCS{}, 2020.', 'In Lecture Notes in Computer Science, 2020.')
        );
    }

    public function testALiteralUnderscoreStillMatches(): void
    {
        $this->assertSame(
            'doi 10.1007/x_23.',
            $this->resolve('\bibitem{k} doi 10.1007/x_23.', 'doi 10.1007/x_23.')
        );
    }

    /*
     * A formula is handed on with the delimiters the bbl wrote, so the two spellings
     * do not converge until the conversion, which reads both.
     */
    public function testBothSpellingsOfMathConvertTheSame(): void
    {
        $this->assertSame(
            $this->converted($this->resolve('\\bibitem{k} Over $x^2=1$ here.', 'Over x²=1 here.')),
            $this->converted($this->resolve('\\bibitem{k} Over \\(x^2=1\\) here.', 'Over x²=1 here.'))
        );
    }

    public function testAMathRegionIsHandedOnAsTheSourceSpelledIt(): void
    {
        $this->assertSame(
            'Cuts in $\\widetilde{O}(n^2)$ time.',
            $this->resolve('\\bibitem{k} Cuts in $\\widetilde{O}(n^2)$ time.', 'Cuts in Õ(n²) time.')
        );
    }

    public function testAFormulaIsNotPrintedBesideItsOwnRendering(): void
    {
        $text = $this->resolve('\\bibitem{k} {MIP}$^*$={RE}.', 'MIP∗=RE.');

        $this->assertStringNotContainsString("∗", $text, 'the page rendering survived beside the source');
        $this->assertStringContainsString('$^*$', $text);
    }

    public function testASoftHyphenSurvivesAlthoughThePageCannotShowIt(): void
    {
        $this->assertSame(
            "the 16\u{00AD}th Conference.",
            $this->resolve("\\bibitem{k} the 16\u{00AD}th Conference.", 'the 16th Conference.')
        );
    }

    public function testMathConvertsToWhatTheBblReaderProduces(): void
    {
        $convert = function (string $text): string {
            $meta = new MetadataString($text);
            $meta->expandMacros(true)->expandMacros(true)->normalizeMacro(true);

            return StringHelper::replaceMultipleWhitespacesByOneBlank(trim($meta->getString()));
        };

        foreach ([
            [ '\\bibitem{k} Over $x^2=1$ here.', 'Over x²=1 here.' ],
            [ '\\bibitem{k} Cuts in $\\widetilde{O}(n^2)$ time.', 'Cuts in Õ(n²) time.' ],
            [ '\\bibitem{k} In $O(\\log n \\cdot \\log\\log n)$ time.', 'In O(log n·log log n) time.' ],
            [ '\\bibitem{k} Over \\(x^2=1\\) here.', 'Over x²=1 here.' ],
        ] as [ $entry, $printed ]) {

            $this->assertSame(
                $convert(preg_replace('/^\\\\bibitem\\{[^}]*\\}\\s*/', '', $entry)),
                $convert($this->resolve($entry, $printed)),
                $entry
            );
        }
    }

    public function testMathDelimitersComeInPairs(): void
    {
        foreach ([
            [ '\\bibitem{k} In $O(\\log n \\cdot \\log\\log n)$ time.', 'In O(log n·log log n) time.' ],
            [ '\\bibitem{k} Two bases for $QMA_1$-completeness.', 'Two bases for QMA₁-completeness.' ],
            [ '\\bibitem{k} Cuts in $\\widetilde{O}(n^2)$ time.', 'Cuts in Õ(n²) time.' ],
            [ '\\bibitem{k} Over \\(x^2=1\\) here.', 'Over x²=1 here.' ],
        ] as [ $entry, $printed ]) {

            $text = $this->resolve($entry, $printed);

            $this->assertSame(0, substr_count($text, '$') % 2, "odd number of dollars in: $text");
        }
    }

    /*
     * 25355/6: the page could not confirm the text around them, so the span fell to
     * flush(). A macro that prints nothing must not come back that way -- the bbl
     * reader strips \newblock, so neither route ever produces it.
     */
    public function testAMacroThatPrintsNothingDoesNotSurviveAnUnmatchedSpan(): void
    {
        $this->assertSame(
            'Anshu, A. Limitations on 4-local hamiltonians, 2022. URL: http://example.org/bh.pdf.',
            $this->resolve(
                '\bibitem{k} Anshu, A. \newblock Limitations on 4-local hamiltonians, 2022.'
                    .' \newblock URL: http://example.org/bh.pdf.',
                'Anshu, A.'
            )
        );
    }

    /*
     * 25345/30: braces and a hyphen stand between the anchors and no macro does, so
     * there is nothing for the page to replace. The entry holds U+2010 and the page
     * prints ASCII; the entry is right.
     */
    public function testASpanWithoutAMacroKeepsWhatTheEntryHas(): void
    {
        $this->assertSame(
            "Kamp. Deterministic Extractors for Bit\u{2010}Fixing Sources.",
            $this->converted($this->resolve(
                "\\bibitem{k} Kamp. Deterministic {Extractors} for {Bit}\u{2010}{Fixing} {Sources}.",
                'Kamp. Deterministic Extractors for Bit-Fixing Sources.'
            ))
        );
    }

    /*
     * 25356/11: \pMFCS{1981} sets "(MFCS 1981)". The closing brace stands alone in its
     * span because the macro and the opening brace went to the page, so the macro is
     * still printing here and the entry has no bracket of its own to offer.
     */
    public function testAClosingBraceOnItsOwnStillAsksThePage(): void
    {
        $this->assertSame(
            'Version in the 6th Symposium (MFCS 1981).',
            $this->converted($this->resolve(
                '\bibitem{k} \pMFCS{1981}.',
                'Version in the 6th Symposium (MFCS 1981).'
            ))
        );
    }

}
