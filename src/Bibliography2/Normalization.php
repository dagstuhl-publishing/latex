<?php

namespace Dagstuhl\Latex\Bibliography2;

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
        /* a soft hyphen carries no glyph, so the page never shows one and neither side keeps it */
        return trim(preg_replace('/\s+/u', ' ', str_replace("\u{00AD}", '', $text)));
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
    public function ligatures(string $text): string
    {
        /*
         * Only what the scanner cannot see for itself.
         *
         * A macro is found by its backslash, so \& needs no rule here: it is a macro, and
         * the page says what it produced. ~ and -- have no backslash, so they fall into
         * the text, where a piece carrying one could never match the page.
         */
        $text = strtr($text, [ '---' => '—', '--' => '–', '``' => '“', "''" => '”' ]);

        /* a tilde is a space, unless it is the accent macro, where it is the macro's name */
        return preg_replace('/(?<!\\\\)~/u', ' ', $text);
    }
    public function fold(string $text): string
    {
        return implode('', array_map(fn(string $c): string => self::FOLD[$c] ?? $c, mb_str_split($text)));
    }
    public function comparable(string $text): string
    {
        return $this->fold($this->ligatures($this->collapse($text)));
    }
}
