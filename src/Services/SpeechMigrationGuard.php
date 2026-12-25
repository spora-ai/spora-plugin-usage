<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use RuntimeException;

/** Refuse speech schema rollback while data still depends on its columns. */
final class SpeechMigrationGuard
{
    public static function assertNoSpeechState(): void
    {
        $schema = Capsule::schema();
        if ($schema->hasTable('usage_prices') && $schema->hasColumn('usage_prices', 'kind')
            && Capsule::table('usage_prices')->where('kind', 'speech')->exists()) {
            self::refuse();
        }
        if ($schema->hasTable('usage_ledger')) {
            if ($schema->hasColumn('usage_ledger', 'kind') && Capsule::table('usage_ledger')->where('kind', 'speech')->exists()) {
                self::refuse();
            }
            if ($schema->hasColumn('usage_ledger', 'speech_idempotency_key')
                && Capsule::table('usage_ledger')->whereNotNull('speech_idempotency_key')->exists()) {
                self::refuse();
            }
        }
        if ($schema->hasTable('usage_reservations') && $schema->hasColumn('usage_reservations', 'kind')
            && Capsule::table('usage_reservations')->where('kind', 'speech')->where('expires_at', '>', time())->exists()) {
            self::refuse();
        }
    }

    private static function refuse(): never
    {
        throw new RuntimeException(
            'Cannot roll back speech metering while speech prices, ledger records, or active reservations exist. Preserve and restore that data before downgrading.',
        );
    }
}
