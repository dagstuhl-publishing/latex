<?php

namespace Dagstuhl\Latex\Bibliography2;

use Exception;
use Dagstuhl\Latex\LatexStructures\LatexFile;
use Dagstuhl\Latex\LatexStructures\LatexString;
use Dagstuhl\Latex\Strings\MetadataString;
use Dagstuhl\Latex\Strings\StringHelper;
use Dagstuhl\Latex\Utilities\Filesystem;

class Bibliography
{
    const TYPE_MIXED = 'mixed-bib';
    const TYPE_BIBTEX = 'bibtex-bib';
    const TYPE_BIBLATEX = 'biblatex-bib';
    const TYPE_INLINE = 'inline-bib';
    const TYPE_NONE = 'no-bib';
    const BIB_STYLE_NONE = 'no-bib-style';
    const BIB_STYLE_INVALID = 'invalid-bib-style';
    const BIB_STYLE_PLAIN_URL = 'plainurl';
    const BIB_STYLE_PLAIN = 'plain';

    const REFERENCE_SOURCE_BBL = 'bbl';
    const REFERENCE_SOURCE_PDF = 'pdf';

    private LatexFile $latexFile;
    private string $bblPath;
    private BBlFile $bblFile;

    private ?string $bblContents = NULL;

    private ?MacroMatcher $matcher = NULL;

    public function __construct(LatexFile $latexFile, ?string $bblPath = null)
    {
        $this->latexFile = $latexFile;
        $this->bblPath = $bblPath ?? $latexFile->getPath('bbl');
        $this->bblFile = new BblFile($this->bblPath, $latexFile);
    }

    public function getType(): string
    {
        $contents = $this->latexFile->getContents(true);

        $inlineBib = str_contains($contents, '\begin{thebibliography}');
        $hasBibMacros = count($this->latexFile->getMacros('bibliography')) > 0;
        $hasBiblatexBib = str_contains($contents, '\printbibliography');

        if (
            ($inlineBib AND $hasBibMacros)
            OR ($inlineBib AND $hasBiblatexBib)
            OR ($hasBibMacros AND $hasBiblatexBib)
        ) {
            return self::TYPE_MIXED;
        }
        elseif ($hasBiblatexBib) {
            return self::TYPE_BIBLATEX;
        }
        elseif ($inlineBib) {
            return self::TYPE_INLINE;
        }
        elseif ($hasBibMacros) {
            return self::TYPE_BIBTEX;
        }

        return self::TYPE_NONE;
    }

    public function getBblFile(): BblFile
    {
        return $this->bblFile;
    }

    public function getBblContents(bool $useCache = true): string
    {
        if ($useCache AND $this->bblContents !== NULL) {
            return $this->bblContents;
        }

        $contents = '';

        $path = $this->bblPath;

        try {
            $contents = Filesystem::get($path) ?? '';
        }
        catch(Exception $ex) { }

        $this->bblContents = $contents;

        return $contents;
    }

    /**
     * @return string[][]
     */
    public function getReferences(string $referenceSource = self::REFERENCE_SOURCE_BBL): array
    {
        $bibStyle = $this->getBibStyle();

        $references = [];

        switch ($bibStyle) {
            case self::BIB_STYLE_PLAIN_URL:
            case self::BIB_STYLE_PLAIN:
            case self::BIB_STYLE_NONE:
            case self::BIB_STYLE_INVALID:

                if ($referenceSource === self::REFERENCE_SOURCE_BBL) {
                    $references = $this->bblFile->getReferences(false);
                }
                elseif ($referenceSource === self::REFERENCE_SOURCE_PDF) {
                    $references = array_map(
                        fn(Reference $reference): array => $reference->toArray(true),
                        $this->getReferencesFromPage($this->bblFile->getReferences())
                    );
                }
                break;
        }

        return $references;
    }

    /*
     * The same references, with every text the page can account for read off the page.
     *
     * What the bbl already settled is kept: the order, the key, the url and its type
     * are read from the source and owe nothing to the typesetter, and a reference the
     * page cannot account for keeps the text it came in with. So this never returns
     * less than it was given, and with no compiled pdf it returns exactly that.
     *
     * @param Reference[] $references
     * @return Reference[]
     */
    public function getReferencesFromPage(array $references, ?string $pdfPath = NULL): array
    {
        $entries = [];

        foreach ($references as $reference) {
            $entries[$reference->order - 1] = $reference->internalData['originalString'] ?? '';
        }

        ksort($entries);

        /*
         * There is no counterpart here to the resolver's page-neutral check. That
         * test reads an entry's macros to decide whether the page can say anything
         * the bbl does not; this one has no macro analysis to ask, so it reads the
         * page for every entry.
         */
        $printed = (new PdfTextExtractor())->getPdfTokens(
            $pdfPath ?? $this->latexFile->getPath('pdf'),
            $entries
        );

        return array_map(function (Reference $reference) use ($printed): Reference {

            $resolved = $this->resolve(
                $reference->internalData['originalString'] ?? '',
                implode(' ', $printed[$reference->order] ?? [])
            );

            return $resolved === NULL
                ? $reference
                : new Reference(
                    $reference->order,
                    $resolved,
                    $reference->url,
                    $reference->urlType,
                    $reference->bibKey,
                    $reference->internalData
                );
        }, $references);
    }

    /*
     * What the page shows for this entry, or nothing.
     *
     * The matcher always answers, so the only reason to keep what the bbl gave us is
     * that there was nothing on either side to work from.
     */
    private function resolve(string $entry, string $printed): ?string
    {
        if ($entry === '' OR $printed === '') {
            return NULL;
        }

        $this->matcher ??= new MacroMatcher();

        return $this->converted($this->matcher->resolve($entry, $printed));
    }

    /*
     * The tail of the bbl reader, which a resolved reference has not been through.
     *
     * It is the printed text with the source's math put back, so it still needs the
     * math conversion and the macro normalization that gave every other reference
     * its shape.
     */
    private function converted(string $text): string
    {
        $meta = new MetadataString($text, $this->latexFile);

        $meta->expandMacros(true)->expandMacros(true)->normalizeMacro(true);

        return BblFile::finishedText(
            StringHelper::replaceMultipleWhitespacesByOneBlank(trim($meta->getString()))
        );
    }

    public function getBibStyle(): string
    {
        $macros = $this->latexFile->getMacros('bibliographystyle');

        return match(count($macros)) {
            1 => $macros[0]->getArgument(),
            0 => self::BIB_STYLE_NONE,
            default => self::BIB_STYLE_INVALID
        };
    }
}
