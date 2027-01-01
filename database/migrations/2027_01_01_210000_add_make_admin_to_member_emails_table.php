<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('member_emails', function (Blueprint $table): void {
            $table->boolean('make_admin')->default(false)->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('member_emails', function (Blueprint $table): void {
            $table->dropColumn('make_admin');
        });
    }
};
