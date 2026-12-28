<?php

namespace App\Http\Controllers\Concerns;

trait FiltersByAge
{
    /**
     * Keeps the patients whose age, as the patient list shows it, is the given number: the years between the year of
     * birth and this year, or when that is 0 the months, or when that is 0 too the days.
     *
     * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
     * @param mixed $value
     *
     * @return void
     */
    private function whereAge($query, $value)
    {
        $age = trim((string) $value);
        if (!ctype_digit($age)) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->whereRaw(
            '(CASE
                WHEN YEAR(CURDATE()) - YEAR(date_of_birth) > 0 THEN YEAR(CURDATE()) - YEAR(date_of_birth)
                WHEN MONTH(CURDATE()) - MONTH(date_of_birth) > 0 THEN MONTH(CURDATE()) - MONTH(date_of_birth)
                ELSE DAY(CURDATE()) - DAY(date_of_birth)
            END) = ?',
            [(int) $age]
        );
    }
}
