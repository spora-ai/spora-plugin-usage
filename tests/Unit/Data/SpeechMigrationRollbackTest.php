<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;

it('refuses either speech migration downgrade before dropping any billing state', function (): void {
    $speechStates = [
        static function (): void {
            Capsule::table('usage_prices')->insert([
                'kind' => 'speech', 'provider' => 'mistral', 'key' => 'voxtral-mini-latest',
            ]);
        },
        static function (): void {
            Capsule::table('usage_ledger')->insert([
                'principal_id' => 1, 'principal_type' => 'group', 'kind' => 'speech', 'occurred_at' => date('Y-m-d H:i:s'),
            ]);
        },
        static function (): void {
            Capsule::table('usage_reservations')->insert([
                'id' => str_repeat('a', 32), 'principal_id' => 1, 'kind' => 'speech',
                'credits' => 0, 'total_tokens' => 0, 'output_tokens' => 0, 'expires_at' => time() + 900,
            ]);
        },
    ];

    foreach ($speechStates as $seedSpeechState) {
        Capsule::table('usage_prices')->delete();
        Capsule::table('usage_ledger')->delete();
        Capsule::table('usage_reservations')->delete();
        $seedSpeechState();

        foreach ([
            require __DIR__ . '/../../../database/migrations/usage_000007_add_speech_minute_price.php',
            require __DIR__ . '/../../../database/migrations/usage_000006_add_speech_metering.php',
        ] as $migration) {
            expect(fn() => $migration->down())->toThrow(RuntimeException::class);
            expect(Capsule::schema()->hasColumn('usage_prices', 'minute_price'))->toBeTrue()
                ->and(Capsule::schema()->hasColumn('usage_ledger', 'audio_duration_ms'))->toBeTrue()
                ->and(Capsule::schema()->hasColumn('usage_ledger', 'speech_idempotency_key'))->toBeTrue()
                ->and(Capsule::schema()->hasColumn('usage_reservations', 'kind'))->toBeTrue();
        }
    }
});

it('allows speech migration rollback when only expired speech holds remain', function (): void {
    Capsule::table('usage_reservations')->insert([
        'id' => str_repeat('b', 32), 'principal_id' => 1, 'kind' => 'speech',
        'credits' => 0, 'total_tokens' => 0, 'output_tokens' => 0, 'expires_at' => time() - 1,
    ]);
    $minutePrice = require __DIR__ . '/../../../database/migrations/usage_000007_add_speech_minute_price.php';
    $speechMetering = require __DIR__ . '/../../../database/migrations/usage_000006_add_speech_metering.php';
    $minutePrice->down();
    $speechMetering->down();

    expect(Capsule::schema()->hasColumn('usage_prices', 'minute_price'))->toBeFalse()
        ->and(Capsule::schema()->hasColumn('usage_ledger', 'audio_duration_ms'))->toBeFalse()
        ->and(Capsule::schema()->hasColumn('usage_ledger', 'speech_idempotency_key'))->toBeFalse()
        ->and(Capsule::schema()->hasColumn('usage_reservations', 'kind'))->toBeFalse()
        ->and(Capsule::table('usage_reservations')->count())->toBe(1);
});
