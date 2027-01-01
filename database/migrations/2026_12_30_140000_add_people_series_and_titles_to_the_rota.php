<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lets the leader and children's talk speaker be chosen from the preachers, and gives talks a series and title (#1583). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rota_service_plans', function (Blueprint $table): void {
            $table->foreignId('leader_preacher_id')->nullable()->after('leader')->constrained('preachers')->nullOnDelete();
            $table->string('sermon_series')->nullable()->after('preacher_name');
            $table->string('sermon_title')->nullable()->after('sermon_series');
            $table->foreignId('childrens_talk_preacher_id')->nullable()->after('childrens_talk_speaker')->constrained('preachers')->nullOnDelete();
            $table->string('childrens_talk_series')->nullable()->after('childrens_talk_preacher_id');
        });
    }

    public function down(): void
    {
        Schema::table('rota_service_plans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('leader_preacher_id');
            $table->dropConstrainedForeignId('childrens_talk_preacher_id');
            $table->dropColumn(['sermon_series', 'sermon_title', 'childrens_talk_series']);
        });
    }
};
