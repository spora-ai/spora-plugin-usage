<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\Services;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use InvalidArgumentException;

/** Explicit maintenance for detailed records and expired admission holds. */
final class UsageRetention
{
    /**
     * Keep the current calendar month even when retention is shorter.
     * A two-day buffer also covers applications using another time zone
     * for monthly limits than the database's local timestamps.
     * Buckets remain intact because all-time limits depend on them.
     *
     * @return array{ledger: int, reservations: int, cutoff: string}
     */
    public function clean(int $days, DateTimeImmutable $now, bool $execute = false): array
    {
        if ($days < 1 || $days > 365000) {
            throw new InvalidArgumentException('Retention must be between 1 and 365000 days.');
        }

        $monthStart = $now->modify('first day of this month')->setTime(0, 0)->modify('-2 days');
        $cutoff = min($now->modify("-{$days} days"), $monthStart)->format('Y-m-d H:i:s');
        $expires = $now->getTimestamp();
        $ledger = Capsule::table('usage_ledger')->where('occurred_at', '<', $cutoff);
        $reservations = Capsule::table('usage_reservations')->where('expires_at', '<=', $expires);
        if (!$execute) {
            return ['ledger' => $ledger->count(), 'reservations' => $reservations->count(), 'cutoff' => $cutoff];
        }

        // Bound each delete to avoid holding a large ledger lock for the
        // duration of an entire retention run.
        $deleted = 0;
        do {
            $ids = (clone $ledger)->orderBy('id')->limit(1000)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            $count = (clone $ledger)->whereIn('id', $ids)->delete();
            $deleted += $count;
        } while ($count > 0);

        return ['ledger' => $deleted, 'reservations' => $reservations->delete(), 'cutoff' => $cutoff];
    }
}
