<?php

namespace Dagstuhl\Latex\Bibliography\Pdf;

/*
What the macros of a bbl entry printed, read off the page by string matching.

The source is cut into macros, formulas and plain text; the plain pieces are looked
for in the printed text; and wherever two of them are found with nothing but macros
between, the printed text between the two is taken as what those macros produced.
Everything else is left as the source wrote it.

A formula is the exception. The span it sits in is not split between its own
rendering and whatever the macros beside it produced, so none of that span is taken
from the page: the source stands for all of it and the conversion downstream makes
of it what it makes of the bbl.

An edit-distance resolver answered the same question before this one did, aligning
every reading of the entry against the page on a grid. It is gone from the branch and
lives only in its history, which is worth knowing: nothing here is checked against a
second implementation any more, and that comparison is what found most of the defects
this code has had.
*/

class MacroMatcher
{
    private Normalization $text;
    private EntrySplitter $splitter;
    private PieceSearch $placement;

    public function __construct()
    {
        $this->text = new Normalization();
        $this->splitter = new EntrySplitter();
        $this->placement = new PieceSearch($this->text);
    }

    /*
     * Pieces held back, written as the source wrote them, because nothing anchored
     * them to the page.
     *
     * A macro that prints nothing is left out. The page can never account for it, and
     * the bbl reader does not keep it either -- it strips \newblock outright -- so
     * writing it here would put back something neither route produces. This is the
     * opposite of an invisible character, which the bbl reader does keep.
     */
    private function flush(array $pending): string
    {
        $out = '';

        foreach ($pending as $held) {
            if ($held['kind'] === 'macro' AND $this->splitter->droppable($held['text'])) { continue; }
            $out .= $held['text'];
        }

        return $out;
    }

    /*
     * A word the page broke across two lines, put back together.
     *
     * This runs only on a span taken from the page, where the text is what a macro
     * printed and the entry never spelled the word at all: the rule that asks the
     * entry for permission to join has nothing to ask, so the break has to be read off
     * the printing itself. Everywhere else the entry is still the authority and that
     * rule is untouched.
     *
     * A hyphen set after a letter and before a break is where TeX split something.
     * What follows says what kind: a lower-case letter continues the word the hyphen
     * split, so the hyphen goes with the break. Anything else -- a capital, a digit --
     * belongs to a compound the page would have hyphenated wherever it fell, so the
     * hyphen stays and only the break goes.
     */
    private function mended(string $span): string
    {
        return preg_replace_callback(
            '/(\p{L})(['.Normalization::dashes().'])\s+(\S)/u',
            fn(array $match): string => preg_match('/\p{Ll}/u', $match[3]) === 1
                ? $match[1].$match[3]
                : $match[1].$match[2].$match[3],
            $span
        );
    }

    public function resolve(string $src, string $pdf): string
    {
        $src = $this->text->tildes($this->text->collapse($this->text->decomment($src)));
        $pdf = $this->text->collapse($pdf);
        $haystack = $this->text->fold($pdf);

        $list = $this->splitter->pieces($src);
        $declined = [];
        $placed = $this->placement->place($haystack, $list, $declined);

        ksort($placed);

        foreach ($placed as $index => [ $from, $to ]) {
            $list[$index]['from'] = $from;
            $list[$index]['to'] = $to;
        }

        $out = '';
        $pending = [];

        /* the start of the printed text anchors a run of macros that opens the entry */
        $last = 0;

        foreach ($list as $index => $piece) {

            if ($piece['kind'] === 'text' && isset($piece['from'])) {
                if ($last !== NULL && $pending !== [] && $piece['from'] >= $last) {

                    $formulas = array_filter($pending, fn(array $held): bool => $held['kind'] === 'math');
                    $macros = array_filter($pending, fn(array $held): bool => $held['kind'] === 'macro');

                    $braces = 0;

                    foreach ($pending as $held) {
                        if ($held['kind'] === 'brace') { $braces += $held['text'] === '{' ? 1 : -1; }
                    }

                    /*
                     * A formula between the anchors means the page text there is its own
                     * rendering, not something a macro produced. The source formula is
                     * written instead and that span of the page is let go.
                     */
                    /*
                     * Nothing but braces, spacing and pieces the page declined stands
                     * between the anchors. No macro means nothing to replace, so the
                     * page is not asked: it would only hand back its own spelling of
                     * characters the entry already has right, a hyphen it prints as
                     * ASCII where the entry holds U+2010.
                     *
                     * The braces have to balance for that to hold. A closing brace on
                     * its own belongs to a group that opened inside a span already
                     * taken from the page, so the macro that opened it is still being
                     * printed here -- \pMFCS{1981} sets "(MFCS 1981)", and the entry
                     * has nothing to put in place of that bracket.
                     */
                    if ($formulas !== [] OR ($macros === [] AND $braces === 0)) {
                        /*
                         * The span cannot be split between the formula's own rendering and
                         * whatever the macros beside it produced, so none of it is taken
                         * from the page: the source stands for all of it, and the
                         * conversion downstream makes of it what it makes of the bbl.
                         */
                        $out .= $this->flush($pending);
                    } else {
                        $out .= $this->mended(mb_substr($pdf, $last, $piece['from'] - $last));
                    }
                } else {
                    $out .= $this->flush($pending);
                }
                $out .= $piece['text'];
                $pending = [];
                $last = $piece['to'];
                continue;
            }

            /*
             * What may stand between two matched pieces without breaking the pair.
             *
             * Macros and braces, plainly. Spacing too: a single space between two macros
             * carries nothing, and treating it as text the page failed to confirm would
             * throw away the anchor and leave both macros standing. And a piece refused
             * as an anchor, which is not a piece the page contradicts -- a lone capital
             * held upright by braces, {D}escription, could be found anywhere, so it may
             * not hold a span open, but it contradicts nothing either.
             */
            if ($piece['kind'] === 'macro' || $piece['kind'] === 'brace' || $piece['kind'] === 'math'
                || ($piece['kind'] === 'text' && trim($piece['text']) === '')
                || ($piece['kind'] === 'text' && isset($declined[$index]))) {
                $pending[] = $piece;
                continue;
            }

            /* text that was not found, or a formula: nothing may be replaced across it */
            $out .= $this->flush($pending);
            $pending = [];
            $out .= $piece['text'];
            $last = NULL;
        }

        /* and its end anchors one that closes the entry */
        if ($pending !== [] && $last !== NULL) {
            $out .= $this->mended(mb_substr($pdf, $last));
        } else {
            $out .= $this->flush($pending);
        }

        return $this->text->collapse($out);
    }
}
