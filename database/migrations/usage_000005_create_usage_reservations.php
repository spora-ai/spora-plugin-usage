<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration {
    public function up(): void
    {
        if (Capsule::schema()->hasTable('usage_reservations')) {
            return;
        }

        Capsule::schema()->create('usage_reservations', static function (Blueprint $table): void {
            $table->string('id', 32)->primary();
            $table->unsignedBigInteger('principal_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('tool_class', 191)->nullable();
            $table->decimal('credits', 20, 8);
            $table->unsignedBigInteger('total_tokens');
            $table->unsignedBigInteger('output_tokens');
            $table->unsignedBigInteger('expires_at')->index();
            $table->index(['principal_id', 'expires_at']);
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Capsule::schema()->dropIfExists('usage_reservations');
    }
};
