<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the pipeline found about how a sermon's recording ends (audio-only plan R1, §4.7): the
     * trailing silence measured on the original axis, the decision it led to, and where any
     * `partial_recording` value came from, so a retry never overrides one set by hand.
     */
    public function up(): void
    {
        Schema::table('sermons', function (Blueprint $table): void {
            $table->json('recording_metadata')->nullable()->after('partial_recording');
        });
    }

    public function down(): void
    {
        Schema::table('sermons', function (Blueprint $table): void {
            $table->dropColumn('recording_metadata');
        });
    }
};
