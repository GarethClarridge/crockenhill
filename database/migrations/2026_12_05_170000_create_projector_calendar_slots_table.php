<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projector_calendar_slots', function (Blueprint $table): void {
            $table->id();
            $table->string('notice_slug', 64);
            $table->dateTime('start_datetime')->index();
            $table->dateTime('end_datetime');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projector_calendar_slots');
    }
};
