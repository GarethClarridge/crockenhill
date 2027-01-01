<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lets a morning go without its children's talk or mission slot (#1601). Every service starts with both on; evenings never use them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rota_service_plans', function (Blueprint $table): void {
            $table->boolean('has_childrens_talk')->default(true)->after('reader');
            $table->boolean('has_mission_slot')->default(true)->after('childrens_talk_subject');
        });
    }

    public function down(): void
    {
        Schema::table('rota_service_plans', function (Blueprint $table): void {
            $table->dropColumn(['has_childrens_talk', 'has_mission_slot']);
        });
    }
};
