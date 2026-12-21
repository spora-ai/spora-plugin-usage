<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration {
    public function up(): void
    {
        if (!Capsule::schema()->hasTable('usage_ledger')) {
            return;
        }

        if (!Capsule::schema()->hasColumn('usage_ledger', 'cache_creation_tokens')) {
            Capsule::schema()->table('usage_ledger', function (Blueprint $table): void {
                $table->unsignedBigInteger('cache_creation_tokens')->default(0);
            });
        }

        if (!Capsule::schema()->hasColumn('usage_ledger', 'tool_succeeded')) {
            Capsule::schema()->table('usage_ledger', function (Blueprint $table): void {
                $table->boolean('tool_succeeded')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (!Capsule::schema()->hasTable('usage_ledger')) {
            return;
        }

        foreach (['cache_creation_tokens', 'tool_succeeded'] as $column) {
            if (Capsule::schema()->hasColumn('usage_ledger', $column)) {
                Capsule::schema()->table('usage_ledger', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
