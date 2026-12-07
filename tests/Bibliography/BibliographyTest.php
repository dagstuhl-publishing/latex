<?php

namespace Dagstuhl\Latex\Tests\Bibliography;

use Dagstuhl\Latex\Bibliography\Bibliography;
use Dagstuhl\Latex\LatexStructures\LatexFile;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class BibliographyTest extends TestCase
{
    private function settled(string $text): bool
    {
        $method = new ReflectionMethod(Bibliography::class, 'settledByTheReader');
        $method->setAccessible(true);

        return $method->invoke(new Bibliography(new LatexFile('/nonexistent/paper.tex')), $text);
    }

    /*
     * 23984/8: the reader sets {\DJ} as Đ and leaves nothing standing, so there is
     * nothing for the page to settle -- and the page reads that glyph back as Ð.
     */
    public function testAnEntryTheReaderFullyConvertedNeedsNoPage(): void
    {
        $this->assertTrue($this->settled('G. Avni, I. Jecker, and Đ. Žikelić.'));
    }

    /*
     * 23998/45: \ss converts on its own, yet the reader still leaves \ssmann standing.
     * The question is what the reader did here, not what it could do elsewhere.
     */
    public function testAnEntryTheReaderLeftAMacroInStillNeedsThePage(): void
    {
        $this->assertFalse($this->settled('Thorsten Wi\ssmann and Stefan Milius.'));
    }
}
