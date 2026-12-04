<?php

namespace Dagstuhl\Latex\Bibliography;

/*
How the two sides are made comparable before anything is looked for.

The page and the bbl spell the same thing differently -- dashes, quotes, the spaces
TeX sets -- and none of those differences should decide a match. What matters about
the table below is that it maps one character to one character: a position found in
the folded page is a position in the page itself, so nothing has to be mapped back.
*/
class Normalization
{
    private const FOLD = [
        '–' => '-', '—' => '-', '−' => '-', '‐' => '-', '‑' => '-',
        '’' => "'", '‘' => "'", 'ʼ' => "'", '`' => "'",
        '“' => '"', '”' => '"', '„' => '"',
        "\u{00A0}" => ' ', "\u{2009}" => ' ', "\u{2002}" => ' ', "\u{2003}" => ' ',
    ];

    public function collapse(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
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
        return preg_replace('/(?<!\\\\)~/u', ' ', $text);
    }

    public function fold(string $text): string
    {
        return implode('', array_map(fn(string $c): string => self::FOLD[$c] ?? $c, mb_str_split($text)));
    }
    /*
     * What a piece is looked for as. fold() alone cannot do this: it maps one
     * character to one character so that a position in the folded page is a position
     * in the page, and a ligature is two or three characters standing for one glyph.
     * Only the needle is folded this way -- the haystack keeps its lengths.
     */
    public function searchable(string $text): string
    {
        return $this->fold(strtr($text, [
            '---' => '-', '--' => '-', '``' => '"', "''" => '"',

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
