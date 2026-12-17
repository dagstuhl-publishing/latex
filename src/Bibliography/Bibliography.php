<?php

namespace Dagstuhl\Latex\Bibliography;

use Dagstuhl\Latex\Bibliography\Pdf\MacroMatcher;
use Dagstuhl\Latex\Bibliography\Pdf\PdfTextExtractor;
use Dagstuhl\Latex\LatexStructures\LatexFile;
use Dagstuhl\Latex\Strings\MetadataString;
use Dagstuhl\Latex\Strings\StringHelper;
use Dagstuhl\Latex\Utilities\Filesystem;
use Exception;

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

    /** @var BibFile[] */
    private array $bibFiles;
    private ?string $bibContents = NULL;
    private ?string $bblContents = NULL;

    /** @var BibEntry[]|null */
    private ?array $bibEntries = NULL;

    private ?MacroMatcher $matcher = NULL;

    public function __construct(LatexFile $latexFile, ?string $bblPath = null)
    {
        $this->latexFile = $latexFile;
        $this->bblPath = $bblPath ?? $latexFile->getPath('bbl');
        $this->bblFile = new BblFile($this->bblPath, $latexFile);
        $this->bibFiles = [];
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

    /**
     * @return BibFile[]
     */
    public function getBibFiles(): array
    {
        if (count($this->bibFiles) === 0) {
            foreach ($this->getUsedBibFileNames() as $name) {
                $path = $this->latexFile->getDirectory() . $name;

                if (!str_ends_with($path,'.bib')) {
                    $path .= '.bib';
                }

                $this->bibFiles[] = new BibFile($path, $this);
            }
        }

        return $this->bibFiles;
    }

    /**
     * @return string[]
     */
    private function getUsedBibFileNames(): array
    {
        $bibFiles = [];

        if ($this->getType() === self::TYPE_BIBLATEX) {
            $bibResources = $this->latexFile->getMacros('addbibresource');

            foreach ($bibResources as $bib) {
                $bibFiles[] = $bib->getArgument();
            }
        }

        $bibMacros = $this->latexFile->getMacros('bibliography');

        foreach ($bibMacros as $bib) {
            $files = explode(',', $bib->getArgument());
            $bibFiles = array_merge($bibFiles, $files);
        }

        foreach ($bibFiles as $key => $file) {
            $bibFiles[$key] = trim($file);
        }

        return $bibFiles;
    }

    public function getFirstBibFileName(bool $addFileExtension = false): ?string
    {
        $usedBibFiles = $this->getUsedBibFileNames();

        if (count($usedBibFiles) === 0) {
            return NULL;
        }

        $file = trim($usedBibFiles[0]);

        if ($addFileExtension AND !StringHelper::endsWith($file,'.bib')) {
            $file .= '.bib';
        }

        return $file;
    }

    public function getFirstBibFile(): ?BibFile
    {
        $this->getBibFiles();
        return $this->bibFiles[0] ?? NULL;
    }

    /**
     * @return string[]
     *
     * returns paths of all bib-files in the same directory
     */
    public function getPathsToAllBibFiles(): array
    {
        $files = Filesystem::files($this->latexFile->getDirectory());

        $bibFiles = [];

        foreach($files as $file) {
            if (StringHelper::endsWith($file, '.bib')) {
                $bibFiles[] = $file;
            }
        }

        return $bibFiles;
    }

    /**
     * @return string[]
     *
     * returns paths of all bib-files used in \bibliography macros
     */
    public function getPathsToUsedBibFiles(): array
    {
        $paths = [];

        foreach($this->getUsedBibFileNames() as $fileName) {

            if ($fileName === '\jobname') {
                $fileName = $this->latexFile->getFilename();
                $fileName = str_replace(LatexFile::EXTENSION_CONDENSED_FILE, 'bib', $fileName);
            }

            if (!StringHelper::endsWith($fileName, '.bib')) {
                $fileName .= '.bib';
            }

            $paths[] = $this->latexFile->getDirectory().$fileName;
        }

        return $paths;
    }

    public function getBibContents(bool $useCache = true): string
    {
        if ($useCache AND $this->bibContents !== NULL) {
            return $this->bibContents;
        }

        $contents = '';

        foreach ($this->getPathsToUsedBibFiles() as $path) {
            try {
                $contents .= "\n\n" . Filesystem::get($path);
            }
            catch(Exception $ex) { }
        }

        $this->bibContents = $contents;

        return $contents;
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
     * @return string[][]|Reference[]
     */
    public function getReferences(string $referenceSource = self::REFERENCE_SOURCE_BBL, bool $objects = false): array
    {
        $bibStyle = $this->getBibStyle();

        $references = [];

        switch ($bibStyle) {
            case self::BIB_STYLE_PLAIN_URL:
            case self::BIB_STYLE_PLAIN:
            case self::BIB_STYLE_NONE:
            case self::BIB_STYLE_INVALID:

                if ($referenceSource === self::REFERENCE_SOURCE_BBL) {
                    $references = $this->bblFile->getReferences($objects);
                }
                elseif ($referenceSource === self::REFERENCE_SOURCE_PDF) {
                    $resolved = $this->getReferencesFromPage($this->bblFile->getReferences());

                    $references = $objects
                        ? $resolved
                        : array_map(fn(Reference $reference): array => $reference->toArray(true), $resolved);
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
    /*
     * Whether the bbl reader has already said everything there is to say.
     *
     * Its answer is the text it produced for this entry, not whether some macro could
     * be converted on its own: \ss converts by itself and the reader still leaves
     * \ssmann standing, and that entry is one the page has to settle.
     */
    private function settledByTheReader(string $text): bool
    {
        return !str_contains($text, '\\');
    }

    public function getReferencesFromPage(array $references, ?string $pdfPath = NULL): array
    {
        $entries = [];

        foreach ($references as $reference) {
            $entries[$reference->order - 1] = $reference->internalData['originalString'] ?? '';
        }

        ksort($entries);

        /*
         * The page is extracted for every entry, whichever of them end up using it.
         *
         * A check once stood here that asked an entry's own macros whether the page
         * could say anything the bbl does not. It needed a list of which macros set a
         * glyph, it went wrong on \url, \href and \path, and it went altogether when
         * the resolver that could do that analysis did. The check below asks the bbl
         * reader's answer instead, which needs no list and no analysis.
         */
        $lineEnds = [];

        $printed = (new PdfTextExtractor())->getPdfTokens(
            $pdfPath ?? $this->latexFile->getPath('pdf'),
            $entries,
            $lineEnds
        );

        return array_map(function (Reference $reference) use ($printed, $lineEnds): Reference {

            /*
             * The page is read because the bbl reader leaves macros standing that only
             * the typeset page can settle. Where it has left none, there is nothing to
             * settle, and reading the page anyway puts its reading of a glyph in place
             * of a character the reader already had right: it sets {\DJ} as Đ, which
             * comes back off the page as Ð.
             *
             * This asks the reader's own answer for this entry, not whether a macro
             * could be converted somewhere. \ss converts on its own and the reader
             * still leaves \ssmann standing, and that entry is one the page settles.
             */
            if ($this->settledByTheReader($reference->text)) {
                return $reference;
            }

            $resolved = $this->resolve(
                $reference->internalData['originalString'] ?? '',
                $this->printedText($printed[$reference->order] ?? [], $lineEnds[$reference->order] ?? [])
            );

            return $resolved === NULL
                ? $reference
                : new Reference(
                    $reference->order,
                    $this->withLink($resolved, $reference->url),
                    $reference->url,
                    $reference->urlType,
                    $reference->bibKey,
                    $reference->internalData
                );
        }, $references);
    }

    /*
     * The link, written the way it was extracted rather than the way it was printed.
     *
     * The page shows whatever the author wrote -- doi:10.1006/jcss.1997.1472, or
     * arXiv:2504.02695, or the address itself -- and the conversion afterwards turns a
     * tilde inside it into a space, because a tilde is a space everywhere else in a
     * reference. The url taken off the entry has been through none of that, so it is
     * written in place of whatever the page showed. Nothing here knows what a doi or an
     * arXiv address looks like: the url is copied, so a host spelled arxiv.org stays
     * spelled that way.
     *
     * A text that already carries the url is left alone -- it is either there because
     * the page printed it correctly, or sitting mid-sentence where the bbl reader
     * leaves it too.
     */
    private function withLink(string $text, ?string $url): string
    {
        if ($url === NULL) {
            return $text;
        }

        $text = $this->repairedLink($text, $url);

        if (str_contains($text, $url)) {
            return $text;
        }

        /*
         * Only the trailing link is rewritten, and only the link itself. An entry may
         * carry more than one -- one in the sentence and one at the end -- and the
         * others are not ours to drop.
         */
        $withoutLink = preg_replace(
            '/\\s*(?:URL:\\s*)?(?:doi:\\S*|arXiv:\\S*|https?:\\/\\/\\S*)\\s*$/ui',
            '',
            $text
        );

        return rtrim($withoutLink).' URL: '.$url.'.';
    }

    /*
     * The address put back wherever whitespace got into it.
     *
     * A line break in the printed text leaves a space inside the address, and the
     * conversion turns a tilde into one because a tilde is a space everywhere else in
     * a reference. Both end as the same thing -- the address with whitespace through
     * it -- which nothing downstream would recognise, and which sits mid-sentence as
     * readily as at the end, where replacing the trailing link would never reach it.
     */
    private function repairedLink(string $text, string $url): string
    {
        $pattern = '';

        foreach (mb_str_split($url) as $character) {
            $pattern .= ($pattern === '' ? '' : '\\s*')
                .($character === '~' ? '[~\\s]' : preg_quote($character, '/'));
        }

        return preg_replace_callback('/'.$pattern.'/u', fn(): string => $url, $text, 1) ?? $text;
    }

    /*
     * What the page shows for this entry, or nothing.
     *
     * The matcher always answers, so the only reason to keep what the bbl gave us is
     * that there was nothing on either side to work from.
     */
    /*
     * The entry as the page set it, with a newline wherever the page broke the line.
     *
     * The matcher works on the text, not on the boxes, so where a line ended is the
     * one thing about the printing it cannot see otherwise -- and it is what tells a
     * hyphen TeX set from a hyphen the author wrote.
     */
    private function printedText(array $tokens, array $lineEnds): string
    {
        $out = '';

        foreach (array_values($tokens) as $index => $token) {
            $out .= ($index === 0 ? '' : (in_array($index - 1, $lineEnds, true) ? "\n" : ' ')).$token;
        }

        return $out;
    }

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

        $text = BblFile::finishedText(
            StringHelper::replaceMultipleWhitespacesByOneBlank(trim($meta->getString()))
        );

        /*
         * The same guard the bbl reader puts on its own text. A reference read off the
         * page goes through none of that reader, so it would otherwise be the one route
         * by which a broken encoding reaches a caller unannounced.
         */
        return mb_check_encoding($text, 'UTF-8')
            ? $text
            : '\\NON-UTF-8 CHAR CONTAINED! Check!';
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

    public function getBibEntries(bool $useCache = true): array
    {
        if ($useCache AND $this->bibEntries !== NULL) {
            return $this->bibEntries;
        }

        $this->bibEntries = [];

        foreach($this->getBibFiles() as $bibFile) {
            $this->bibEntries = array_merge($this->bibEntries, $bibFile->getAllBibEntries());
        }

        return $this->bibEntries;
    }
}
