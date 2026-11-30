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
    public const PRIME = 104729;

    /**
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function apply(Builder $query, string $idColumn, ?Carbon $day = null): Builder
    {
        // Multiplying by a different factor each day (a bijection modulo the prime) gives a genuinely different order
        // every day. Adding a daily offset instead only rotates one fixed circular order, so a tutor in an unlucky spot
        // was rarely near the top (simulated over 30 days: 3 to 27 appearances in the top half, against 12 to 21 here).
        $multiplier = 1 + crc32(($day ?? now())->toDateString()) % (self::PRIME - 1);

        return $query->orderByRaw("(({$idColumn} % ?) * ?) % ?", [self::PRIME, $multiplier, self::PRIME])->orderBy($idColumn);
    }
}
