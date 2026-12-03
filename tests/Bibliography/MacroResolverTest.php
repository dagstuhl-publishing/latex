<?php

namespace Dagstuhl\Latex\Tests\Bibliography;

use Dagstuhl\Latex\Bibliography\BblTokenizer;
use Dagstuhl\Latex\Bibliography\DpCell;
use Dagstuhl\Latex\Bibliography\MacroResolver;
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

    public function testASourceDoubleHyphenMatchesThePagesEnDash(): void
    {
        $this->assertSame(
            'pages 1–10, 2020.',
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

    public function testAReferenceThePageCannotAccountForIsRefused(): void
    {
        $this->assertNull(
            $this->resolve('\bibitem{k} Smith, J. A Title. Journal, 2020.', 'Something else entirely.')
        );
    }
}
