<?php

namespace Dagstuhl\Latex\Bibliography\Pdf;

use Dagstuhl\Latex\Strings\StringHelper;

/*
How the two sides are made comparable before anything is looked for.

The page and the bbl spell the same thing differently -- dashes, quotes, the spaces
TeX sets -- and none of those differences should decide a match. What matters about
the table below is that it maps one character to one character: a position found in
the folded page is a position in the page itself, so nothing has to be mapped back.
*/
class Normalization
{
    /*
     * Which characters stand for the same thing, for everyone in this namespace.
     *
     * The extractor asks the same question when it decides whether two tokens it
     * joined say what the entry says, and it used to keep its own table. The two
     * drifted: this one folded the en and em space and not the narrow no-break
     * space, the other the reverse. The union is what both meant.
     */
    public const EQUIVALENT = [
        '-' => [ '–', '—', '−', '‐', '‑' ],
        "'" => [ '’', '‘', 'ʼ', '`' ],
        '"' => [ '“', '”', '„' ],
        ' ' => [ "\u{00A0}", "\u{2009}", "\u{202F}", "\u{2002}", "\u{2003}", "\n" ],
    ];

    /*
     * The same, where it takes more than one character to write it. These are kept
     * apart because fold() may not use them: it maps one character to one character
     * so that a position in the folded page is a position in the page.
     */
    public const SEQUENCES = [
        '-' => [ '---', '--' ],
        '"' => [ '``', "''" ],
    ];

    /*
     * The characters a page may set where a hyphen was, written as the body of a
     * character class so a pattern can be built from it.
     */
    public static function dashes(): string
    {
        return preg_quote('-'.implode('', self::EQUIVALENT['-']), '/');
    }

    public function collapse(string $text): string
    {
        return trim(StringHelper::replaceMultipleWhitespacesByOneBlank($text));
    }

    /*
     * The same, except that a line break survives as itself.
     *
     * The printed text arrives with a newline wherever the page broke the line, and
     * that is the one thing about the printing the matcher cannot see in the text
     * otherwise. fold() maps it to a space like any other, so nothing that looks for a
     * piece can tell the difference; only a rule that asks about breaks can.
     */
    public function collapseKeepingBreaks(string $text): string
    {
        return trim(preg_replace('/[^\S\n]+/u', ' ', preg_replace('/[^\S\n]*\n[^\S\n]*/u', "\n", $text)));
    }

    public function decomment(string $text): string
    {
        /*
         * An unescaped % comments out the rest of the line, the line break itself, and the
         * indent of the line that follows -- which is why the corpus prints "662it", not
         * "662 it". The tokenizer does this for the resolver; here it has to be done by hand.
         */
        return preg_replace('/(?<!\\\\)%[^\n]*(\n[ \t]*)?/u', '', $text);
    }

    public function tildes(string $text): string
    {
        /*
         * A tilde is a non-breaking space, and the page shows a space. Nothing
         * downstream turns it into one -- unlike the ligatures, which MetadataString
         * respells, and which are therefore left exactly as the bbl wrote them and
         * folded into the needle by searchable() instead.
         *
         * A backslash before it makes it the accent macro's name, so only a bare
         * tilde is a space. Guarding links here would buy nothing: MetadataString
         * turns a tilde into a space downstream regardless, which is why the bbl
         * reader lifts its url out before normalising and splices it back after.
         */
        return StringHelper::replaceTildeByBlank($text, true);
    }

    public function fold(string $text): string
    {
        static $map = NULL;

        if ($map === NULL) {
            $map = [];

            foreach (self::EQUIVALENT as $target => $characters) {
                foreach ($characters as $character) { $map[$character] = $target; }
            }
        }

        return implode('', array_map(fn(string $c): string => $map[$c] ?? $c, mb_str_split($text)));
    }
    /*
     * What a piece is looked for as. fold() alone cannot do this: it maps one
     * character to one character so that a position in the folded page is a position
     * in the page, and a ligature is two or three characters standing for one glyph.
     * Only the needle is folded this way -- the haystack keeps its lengths.
     */
    public function searchable(string $text): string
    {
        static $sequences = NULL;

        if ($sequences === NULL) {
            $sequences = [];

            foreach (self::SEQUENCES as $target => $list) {
                foreach ($list as $sequence) { $sequences[$sequence] = $target; }
            }
        }

        return $this->fold(strtr($text, $sequences + [

            /*
             * A soft hyphen sets no glyph, so the page cannot show one and a piece
             * carrying one would never be found. It still belongs in the output: the
             * bbl reader keeps it, and what the bbl reader keeps, we keep.
             */
            "\u{00AD}" => '',
        ]));
    }

    public function comparable(string $text): string
    {
        return $this->fold($this->tildes($this->collapse($text)));
    }
}
