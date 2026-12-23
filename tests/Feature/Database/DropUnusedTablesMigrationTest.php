<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Rebuilds the four tables as they stood before the drop and runs the real migration on them.
 * MySQL commits each structure change at once, so RefreshDatabase cannot undo these: tearDown()
 * returns the worker's database to the migrated state, and no test writes to any other table.
 */
class DropUnusedTablesMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> Copied from the schema dump that preceded the drop. */
    private const array OLD_TABLES = [
        'documents' => <<<'SQL'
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
            SQL,
        'scripture_references' => <<<'SQL'
            CREATE TABLE `scripture_references` (
              `id` int unsigned NOT NULL AUTO_INCREMENT,
              `reference` varchar(11) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
              `song_id` smallint NOT NULL,
              `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
              `updated_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci
            SQL,
        'password_resets' => <<<'SQL'
            CREATE TABLE `password_resets` (
              `email` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
              `token` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
              `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
              KEY `password_resets_email_index` (`email`),
              KEY `password_resets_token_index` (`token`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci
            SQL,
        'sessions' => <<<'SQL'
            CREATE TABLE `sessions` (
              `id` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
              `payload` text CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
              `last_activity` int NOT NULL,
              `user_id` int DEFAULT NULL,
              `ip_address` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
              `user_agent` text CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
              UNIQUE KEY `sessions_id_unique` (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci
            SQL,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame([], $this->remainingTables(), 'The migrated schema should not hold these tables.');

        $sqlMode = $this->sqlMode();
        DB::statement("SET SESSION sql_mode = ''");

        foreach (self::OLD_TABLES as $create) {
            DB::statement($create);
        }

        DB::statement('SET SESSION sql_mode = ?', [$sqlMode]);
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::OLD_TABLES) as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    #[Test]
    public function it_drops_the_four_empty_tables_and_leaves_the_ones_in_use(): void
    {
        $this->migration()->up();

        $this->assertSame([], $this->remainingTables());
        $this->assertTrue(Schema::hasTable('password_reset_tokens'));
        $this->assertTrue(Schema::hasTable('church_service_review_sessions'));
    }

    /**
     * @param  array<string, int|string>  $row
     */
    #[Test]
    #[DataProvider('rows')]
    public function it_drops_nothing_when_any_table_holds_a_row(string $table, array $row): void
    {
        DB::table($table)->insert($row);

        try {
            $this->migration()->up();
            $this->fail('The migration should refuse a table that holds a row.');
        } catch (RuntimeException $exception) {
            $this->assertSame("The {$table} table is not empty, so no table was dropped.", $exception->getMessage());
        }

        $this->assertSame(array_keys(self::OLD_TABLES), $this->remainingTables());
        $this->assertSame(1, DB::table($table)->count());
    }

    /**
     * @return iterable<string, array{string, array<string, int|string>}>
     */
    public static function rows(): iterable
    {
        $created = ['created_at' => '2016-12-31 10:00:00'];
        $stamps = [...$created, 'updated_at' => '2016-12-31 10:00:00'];

        yield 'documents' => ['documents', ['title' => 'Rota', 'type' => 'rota', 'filename' => 'rota', 'filetype' => 'pdf', 'owner' => 'office', ...$stamps]];
        yield 'scripture_references' => ['scripture_references', ['reference' => 'John 3:16', 'song_id' => 1, ...$stamps]];
        yield 'password_resets' => ['password_resets', ['email' => 'member@example.com', 'token' => 'example', ...$created]];
        yield 'sessions' => ['sessions', ['id' => 'example', 'payload' => 'example', 'last_activity' => 1, 'user_agent' => 'example']];
    }

    #[Test]
    public function rolling_back_restores_the_original_tables_and_the_sql_mode(): void
    {
        $before = $this->definitions();
        $sqlMode = $this->sqlMode();

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($before, $this->definitions());
        $this->assertSame($sqlMode, $this->sqlMode());
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_23_140000_drop_unused_tables.php');
    }

    /**
     * @return list<string>
     */
    private function remainingTables(): array
    {
        return array_values(array_filter(array_keys(self::OLD_TABLES), Schema::hasTable(...)));
    }

    /**
     * @return array<string, string>
     */
    private function definitions(): array
    {
        $definitions = [];

        foreach (array_keys(self::OLD_TABLES) as $table) {
            $definitions[$table] = ((array) DB::selectOne("SHOW CREATE TABLE `{$table}`"))['Create Table'];
        }

        return $definitions;
    }

    private function sqlMode(): string
    {
        return (string) DB::scalar('SELECT @@SESSION.sql_mode');
    }
}
