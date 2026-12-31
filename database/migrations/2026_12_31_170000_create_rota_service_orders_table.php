<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The planned order of service and sermon points for a service on the rota (#1587).
 *
 * One row for each service, apart from `rota_service_plans` so that changing who leads and changing
 * the songs are separate edits with a version each. Nothing the rota holds is repeated here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rota_service_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rota_service_plan_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('items')->nullable();
            $table->json('sermon_points')->nullable();
            // 0 until somebody saves it.
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rota_service_orders');
    }
};
