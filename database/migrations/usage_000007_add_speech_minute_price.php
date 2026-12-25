<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Spora\Plugins\Usage\Services\SpeechMigrationGuard;

return new class extends Migration {
    public function up(): void
    {
        if (!Capsule::schema()->hasTable('usage_prices') || Capsule::schema()->hasColumn('usage_prices', 'minute_price')) {
            return;
        }

        Capsule::schema()->table('usage_prices', static function (Blueprint $table): void {
            $table->decimal('minute_price', 20, 8)->default(0);
        });
    }

    public function down(): void
    {
        SpeechMigrationGuard::assertNoSpeechState();

        if (Capsule::schema()->hasTable('usage_prices') && Capsule::schema()->hasColumn('usage_prices', 'minute_price')) {
            Capsule::schema()->table('usage_prices', static function (Blueprint $table): void {
                $table->dropColumn('minute_price');
            });
        }
    }

};
