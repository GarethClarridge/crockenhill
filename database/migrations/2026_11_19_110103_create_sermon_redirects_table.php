<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A sermon absorbed into another at release: the second side of a cassette whose service is
     * now one sermon. Its row stays (quarantined) so a rollback can restore it, and every URL that
     * named it answers with a permanent redirect to the sermon that absorbed it.
     *
     * The release owns each row: it records the operation and batch that wrote it and the state
     * the absorbed sermon had before, which is what a rollback puts back.
     */
    public function up(): void
    {
        Schema::create('sermon_redirects', function (Blueprint $table): void {
            $table->id();
            // `sermons.id` is an unsigned int, not a bigint.
            $table->unsignedInteger('from_sermon_id')->unique();
            $table->unsignedInteger('to_sermon_id')->index();
            $table->foreignId('historic_import_operation_id')->constrained('historic_import_operations')->restrictOnDelete();
            $table->string('release_batch_key', 191);
            $table->string('prior_publication_state', 32);
            $table->string('reason', 64);
            $table->timestamps();

            $table->index(['historic_import_operation_id', 'release_batch_key'], 'sermon_redirects_release_batch_index');
            $table->foreign('from_sermon_id')->references('id')->on('sermons')->restrictOnDelete();
            $table->foreign('to_sermon_id')->references('id')->on('sermons')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sermon_redirects');
    }
};
