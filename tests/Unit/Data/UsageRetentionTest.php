<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Plugins\Usage\Services\UsageRetention;

it('previews and deletes only old detail and expired holds while preserving aggregates', function (): void {
    $now = new DateTimeImmutable('2026-12-21 12:00:00 UTC');
    foreach (['2026-11-28 23:59:59', '2026-11-29 00:00:00', '2026-12-20 12:00:00'] as $date) {
        Capsule::table('usage_ledger')->insert([
            'principal_id' => 1, 'principal_type' => 'user', 'kind' => 'llm', 'occurred_at' => $date,
        ]);
    }
    Capsule::table('usage_buckets')->insert([
        'owner_type' => 'principal', 'owner_id' => 1, 'bucket_start' => '2026-11-30 23:45:00',
        'credits' => 15, 'total_tokens' => 100,
    ]);
    foreach ([-1, 0, 1] as $offset) {
        Capsule::table('usage_reservations')->insert([
            'id' => str_pad((string) ($offset + 2), 32, '0', STR_PAD_LEFT),
            'principal_id' => 1, 'credits' => 1, 'total_tokens' => 1, 'output_tokens' => 0,
            'expires_at' => $now->getTimestamp() + $offset,
        ]);
    }
    $retention = new UsageRetention();
    $preview = $retention->clean(1, $now);
    expect($preview)->toBe(['ledger' => 1, 'reservations' => 2, 'cutoff' => '2026-11-29 00:00:00'])
        ->and(Capsule::table('usage_ledger')->count())->toBe(3)
        ->and(Capsule::table('usage_reservations')->count())->toBe(3);
    expect($retention->clean(1, $now, true))->toBe($preview)
        ->and(Capsule::table('usage_ledger')->count())->toBe(2)
        ->and(Capsule::table('usage_reservations')->count())->toBe(1)
        ->and(Capsule::table('usage_buckets')->count())->toBe(1);
});

it('honours a longer retention and rejects invalid retention', function (): void {
    $retention = new UsageRetention();
    $now = new DateTimeImmutable('2026-12-21 12:00:00 UTC');
    expect($retention->clean(90, $now)['cutoff'])->toBe('2026-09-22 12:00:00');
    expect(fn() => $retention->clean(0, $now, true))->toThrow(InvalidArgumentException::class);
});
