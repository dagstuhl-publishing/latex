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

    /*
     * A word a \def macro printed is a word the entry never spelled, so the join
     * cannot be confirmed against it. Inside a span taken from the page the break is
     * read off the printing instead: a lower-case letter after the hyphen continues
     * the word, so both the hyphen and the break go.
     */
    public function testAHyphenBeforeALowerCaseLetterClosesTheWord(): void
    {
        $this->assertSame(
            'In Proceedings of the 57th Annual ACM Symposium on Theory of Computing (STOC), pages 1283-1294, 2025.',
            $this->resolve(
                '\bibitem{k} In {\em \STOC{57th}}, pages 1283-1294, 2025.',
                "In Proceedings of the 57th Annual ACM Sym-\nposium on Theory of Computing (STOC),"
                    ." pages 1283-1294, 2025."
            )
        );
    }

    /* whichever of the dashes the page sets there */
    public function testEveryDashThePageMaySetClosesTheWord(): void
    {
        foreach ([ '-', "\u{2010}", "\u{2011}", "\u{2013}", "\u{2014}", "\u{2212}" ] as $dash) {

            $this->assertSame(
                'In Proceedings of the 30th International Symposium on Computing (DISC), pages 1-2.',
                $this->resolve(
                    '\bibitem{k} In {\em \DISC{30th}}, pages 1-2.',
                    'In Proceedings of the 30th International Sym'.$dash
                        ."\nposium on Computing (DISC), pages 1-2."
                ),
                'dash: '.json_encode($dash)
            );
        }
    }

    /*
     * A capital after the hyphen is a compound the page would have hyphenated wherever
     * it fell, so the hyphen stays and only the break goes.
     */
    public function testAHyphenBeforeACapitalKeepsItsHyphen(): void
    {
        $this->assertSame(
            'At the Max-Planck Institute report 2020, pages 1-2.',
            $this->resolve(
                '\bibitem{k} At {\em \MPI{2020}}, pages 1-2.',
                "At the Max-\nPlanck Institute report 2020, pages 1-2."
            )
        );
    }

    /*
     * Two conditions have to hold before anything is joined: the text must be a span
     * taken from the page because a macro printed it, and the hyphen must be one the
     * page set at the end of a line. Both are required, and the tests below cover the
     * second. The first cannot be shown from out here -- with the break condition in
     * place, taking the scope away changes no output -- so if it ever looks redundant,
     * the comment on mended() is the only thing that will argue for it.
     */

    /*
     * The whole point of reading the break rather than the space: a hyphen the author
     * wrote sits in the middle of a line, and "bi- and multilingual" is two words in
     * the printing as much as in the entry. Only a hyphen the page set at the end of a
     * line was ever TeX's doing.
     */
    public function testAHyphenInTheMiddleOfALineIsLeftAlone(): void
    {
        $this->assertSame(
            'At the 12th Workshop on bi- and multilingual corpora, pages 1-2.',
            $this->resolve(
                '\bibitem{k} At {\em \WS{12th}}, pages 1-2.',
                'At the 12th Workshop on bi- and multilingual corpora, pages 1-2.'
            )
        );
    }

    /*
     * And none of this touches text the entry spelled: there the entry is still asked.
     */
    public function testTextTheEntrySpelledKeepsItsBreak(): void
    {
        $this->assertSame(
            'Both bi- and multilingual corpora.',
            $this->resolve('\bibitem{k} Both bi- and multilingual corpora.', "Both bi-\nand multilingual corpora.")
        );
    }

    /*
     * A hyphen left hanging before a conjunction is the author's own, however the page
     * breaks around it. The word has to match whole: "andes" is not "and".
     */
    public function testAConjunctionAfterTheBreakStopsTheJoin(): void
    {
        foreach ([ 'and', 'or', 'And', 'OR' ] as $conjunction) {

            $this->assertSame(
                'At the 12th Workshop on bi- '.$conjunction.' multilingual corpora, pages 1-2.',
                $this->resolve(
                    '\\bibitem{k} At {\\em \\WS{12th}}, pages 1-2.',
                    "At the 12th Workshop on bi-\n".$conjunction.' multilingual corpora, pages 1-2.'
                ),
                $conjunction
            );
        }

        $this->assertSame(
            'At the 12th Andeanandes report, pages 1-2.',
            $this->resolve(
                '\\bibitem{k} At {\\em \\WS{12th}}, pages 1-2.',
                "At the 12th Andean-\nandes report, pages 1-2."
            )
        );
    }

}
