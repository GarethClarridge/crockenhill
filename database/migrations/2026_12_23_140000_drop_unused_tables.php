<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Drops four empty tables that no code reads or writes: `documents` and `scripture_references`
 * outlived the features they served, `password_reset_tokens` replaced `password_resets`, and
 * sessions are not kept in the database.
 */
return new class extends Migration
{
    private const array TABLES = ['documents', 'scripture_references', 'password_resets', 'sessions'];

    /**
     * Every table is checked before any is dropped, and one statement drops all four, so a refusal
     * or a failure leaves them all in place.
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException("The {$table} table is not empty, so no table was dropped.");
            }
        }

        DB::statement('DROP TABLE `'.implode('`, `', self::TABLES).'`');
    }

    /**
     * The original zero-date defaults are refused by strict mode, so it is relaxed while the tables
     * are recreated.
     */
    public function down(): void
    {
        $sqlMode = DB::scalar('SELECT @@SESSION.sql_mode');

        DB::statement("SET SESSION sql_mode = ''");

        try {
            DB::statement(<<<'SQL'
                CREATE TABLE `documents` (
                  `id` int unsigned NOT NULL AUTO_INCREMENT,
                  `title` varchar(75) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `type` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `filename` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `filetype` varchar(8) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `owner` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
                  `updated_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
                  PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci
                SQL);

            DB::statement(<<<'SQL'
                CREATE TABLE `scripture_references` (
                  `id` int unsigned NOT NULL AUTO_INCREMENT,
                  `reference` varchar(11) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `song_id` smallint NOT NULL,
                  `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
                  `updated_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
                  PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci
                SQL);

            DB::statement(<<<'SQL'
                CREATE TABLE `password_resets` (
                  `email` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `token` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
                  KEY `password_resets_email_index` (`email`),
                  KEY `password_resets_token_index` (`token`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci
                SQL);

            DB::statement(<<<'SQL'
                CREATE TABLE `sessions` (
                  `id` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `payload` text CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  `last_activity` int NOT NULL,
                  `user_id` int DEFAULT NULL,
                  `ip_address` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
                  `user_agent` text CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
                  UNIQUE KEY `sessions_id_unique` (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci
                SQL);
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$sqlMode]);
        }
    }
};
