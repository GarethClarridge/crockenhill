<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Reads the text of every migration and refuses the unsafe shapes. The
 * "Database migration policy" in AGENTS.md states the rules.
 *
 * It is a text check, so it cannot see a data change made through an unusual
 * helper, `config()` or `app()` lookups, or a `down()` that loses data. A
 * trigger whose body holds `UPDATE x SET` would be read as a data change.
 */
class MigrationSafetyTest extends TestCase
{
    /** Exceptions are only for migrations written before this guard. */
    private const string GUARD_ADDED = '2026_12_23';

    private const string APP_CODE = 'app code';

    private const string MIXED = 'structure and data';

    private const string NO_WAY_BACK = 'no way back';

    /**
     * Already deployed, so never edited. These lists may only get shorter.
     *
     * @var array<string, list<string>>
     */
    private const array EXCEPTIONS = [
        self::APP_CODE => [
            '2026_07_10_155218_add_archive_eval_to_inbound_emails_status_enum.php',
            '2026_08_09_120000_add_portable_source_key_identity_to_church_service_source_records.php',
            '2026_08_09_200000_create_historic_import_operations_table.php',
            '2026_08_09_200001_create_historic_import_checkpoints_table.php',
            '2026_08_09_223000_add_publication_quarantine_to_sermons_table.php',
            '2026_08_10_090000_add_publication_quarantine_to_song_videos_table.php',
            '2026_08_13_193205_add_publication_quarantine_to_song_usage_reports_table.php',
            '2026_09_03_104053_add_occasion_to_church_services_table.php',
            '2026_09_23_212016_rename_sermons_nav_page_to_talks.php',
            '2026_09_24_061346_restamp_short_talk_classification_signatures.php',
        ],
        self::MIXED => [
            '2026_07_07_190047_add_first_line_key_to_songs_table.php',
            '2026_07_10_155218_add_archive_eval_to_inbound_emails_status_enum.php',
            '2026_08_03_000001_add_projection_state_to_church_services_table.php',
            '2026_08_09_120000_add_portable_source_key_identity_to_church_service_source_records.php',
            '2026_09_23_215702_rename_childrens_talk_section_type_to_short_talk.php',
        ],
        self::NO_WAY_BACK => [
            '2026_11_12_100000_add_church_update_talk_type.php',
        ],
    ];

    /** @var array<string, string> */
    private const array ADVICE = [
        self::APP_CODE => 'uses the app\'s own code. App code changes later; a migration must not. Copy the values or the small function into the migration.',
        self::MIXED => 'changes structure and data together. MySQL commits each structure change at once, so a failure half-way cannot be undone or re-run. Split it: (1) a migration that only adds the new column or table; (2) a separate migration or command that fills it; (3) in a later release, a migration that tightens or drops.',
        self::NO_WAY_BACK => 'has no down(), or an empty one with no comment. Write the down(), or leave it empty with a comment saying how to fix forward.',
    ];

    #[Test]
    #[DataProvider('snippets')]
    public function it_recognises_unsafe_migrations(string $up, array $expected, ?string $down = null, string $uses = ''): void
    {
        $down ??= "public function down(): void { Schema::dropIfExists('widgets'); }";

        $source = "<?php\n{$uses}\nreturn new class extends Migration {\npublic function up(): void {\n{$up}\n}\n{$down}\n};\n";

        $this->assertSame($expected, $this->problemsIn($source));
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2?: string|null, 3?: string}>
     */
    public static function snippets(): iterable
    {
        $create = "Schema::create('widgets', function (Blueprint \$table) { \$table->increments('id'); \$table->foreignId('a')->cascadeOnDelete(); });";

        yield 'structure only' => [$create, []];
        yield 'data only' => ["DB::table('widgets')->where('id', 1)->update(['a' => 2]);", [], 'public function down(): void { /* Fix forward. */ }'];
        yield 'reads then refuses' => ["if (DB::table('widgets')->exists()) { throw new RuntimeException('no'); }\n{$create}", []];
        yield 'foreign key switch around data' => ["Schema::disableForeignKeyConstraints(); DB::table('widgets')->delete();", [], 'public function down(): void { /* Fix forward. */ }'];
        yield 'schema read with data' => ["if (Schema::hasColumn('widgets', 'a')) { DB::table('widgets')->insert(['a' => 1]); }", [], 'public function down(): void { /* Fix forward. */ }'];
        yield 'foreign key clauses in raw SQL' => ["DB::statement('ALTER TABLE widgets ADD FOREIGN KEY (a) REFERENCES b (id) ON UPDATE CASCADE ON DELETE SET NULL');", []];

        yield 'imported app class' => [$create, [self::APP_CODE], null, 'use App\Enums\WidgetKind;'];
        yield 'grouped app import' => [$create, [self::APP_CODE], null, 'use App\{Enums\WidgetKind, Support\Widgets};'];
        yield 'fully qualified app class' => ['$value = \App\Support\Widgets::key();', [self::APP_CODE]];
        yield 'artisan call' => ["Artisan::call('widgets:fill');", [self::APP_CODE]];
        yield 'seeder' => [$create, [self::APP_CODE], null, 'use Database\Seeders\WidgetSeeder;'];
        yield 'app name in a string or comment' => ["// see \\App\\Models\\Widget\n\$type = 'App\\Models\\Widget';", []];

        yield 'column then backfill' => ["{$create}\nDB::table('widgets')->update(['a' => 1]);", [self::MIXED]];
        yield 'data in down only' => [$create, [self::MIXED], "public function down(): void { DB::table('widgets')->delete(); }"];
        yield 'connection schema with insert' => ["Schema::connection('other')->table('widgets', fn () => null); DB::table('widgets')->insert([]);", [self::MIXED]];
        yield 'raw alter and update' => ["DB::statement('ALTER TABLE widgets ADD a INT'); DB::statement(\"UPDATE {\$table} SET a = 1\");", [self::MIXED]];
        yield 'heredoc SQL' => ["DB::unprepared(<<<'SQL'\n    CREATE TABLE widgets (id INT);\n    INSERT INTO widgets VALUES (1);\n    SQL);", [self::MIXED]];
        yield 'concatenated update' => ["{$create}\nDB::statement('UPDATE '.\$table.' SET a = 1');", [self::MIXED]];
        yield 'DB facade write' => ["{$create}\nDB::delete('from widgets');", [self::MIXED]];
        yield 'truncate with structure' => ["{$create}\nDB::statement('TRUNCATE TABLE widgets');", [self::MIXED]];

        yield 'no down' => [$create, [self::NO_WAY_BACK], ''];
        yield 'empty down' => [$create, [self::NO_WAY_BACK], 'public function down(): void {}'];
        yield 'empty down with a reason' => [$create, [], "public function down(): void {\n// Fix forward with a new migration.\n}"];
    }

    #[Test]
    public function the_advice_for_mixed_changes_says_how_to_split_them(): void
    {
        $message = $this->newOffenderMessage(self::MIXED, ['2027_01_01_000000_example.php']);

        $this->assertStringContainsString('2027_01_01_000000_example.php', $message);
        $this->assertStringContainsString('Split it: (1)', $message);
        $this->assertStringContainsString('in a later release', $message);
    }

    #[Test]
    public function no_migration_is_unsafe_unless_it_predates_the_guard(): void
    {
        $offenders = array_fill_keys(array_keys(self::EXCEPTIONS), []);

        foreach ($this->migrations() as $path) {
            foreach ($this->problemsIn((string) file_get_contents($path)) as $problem) {
                $offenders[$problem][] = basename($path);
            }
        }

        foreach (self::EXCEPTIONS as $problem => $excused) {
            $new = array_values(array_diff($offenders[$problem], $excused));
            $this->assertSame([], $new, $this->newOffenderMessage($problem, $new));

            $stale = array_values(array_diff($excused, $offenders[$problem]));
            $this->assertSame([], $stale, "These no longer need excusing for '{$problem}'; remove them from the list: ".implode(', ', $stale));
        }
    }

    #[Test]
    public function no_exception_is_as_new_as_the_guard(): void
    {
        foreach (self::EXCEPTIONS as $excused) {
            foreach ($excused as $file) {
                $this->assertLessThan(self::GUARD_ADDED, substr($file, 0, 10), "{$file} is newer than the guard: fix the migration instead of excusing it.");
            }
        }
    }

    /**
     * @return list<string>
     */
    private function migrations(): array
    {
        $paths = glob(dirname(__DIR__, 3).'/database/migrations/*.php') ?: [];

        $this->assertNotEmpty($paths, 'No migrations found: has the folder moved?');

        return $paths;
    }

    /**
     * @param  list<string>  $files
     */
    private function newOffenderMessage(string $problem, array $files): string
    {
        return implode(', ', $files).' '.self::ADVICE[$problem];
    }

    /**
     * Judges the whole file, `up()` and `down()` together.
     *
     * @return list<string>
     */
    private function problemsIn(string $source): array
    {
        $all = PhpToken::tokenize($source);
        $code = array_values(array_filter($all, fn (PhpToken $token): bool => ! $token->isIgnorable()));
        $statements = $this->stringsByStatement($code);

        $problems = [];

        if ($this->usesAppCode($code)) {
            $problems[] = self::APP_CODE;
        }

        if ($this->changesStructure($code, $statements) && $this->changesData($code, $statements)) {
            $problems[] = self::MIXED;
        }

        if ($this->hasNoWayBack($all)) {
            $problems[] = self::NO_WAY_BACK;
        }

        return $problems;
    }

    /**
     * Seeders, factories and Artisan commands run app code without naming it.
     * Class names held in strings are allowed: they can be stored values.
     *
     * @param  list<PhpToken>  $code
     */
    private function usesAppCode(array $code): bool
    {
        foreach ($code as $index => $token) {
            $next = $code[$index + 1] ?? null;

            if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && preg_match('/^\\\\?(App|Database\\\\(Seeders|Factories))\\\\/', $token->text) === 1) {
                return true;
            }

            if ($token->is(T_STRING) && $token->text === 'App' && $next?->is(T_NS_SEPARATOR)) {
                return true;
            }

            if (preg_match('/(^|\\\\)Artisan$/', $token->text) === 1 && $next?->is(T_DOUBLE_COLON)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<PhpToken>  $code
     * @param  list<string>  $statements
     */
    private function changesStructure(array $code, array $statements): bool
    {
        foreach ($code as $index => $token) {
            if ($token->text !== 'Schema' && ! str_ends_with($token->text, '\\Schema')) {
                continue;
            }

            if (! ($code[$index + 1] ?? null)?->is(T_DOUBLE_COLON)) {
                continue;
            }

            $method = $code[$index + 2]->text;

            if ($method === 'connection') {
                $method = $this->methodAfterCall($code, $index + 3);
            }

            if (preg_match('/^(has|get|whenTable|disableForeignKey|enableForeignKey|withoutForeignKey)/', $method) !== 1) {
                return true;
            }
        }

        return $this->anyMatches('/\b(ALTER|CREATE|DROP|RENAME)\s+(OR\s+REPLACE\s+)?((TEMPORARY|UNIQUE|FULLTEXT|SPATIAL)\s+)?(TABLE|INDEX|VIEW|TRIGGER)\b/i', $statements);
    }

    /**
     * @param  list<PhpToken>  $code
     * @param  list<string>  $statements
     */
    private function changesData(array $code, array $statements): bool
    {
        $writes = '/^(insert|insertOrIgnore|insertGetId|insertUsing|upsert|update|updateOrInsert|updateOrCreate|updateQuietly|delete|deleteQuietly|forceDelete|truncate|increment|incrementEach|decrement|decrementEach|save|saveQuietly|saveMany)$/';

        foreach ($code as $index => $token) {
            $isMethodCall = $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]);
            $isDatabaseCall = $token->is(T_DOUBLE_COLON)
                && preg_match('/(^|\\\\)DB$/', $code[$index - 1]->text) === 1;

            if (($isMethodCall || $isDatabaseCall)
                && preg_match($writes, $code[$index + 1]->text) === 1
                && ($code[$index + 2] ?? null)?->text === '(') {
                return true;
            }
        }

        return $this->anyMatches('/\b(INSERT\s+(IGNORE\s+)?INTO|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE\s+TABLE)\b/i', $statements)
            || $this->anyMatches('/\bUPDATE\s+(IGNORE\s+)?\S+(\s+(AS\s+)?\w+)?(\s+((INNER|LEFT|RIGHT)\s+)?JOIN\b.+?)?\s+SET\b/is', $statements);
    }

    /**
     * The name of the method chained after the call whose `(` is at $open.
     *
     * @param  list<PhpToken>  $code
     */
    private function methodAfterCall(array $code, int $open): string
    {
        $depth = 0;

        for ($index = $open; isset($code[$index]); $index++) {
            $depth += match ($code[$index]->text) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth === 0) {
                return $code[$index + 2]->text ?? '';
            }
        }

        return '';
    }

    /**
     * The string contents of each statement, so that SQL split by interpolation
     * or concatenation reads as one piece.
     *
     * @param  list<PhpToken>  $code
     * @return list<string>
     */
    private function stringsByStatement(array $code): array
    {
        $statements = [''];

        foreach ($code as $token) {
            if ($token->text === ';') {
                $statements[] = '';
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $statements[array_key_last($statements)] .= substr($token->text, 1, -1);
            } elseif ($token->is(T_ENCAPSED_AND_WHITESPACE)) {
                $statements[array_key_last($statements)] .= $token->text;
            } elseif ($token->is(T_VARIABLE)) {
                $statements[array_key_last($statements)] .= 'value';
            }
        }

        return $statements;
    }

    /**
     * @param  list<string>  $statements
     */
    private function anyMatches(string $pattern, array $statements): bool
    {
        return preg_grep($pattern, $statements) !== [];
    }

    /**
     * A missing `down()`, or one with neither code nor a comment. A comment is
     * all that can be checked: not whether it is any good.
     *
     * @param  list<PhpToken>  $tokens
     */
    private function hasNoWayBack(array $tokens): bool
    {
        $tokens = array_values(array_filter($tokens, fn (PhpToken $token): bool => ! $token->is(T_WHITESPACE)));

        foreach ($tokens as $index => $token) {
            if (! $token->is(T_FUNCTION) || ($tokens[$index + 1]->text ?? '') !== 'down') {
                continue;
            }

            for ($open = $index; $tokens[$open]->text !== '{'; $open++) {
            }

            return $tokens[$open + 1]->text === '}';
        }

        return true;
    }
}
