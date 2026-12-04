<?php

namespace Dagstuhl\Latex\Tests\Bibliography;

use Dagstuhl\Latex\Bibliography2\BblTokenizer;
use Dagstuhl\Latex\Bibliography2\DpCell;
use Dagstuhl\Latex\Bibliography2\MacroResolver;
use Dagstuhl\Latex\Strings\MetadataString;
use Dagstuhl\Latex\Strings\StringHelper;
use PHPUnit\Framework\TestCase;

class MacroResolverTest extends TestCase
{
    private function mapping(string $entry, string $printed): ?array
    {
        $resolver = new MacroResolver();
        $mappings = [];

        foreach (BblTokenizer::tokenize($entry) as $tokens) {
            $mappings[] = $resolver->resolveMacros($tokens, $printed);
        }

        usort($mappings, fn(array $a, array $b): int => $a[0]->cost <=> $b[0]->cost);

        foreach ($mappings as [ $cell, $mapping ]) {
            if ($resolver->isValidMapping($mapping)) {
                return $mapping;
            }
        }

        return NULL;
    }

    private function resolve(string $entry, string $printed): ?string
    {
        $mapping = $this->mapping($entry, $printed);

        return $mapping === NULL ? NULL : (new MacroResolver())->toString($mapping);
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

    /*
     * The en dash is what the page prints and what the match is made against, but it
     * is not what comes back: MetadataString spells -- as "-", and a reference must
     * not depend on whether a page happened to be available to read.
     */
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

    /*
     * The page hands back more than the reference: a running header, or body text
     * that followed the bibliography. Absorbing it into a macro is free and
     * inserting it is not, so the cheapest reading of a polluted page is the one
     * where a macro stands in for text it never set. That is what the deny-list
     * is for, and this is the shape that exposes it.
     */
    public function testAMacroThatSetsNoGlyphCannotAbsorbTextThePageAdded(): void
    {
        $mapping = $this->mapping(
            '\bibitem{k} Smith, J. A Title.',
            'RUNNING HEADER Smith, J. A Title.'
        );

        $this->assertNotNull($mapping);

        $operation = NULL;

        foreach ($mapping as [ $srcToken, $pdfToken, $op ]) {
            if ($srcToken === '\bibitem') {
                $operation = $op;
            }
        }

        $this->assertSame(DpCell::OP_DELETE, $operation, 'a glyphless macro stood in for printed text');
    }

    public function testAnEntryOfStructuralMacrosDoesNotNeedThePage(): void
    {
        $this->assertFalse(
            (new MacroResolver())->needsThePage('\\bibitem{k} Smith, J. \\newblock A Title. 2020.')
        );
    }

    /*
     * The trap: a check for control words alone walks past \" and \', which are
     * exactly where the page and the source spell a letter differently.
     */
    public function testAnAccentMakesAnEntryNeedThePage(): void
    {
        $this->assertTrue(
            (new MacroResolver())->needsThePage('\\bibitem{k} L\\"owe, M. A Title.')
        );
    }

    public function testAnUnknownMacroMakesAnEntryNeedThePage(): void
    {
        $this->assertTrue(
            (new MacroResolver())->needsThePage('\\bibitem{k} In \\LNCS{}, 2020.')
        );
    }

    /*
     * \mathbb sets no glyph of its own, so it is in GLYPHLESS_MACROS -- but it
     * decides which glyph appears, so it is not page-neutral.
     */
    public function testAMathFontMakesAnEntryNeedThePage(): void
    {
        $this->assertTrue(
            (new MacroResolver())->needsThePage('\\bibitem{k} Over $\\mathbb{F}$, 2020.')
        );
    }

    private function operationOn(array $mapping, string $srcToken): ?string
    {
        foreach ($mapping as [ $source, $printed, $operation ]) {
            if ($source === $srcToken) {
                return $operation;
            }
        }

        return NULL;
    }

    public function testASupercriptDigitMatchesTheRaisedCharacterOnThePage(): void
    {
        $mapping = $this->mapping('\\bibitem{k} Over $x^2=1$ here.', 'Over x²=1 here.');

        $this->assertNotNull($mapping);
        $this->assertSame(DpCell::OP_MATCH, $this->operationOn($mapping, '2'));
    }

    public function testASubscriptDigitMatchesTheLoweredCharacterOnThePage(): void
    {
        $mapping = $this->mapping('\\bibitem{k} Over $a_1+a_2$ ok.', 'Over a₁+a₂ ok.');

        $this->assertNotNull($mapping);
        $this->assertSame(DpCell::OP_MATCH, $this->operationOn($mapping, '1'));
    }

    /*
     * The tokenizer reads a run of digits as one token, so ^{500} has to match three
     * raised characters at once or not at all.
     */
    public function testARunOfDigitsMatchesTheRaisedRunOnThePage(): void
    {
        $mapping = $this->mapping('\\bibitem{k} Over $m^{500}$ ok.', 'Over m⁵⁰⁰ ok.');

        $this->assertNotNull($mapping);
        $this->assertSame(DpCell::OP_MATCH, $this->operationOn($mapping, '500'));
    }

    /*
     * The underscore is invisible so that a_1 can reach the lowered character, which
     * must not stop a literal underscore in a doi from matching the one on the page.
     */
    /*
     * \( and \) delimit math, so what they enclose is not owed by the page and what
     * follows them is. Read as ordinary macros instead, they take the most arguments
     * they might, and the words after a formula stop being owed by anyone.
     */
    public function testWordsAfterBracketMathAreStillOwedByThePage(): void
    {
        $this->assertNull(
            $this->resolve('\\bibitem{k} Over \\(x\\) here.', 'Over x.')
        );
    }

    public function testBothSpellingsOfMathAccountTheSame(): void
    {
        $this->assertSame(
            $this->resolve('\\bibitem{k} Over $x^2=1$ here.', 'Over x²=1 here.'),
            $this->resolve('\\bibitem{k} Over \\(x^2=1\\) here.', 'Over x²=1 here.')
        );
    }

    public function testALiteralUnderscoreStillMatches(): void
    {
        $mapping = $this->mapping('\\bibitem{k} doi 10.1007/x_23.', 'doi 10.1007/x_23.');

        $this->assertNotNull($mapping);
        $this->assertSame(DpCell::OP_MATCH, $this->operationOn($mapping, '_'));
    }

    /*
     * The bbl reader rewrites a link rather than printing it as the page does, so a
     * reference carrying one is not something the source settles on its own.
     */
    public function testALinkMacroMakesAnEntryNeedThePage(): void
    {
        foreach ([ '\\url', '\\href', '\\path' ] as $macro) {
            $this->assertTrue(
                (new MacroResolver())->needsThePage('\\bibitem{k} See '.$macro.'{https://doi.org/10.1/2}.'),
                $macro
            );
        }
    }

    public function testEveryPageNeutralMacroIsAlsoGlyphless(): void
    {
        $glyphless = (new \ReflectionClass(MacroResolver::class))->getConstant('GLYPHLESS_MACROS');

        $this->assertSame(
            [],
            array_values(array_diff(MacroResolver::PAGE_NEUTRAL_MACROS, $glyphless)),
            'a page-neutral macro is not in the deny-list'
        );
    }

    /*
     * Outside math the page has the last word, inside it the source does: a formula
     * is handed on exactly as the bbl spelled it, so the conversion downstream makes
     * of it precisely what it makes of the bbl reader's own text.
     */
    public function testAMathRegionIsHandedOnAsTheSourceSpelledIt(): void
    {
        $this->assertSame(
            'Cuts in $\\widetilde{O}(n^2)$ time.',
            $this->resolve('\\bibitem{k} Cuts in $\\widetilde{O}(n^2)$ time.', 'Cuts in Õ(n²) time.')
        );
    }

    /*
     * The page prints no delimiters, so they are deletions, and the alignment may
     * leave what the formula printed on either side of them at the same cost. Outside
     * math it would then be written once from the page and once from the source.
     */
    public function testAFormulaIsNotPrintedBesideItsOwnRendering(): void
    {
        $text = $this->resolve('\\bibitem{k} {MIP}$^*$={RE}.', 'MIP∗=RE.');

        $this->assertStringNotContainsString("∗", $text, 'the page rendering survived beside the source');
        $this->assertSame('MIP$^*$=RE.', $text);
    }

    /*
     * The page shows "16th" because a soft hyphen prints nothing, but the bbl reader
     * keeps the character and so must we: the vendor's text is the one to match.
     */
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

            $ours = $this->resolve($entry, $printed);
            $this->assertNotNull($ours, $entry);

            $this->assertSame(
                $convert(preg_replace('/^\\\\bibitem\\{[^}]*\\}\\s*/', '', $entry)),
                $convert($ours),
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

            $this->assertNotNull($text, $entry);
            $this->assertSame(0, substr_count($text, '$') % 2, "odd number of dollars in: $text");
        }
    }

    public function testAReferenceThePageCannotAccountForIsRefused(): void
    {
        $this->assertNull(
            $this->resolve('\bibitem{k} Smith, J. A Title. Journal, 2020.', 'Something else entirely.')
        );
    }
}
