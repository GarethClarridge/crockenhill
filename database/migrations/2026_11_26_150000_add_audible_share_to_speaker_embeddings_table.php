<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much of the sound a voice was measured on is not silence (video plan §4.1f W12).
 *
 * Silence embeds to a fixed vector, so a mostly silent recording matches whoever has a mostly
 * silent reference. Null means unmeasured, which naming and the voice library both refuse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('speaker_embeddings', function (Blueprint $table): void {
            $table->float('audible_share')->nullable()->after('duration_used');
        });
    }

    public function down(): void
    {
        Schema::table('speaker_embeddings', function (Blueprint $table): void {
            $table->dropColumn('audible_share');
        });
    }
};
