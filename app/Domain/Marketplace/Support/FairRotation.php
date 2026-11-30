<?php

namespace App\Domain\Marketplace\Support;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * A daily-seeded order for lists of tutors (EA audit P-04, P-05): no tutor is always first or always last, and a capped
 * candidate set (matching scores at most `max_candidates`) is a different slice each day instead of the oldest ids
 * forever. Plain integer arithmetic in SQL, so SQLite and PostgreSQL order the same way and the database pages it.
 */
final class FairRotation
{
    public const STEP = 7919;

    public const PRIME = 104729;

    /**
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function apply(Builder $query, string $idColumn, ?Carbon $day = null): Builder
    {
        $seed = crc32(($day ?? now())->toDateString()) % self::PRIME;

        return $query->orderByRaw("(({$idColumn} * ?) + ?) % ?", [self::STEP, $seed, self::PRIME])->orderBy($idColumn);
    }
}
