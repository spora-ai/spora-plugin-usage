<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Spora\Plugins\Usage\Services\SpeechMigrationGuard;

return new class extends Migration {
    public function up(): void
    {
        if (Capsule::schema()->hasTable('usage_ledger')) {
            if (!Capsule::schema()->hasColumn('usage_ledger', 'audio_duration_ms')) {
                Capsule::schema()->table('usage_ledger', static function (Blueprint $table): void {
                    $table->unsignedBigInteger('audio_duration_ms')->nullable();
                });
            }
            if (!Capsule::schema()->hasColumn('usage_ledger', 'speech_idempotency_key')) {
                Capsule::schema()->table('usage_ledger', static function (Blueprint $table): void {
                    $table->string('speech_idempotency_key', 64)->nullable()->unique();
                });
            }
        }

        if (Capsule::schema()->hasTable('usage_reservations')
            && !Capsule::schema()->hasColumn('usage_reservations', 'kind')) {
            Capsule::schema()->table('usage_reservations', static function (Blueprint $table): void {
                $table->string('kind', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        SpeechMigrationGuard::assertNoSpeechState();

        if (Capsule::schema()->hasTable('usage_reservations') && Capsule::schema()->hasColumn('usage_reservations', 'kind')) {
            Capsule::schema()->table('usage_reservations', static fn (Blueprint $table) => $table->dropColumn('kind'));
        }
        if (Capsule::schema()->hasTable('usage_ledger')) {
            if (Capsule::schema()->hasColumn('usage_ledger', 'speech_idempotency_key')) {
                Capsule::schema()->table('usage_ledger', static fn (Blueprint $table) => $table->dropUnique(['speech_idempotency_key']));
                Capsule::schema()->table('usage_ledger', static fn (Blueprint $table) => $table->dropColumn('speech_idempotency_key'));
            }
            if (Capsule::schema()->hasColumn('usage_ledger', 'audio_duration_ms')) {
                Capsule::schema()->table('usage_ledger', static fn (Blueprint $table) => $table->dropColumn('audio_duration_ms'));
            }
        }
    }

};
