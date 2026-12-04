<?php

namespace Dagstuhl\Latex\Bibliography2;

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

This answers the same question as Bibliography\MacroResolver and shares none of its
machinery -- no tokenizer, no grid -- which is what makes the two worth comparing.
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

    public function resolve(string $src, string $pdf): string
    {
        $src = $this->text->ligatures($this->text->collapse($this->text->decomment($src)));
        $pdf = $this->text->collapse($pdf);
        $haystack = $this->text->fold($pdf);

        $list = $this->splitter->pieces($src);
        $declined = [];
        $places = $this->placement->candidates($haystack, $list, $declined);

        /* the arrangement that accounts for the most macros wins */
        $keys = array_keys($places);

        $best = [];
        $top = [ -1, -1 ];
        $budget = 20000;

        $this->placement->search($list, $places, $keys, 0, [], 0, $best, $top, $budget);

        $placed = $best;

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
                $formulas = array_filter($pending, fn(array $held): bool => $held['kind'] === 'math');

                if ($last !== NULL && $pending !== [] && $piece['from'] >= $last) {
                    /*
                     * A formula between the anchors means the page text there is its own
                     * rendering, not something a macro produced. The source formula is
                     * written instead and that span of the page is let go.
                     */
                    if ($formulas !== []) {
                        /*
                         * The span cannot be split between the formula's own rendering and
                         * whatever the macros beside it produced, so none of it is taken
                         * from the page: the source stands for all of it, and the
                         * conversion downstream makes of it what it makes of the bbl.
                         */
                        foreach ($pending as $held) {
                            if ($held['kind'] === 'macro' AND $this->splitter->droppable($held['text'])) { continue; }
                            $out .= $held['text'];
                        }
                    } else {
                        $out .= mb_substr($pdf, $last, $piece['from'] - $last);
                    }
                } else {
                    foreach ($pending as $held) { $out .= $held['text']; }
                }
                $out .= $piece['text'];
                $pending = [];
                $last = $piece['to'];
                continue;
            }

            /*
             * Macros, braces and spacing may stand between two matched pieces without
             * breaking the pair. Spacing especially: a single space between two macros
             * carries nothing, and treating it as text the page failed to confirm would
             * throw away the anchor and leave both macros standing.
             */
            /*
             * A piece refused as an anchor is not a piece the page contradicts. A lone
             * capital kept upright by braces -- {D}escription -- could be found anywhere,
             * so it may not hold a span open; but treating it as text the page failed to
             * confirm breaks the run and leaves the \newblock beside it standing.
             */
            if ($piece['kind'] === 'macro' || $piece['kind'] === 'brace' || $piece['kind'] === 'math'
                || ($piece['kind'] === 'text' && trim($piece['text']) === '')
                || ($piece['kind'] === 'text' && isset($declined[$index]))) {
                $pending[] = $piece;
                continue;
            }

            /* text that was not found, or a formula: nothing may be replaced across it */
            foreach ($pending as $held) { $out .= $held['text']; }
            $pending = [];
            $out .= $piece['text'];
            $last = NULL;
        }

        /* and its end anchors one that closes the entry */
        if ($pending !== [] && $last !== NULL) {
            $out .= mb_substr($pdf, $last);
        } else {
            foreach ($pending as $held) { $out .= $held['text']; }
        }

        return $this->text->collapse($out);
    }
}
