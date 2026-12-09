<?php

namespace Dagstuhl\Latex\Bibliography\Pdf;

/*
The source cut into macros, formulas and plain text.

Only the plain pieces are ever looked for on the page; the rest is what the search
reads its answer from. A macro takes its arguments with it, because a macro and its
arguments print as one thing and no part of the page belongs to the name alone.
*/
class EntrySplitter
{
    /*
     * How much of the source a macro takes with it, which is not the same question
     * the parser's own table answers.
     *
     * LatexParser has a MACROS_BY_ARGUMENT_COUNT too, and merging the two would be a
     * mistake: its table says what the parser binds while building a tree, and the
     * two already disagree on purpose -- \dutchPrefix is 2 here and 1 there. The
     * name is different here so that nobody unifies them by eye.
     *
     * (It was once held apart for another reason, that a second implementation had
     * to reach its own answer. That implementation was retired on 2026-12-07 and
     * that reason is gone; this one is not.)
     */
    private const MACRO_ARGUMENTS = [
        [
            '\newblock', '\em', '\rm', '\bf', '\it', '\tt', '\sc', '\sf', '\cal',
            '\ttfamily', '\rmfamily', '\sffamily', '\itshape', '\bfseries', '\scshape',
            '\upshape', '\mdseries', '\normalfont', '\selectfont',
            '\tiny', '\scriptsize', '\footnotesize', '\small', '\normalsize',
            '\large', '\Large', '\LARGE', '\huge', '\Huge',
            '\relax', '\protect', '\noindent', '\par', '\linebreak', '\newline',
            '\ifmmode', '\else', '\fi', '\nobreakdash', '\baselineskip',
            '\i', '\j', '\l', '\L', '\o', '\O', '\aa', '\AA', '\ss',
            '\ae', '\AE', '\oe', '\OE', '\dj', '\DJ', '\cprime', '\S', '\P',
            '\copyright', '\textregistered', '\texttrademark',
            '\textquoteright', '\textquoteleft', '\textless', '\textgreater',
            '\textasciitilde', '\textasciicircum', '\textbackslash', '\textbar',
            '\textendash', '\textemdash', '\textperiodcentered', '\textdollar',
            '\TeX', '\LaTeX', '\ldots', '\dots',
            '\&', '\%', '\_', '\#', '\$', '\{', '\}', '\\\\', '\ ', '\,', '\;',
            '\:', '\!', '\-', '\/',
        ],
        [
            '\bibitem', '\path', '\url', '\noopsort', '\emph', '\cite', '\eprint',
            '\text', '\mbox', '\uppercase', '\underline', '\enlargethispage',
            '\textit', '\texttt', '\textbf', '\textsf', '\textsc', '\textup', '\textrm',
            '\textsuperscript', '\textsubscript',
            '\mathsf', '\mathbb', '\mathbbm', '\mathcal', '\mathrm', '\mathbf',
            '\mathit', '\mathscr', '\mathtt', '\boldsymbol', '\bm', '\sqrt',
            '\sp', '\sb', '\big', '\left', '\right',
            '\arXiv', '\arxiv', '\farXiv', '\noop',
            "\\'", '\`', '\^', '\"', '\~', '\=', '\.', '\u', '\v', '\H',
            '\t', '\c', '\d', '\b', '\k', '\r',
            '\acute', '\grave', '\tilde', '\widetilde', '\bar', '\hat', '\check',
            '\breve', '\dot', '\ddot', '\vec',
        ],
        [ '\href', '\frac', '\prelimVersion', '\dutchPrefix', '\foreignlanguage' ],
        [ '\ECCC' ],
    ];

    private const PAGE_NEUTRAL_MACROS = [
        '\\newblock', '\\bibitem', '\\linebreak', '\\mbox',
        '\\em', '\\emph', '\\underline',
        '\\bf', '\\it', '\\rm', '\\tt', '\\sc', '\\sl', '\\sf',
        '\\textbf', '\\textit', '\\textrm', '\\texttt', '\\textsc', '\\textsl',
        '\\textsf', '\\textmd', '\\textup', '\\textnormal'
    ];

    public function arity(string $macro): int
    {
        foreach (self::MACRO_ARGUMENTS as $count => $macros) {
            if (in_array($macro, $macros, true)) { return $count; }
        }

        return 0;
    }

    public function droppable(string $piece): bool
    {
        preg_match('/^\\\\([a-zA-Z]+|.)/u', $piece, $found);
        $name = $found[0] ?? '';

        return $name !== ''
            AND $this->arity($name) === 0
            AND in_array($name, self::PAGE_NEUTRAL_MACROS, true);
    }

    public function pieces(string $src): array
    {
        $chars = mb_str_split($src);
        $n = count($chars);
        $out = [];
        $text = '';
        $i = 0;

        $flush = function () use (&$out, &$text): void {
            if ($text !== '') { $out[] = [ 'kind' => 'text', 'text' => $text ]; $text = ''; }
        };

        $closer = function (int $from, string $open, string $close) use ($chars, $n): int {
            $depth = 0;
            for ($j = $from; $j < $n; $j++) {
                if ($chars[$j] === $open) { $depth++; }
                elseif ($chars[$j] === $close) { $depth--; if ($depth === 0) { return $j; } }
            }
            return $n - 1;
        };

        while ($i < $n) {

            $c = $chars[$i];

            if ($c === '$') {
                $flush();
                $j = $i + 1;
                while ($j < $n && $chars[$j] !== '$') { $j++; }
                $out[] = [ 'kind' => 'math', 'text' => implode('', array_slice($chars, $i, $j - $i + 1)) ];
                $i = $j + 1;
                continue;
            }

            if ($c === '\\' && $i + 1 < $n && ($chars[$i + 1] === '(' || $chars[$i + 1] === '[')) {
                $flush();
                $shut = $chars[$i + 1] === '(' ? ')' : ']';
                $j = $i + 2;
                while ($j + 1 < $n && !($chars[$j] === '\\' && $chars[$j + 1] === $shut)) { $j++; }
                $out[] = [ 'kind' => 'math', 'text' => implode('', array_slice($chars, $i, $j + 2 - $i)) ];
                $i = $j + 2;
                continue;
            }

            if ($c === '\\' && $i + 1 < $n) {
                $flush();
                $j = $i + 1;
                if (ctype_alpha($chars[$j])) { while ($j < $n && ctype_alpha($chars[$j])) { $j++; } }
                else { $j++; }
                $name = implode('', array_slice($chars, $i, $j - $i));

                /*
                 * A control word swallows the space after its name -- \TeX romancers is
                 * one word on the page. After an argument the space is ordinary: the one
                 * in \bibitem{key} Name follows a brace, not the name, and is printed.
                 */
                if (ctype_alpha($chars[$i + 1])) {
                    while ($j < $n && $chars[$j] === ' ') { $j++; }
                }

                $wanted = $this->arity($name);

                while ($wanted > 0 && $j < $n) {
                    $k = $j;
                    while ($k < $n && $chars[$k] === ' ') { $k++; }
                    if ($k < $n && ($chars[$k] === '{' || $chars[$k] === '[')) {
                        $j = $closer($k, $chars[$k], $chars[$k] === '{' ? '}' : ']') + 1;
                        $wanted--;
                        continue;
                    }

                    /*
                     * An argument need not be braced. TeX hands an accent the single
                     * character that follows it, so R\"odl is R, the accent, and o --
                     * not R and the word "odl", which the page spells with an umlaut and
                     * never confirms.
                     */
                    if ($k < $n && $chars[$k] !== '\\') {
                        $j = $k + 1;
                        $wanted--;
                        continue;
                    }

                    if ($k + 1 < $n && $chars[$k] === '\\') {
                        $j = $k + 1;
                        if (ctype_alpha($chars[$j])) { while ($j < $n && ctype_alpha($chars[$j])) { $j++; } }
                        else { $j++; }
                        $wanted--;
                        continue;
                    }

                    break;
                }
                $out[] = [ 'kind' => 'macro', 'text' => implode('', array_slice($chars, $i, $j - $i)) ];
                $i = $j;
                continue;
            }

            if ($c === '{' || $c === '}') {
                $flush();
                $out[] = [ 'kind' => 'brace', 'text' => $c ];
                $i++;
                continue;
            }

            $text .= $c;
            $i++;
        }

        $flush();

        return $out;
    }
}
