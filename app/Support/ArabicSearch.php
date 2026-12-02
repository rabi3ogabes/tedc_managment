<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * Finding a person by their name the way people type it. A name is stored as it was written — «المتدرّب التجريبي الأول»,
 * with its shadda and its hamza — and searched for as it is typed on a keyboard: «المتدرب التجريبي الاول». Both sides are
 * read the same way here: the marks above and below the letters are dropped, the forms of the alef, the yaa, the taa
 * marbuta and the hamza seats are read as one letter, and Latin letters lose their case. The words of the search may
 * come in any order and need not be next to each other: «التجريبي المتدرب» finds the same person.
 *
 * The stored value is folded by the database inside the query, so nothing is kept beside the name that could fall out
 * of step with it.
 */
final class ArabicSearch
{
    /** Tashkeel (fathatan … sukun), the maddah and hamza marks, the dagger alef and the tatweel: written, never typed in a search. */
    private const MARKS = [
        "\u{064B}", "\u{064C}", "\u{064D}", "\u{064E}", "\u{064F}", "\u{0650}", "\u{0651}", "\u{0652}", "\u{0653}", "\u{0654}", "\u{0655}", "\u{0670}", "\u{0640}",
    ];

    /** Letters written in more than one way, and the one they are read as. */
    private const LETTERS = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ی' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه', 'ک' => 'ك'];

    private const DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

    /** The text as it is compared: no marks, one form per letter, lower case, Latin digits, single spaces. */
    public static function fold(string $text): string
    {
        $t = str_replace(self::MARKS, '', $text);
        $t = strtr($t, self::LETTERS + self::DIGITS);
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;

        return mb_strtolower(trim($t));
    }

    /** The words of a search, folded. The two wildcards of LIKE are not letters of a name and are dropped. @return list<string> */
    public static function words(string $term): array
    {
        $folded = self::fold(str_replace(['%', '_'], ' ', $term));

        return $folded === '' ? [] : array_values(array_unique(explode(' ', $folded)));
    }

    /** The SQL that reads a column the way `fold` reads the search (the column name comes from the code, never from a request). */
    public static function column(Builder $query, string $column): string
    {
        $col = 'lower(coalesce('.$query->getGrammar()->wrap($column).", ''))";
        if ($query->getConnection()->getDriverName() === 'pgsql') {
            // One pass: each letter of the first list becomes the letter at the same place in the second; the marks, having none, are removed.
            return "translate({$col}, '".implode('', array_keys(self::LETTERS)).implode('', self::MARKS)."', '".implode('', self::LETTERS)."')";
        }
        foreach (self::MARKS as $mark) {
            $col = "replace({$col}, '{$mark}', '')";
        }
        foreach (self::LETTERS as $from => $to) {
            $col = "replace({$col}, '{$from}', '{$to}')";
        }

        return $col;
    }

    /**
     * Narrows the query to the rows where every word of the search is found in one of the columns.
     * A search with no letters in it finds nobody.
     *
     * @param  list<string>  $columns
     */
    public static function where(Builder $query, array $columns, string $term, string $boolean = 'and'): Builder
    {
        $words = self::words($term);
        $folded = array_map(fn (string $c) => self::column($query, $c), $columns);

        return $query->where(function ($all) use ($words, $folded) {
            if ($words === []) {
                $all->whereRaw('1 = 0');
            }
            foreach ($words as $word) {
                $all->where(function ($any) use ($word, $folded) {
                    foreach ($folded as $sql) {
                        $any->orWhereRaw("{$sql} like ?", ["%{$word}%"]);
                    }
                });
            }
        }, null, null, $boolean);
    }

    /** The same, joined to what came before with «or». @param  list<string>  $columns */
    public static function orWhere(Builder $query, array $columns, string $term): Builder
    {
        return self::where($query, $columns, $term, 'or');
    }
}
