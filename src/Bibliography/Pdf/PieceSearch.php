<?php

namespace Dagstuhl\Latex\Bibliography\Pdf;

/*
Where each plain piece of the source sits in the printed text.

A piece may be found in more than one place, so the arrangements are enumerated and
scored: first by how many macros are accounted for -- a macro between two placed
pieces is explained by the page text between them -- and then by how far into the
page the arrangement reaches, which is what stops a closing full stop from settling
on the first one it meets inside a URL.
*/

class PieceSearch
{
    /*
     * Enumerating the arrangements is exponential in the pieces that have more than
     * one candidate, so the walk gives up after this many and keeps the best it has
     * seen. That is never nothing: depth-first reaches a complete arrangement before
     * it backtracks, so the first leaf is in hand long before the budget runs out.
     */
    private const BUDGET = 20000;

    private Normalization $text;

    public function __construct(?Normalization $text = NULL)
    {
        $this->text = $text ?? new Normalization();
    }

    private function locate(string $haystack, string $core, int $from, bool $lead, bool $trail): int|false
    {
        $length = mb_strlen($core);
        $end = mb_strlen($haystack);
        $at = $from;

        while (($found = mb_strpos($haystack, $core, $at)) !== false) {

            $before = $found === 0 ? ' ' : mb_substr($haystack, $found - 1, 1);
            $after = $found + $length >= $end ? ' ' : mb_substr($haystack, $found + $length, 1);

            if ((!$lead OR trim($before) === '') AND (!$trail OR trim($after) === '')) {
                return $found;
            }

            $at = $found + 1;
        }

        return false;
    }

    public function candidates(string $haystack, array $list, array &$declined = []): array
    {
        $first = array_key_first($list);
        $last = array_key_last($list);
        $found = [];

        foreach ($list as $index => $piece) {

            if ($piece['kind'] !== 'text') { continue; }

            $needle = trim($this->text->searchable($piece['text']));
            if ($needle === '') { continue; }

            $lead = ($piece['text'] !== ltrim($piece['text']) OR $index === $first);
            $trail = ($piece['text'] !== rtrim($piece['text']) OR $index === $last);

            /*
             * One character with nothing holding it in place is not an anchor. It will be
             * found somewhere, almost certainly inside a word, and everything after it is
             * then forced past that point. A single character pinned by a boundary -- the
             * full stop closing an entry -- is a different matter and still counts.
             */
            if (mb_strlen($needle) === 1 AND !$lead AND !$trail) { $declined[$index] = true; continue; }

            $places = [];
            $at = 0;

            while (($place = $this->locate($haystack, $needle, $at, $lead, $trail)) !== false) {
                $places[] = [ $place, $place + mb_strlen($needle) ];
                $at = $place + 1;
            }

            /*
             * A boundary is preferred, not demanded. \TeX romancers prints as one word,
             * because a control word swallows the space after it, so the source's leading
             * space is a boundary the page simply does not have. Where no bounded place
             * exists, the unbounded ones are better than none.
             */
            if ($places === [] AND ($lead OR $trail)) {
                $at = 0;

                while (($place = $this->locate($haystack, $needle, $at, false, false)) !== false) {
                    $places[] = [ $place, $place + mb_strlen($needle) ];
                    $at = $place + 1;
                }
            }

            if ($places !== []) { $found[$index] = $places; }
        }

        return $found;
    }
    /*
     * Where every piece sits, in the arrangement that accounts for the most macros.
     */
    public function place(string $haystack, array $list, array &$declined = []): array
    {
        $places = $this->candidates($haystack, $list, $declined);

        $best = [];
        $top = [ -1, -1 ];
        $budget = self::BUDGET;

        $this->search($list, $places, array_keys($places), 0, [], 0, $best, $top, $budget);

        return $best;
    }

    private function matchedAway(array $list, array $placed): int
    {
        $score = 0;
        $held = 0;
        $open = false;

        foreach ($list as $index => $piece) {

            if (isset($placed[$index])) { if ($open) { $score += $held; } $held = 0; $open = true; continue; }

            if ($piece['kind'] === 'macro') { $held++; continue; }
            if ($piece['kind'] === 'brace' OR trim($piece['text'] ?? ' ') === '') { continue; }

            $held = 0;
            $open = false;
        }

        return $score;
    }

    private function search(array $list, array $places, array $keys, int $k, array $placed,
                    int $low, array &$best, array &$top, int &$budget): void
    {
        if ($budget-- <= 0) { return; }

        if ($k >= count($keys)) {
            /*
             * Macros accounted for first, and then how far into the page the arrangement
             * reaches. Without that second key every tie goes to the earliest arrangement,
             * and a closing full stop settles on the first one it meets -- the one inside a
             * URL -- leaving the rest of the printed text stranded behind it.
             */
            $score = [
                $this->matchedAway($list, $placed),
                $placed === [] ? 0 : max(array_column($placed, 1)),
            ];

            if ($score > $top) { $top = $score; $best = $placed; }
            return;
        }

        $index = $keys[$k];

        foreach ($places[$index] as [ $from, $to ]) {
            if ($from < $low) { continue; }
            $this->search($list, $places, $keys, $k + 1, $placed + [ $index => [ $from, $to ] ],
                $to, $best, $top, $budget);
        }

        $this->search($list, $places, $keys, $k + 1, $placed, $low, $best, $top, $budget);
    }
}
