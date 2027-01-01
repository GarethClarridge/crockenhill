<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_emails', function (Blueprint $table): void {
            $table->id();
            // Compared byte for byte: the site's usual collation would treat "zoë@" and "zoe@" as one address.
            $table->string('email')->collation('utf8mb4_bin')->unique();
            $table->string('source', 20);
            $table->unsignedInteger('added_by_user_id')->nullable();
            $table->timestamps();

            $table->foreign('added_by_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_emails');
    }
};
