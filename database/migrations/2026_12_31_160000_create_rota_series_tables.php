<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ordered runs of children's talks or sermons on the rota (#1603), and the operations that change
 * several services at once. New tables only: nothing already on the rota joins a run by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rota_series', function (Blueprint $table): void {
            $table->id();
            $table->string('material', 20);
            $table->string('service', 10);
            // A label only. Two runs may share it.
            $table->string('name');
            $table->json('skipped_dates');
            $table->timestamps();

            $table->unique(['id', 'material']);
        });

        Schema::create('rota_series_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('rota_series_id');
            $table->string('material', 20);
            $table->unsignedInteger('position');
            // Restricted, as the service holds the item's words and deleting it would lose them.
            $table->foreignId('rota_service_plan_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('title')->nullable();
            $table->string('passage')->nullable();
            $table->timestamps();

            // The material is repeated so that a service can be held to one item for each of its slots.
            $table->foreign(['rota_series_id', 'material'])->references(['id', 'material'])->on('rota_series')->cascadeOnDelete();
            $table->unique(['rota_series_id', 'position']);
            $table->unique(['rota_service_plan_id', 'material']);
        });

        // The words are in one place: on the service, or here while the item has no date.
        DB::statement(<<<'SQL'
            ALTER TABLE `rota_series_items` ADD CONSTRAINT `rota_series_items_words_in_one_place_check`
            CHECK ((`rota_service_plan_id` IS NULL) = (`title` IS NOT NULL OR `passage` IS NOT NULL))
            SQL);

        Schema::create('rota_operations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('token')->unique();
            $table->foreignId('rota_series_id')->constrained('rota_series')->cascadeOnDelete();
            $table->string('description', 500);
            // `users.id` is a plain unsigned integer.
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('rota_operation_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rota_operation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rota_service_plan_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('rota_series_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('rota_change_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->json('before');
            $table->json('after');
            $table->unsignedInteger('version_after')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rota_operation_changes');
        Schema::dropIfExists('rota_operations');
        Schema::dropIfExists('rota_series_items');
        Schema::dropIfExists('rota_series');
    }
};
