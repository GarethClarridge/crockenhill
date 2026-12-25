<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\PageSeeder;
use Illuminate\Foundation\Testing\Attributes\Seed;
use Illuminate\Foundation\Testing\Attributes\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase as PhpunitTestCase;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * No test class may have Laravel seed the database while building it: those rows are saved for good
 * and fail later tests in the same process. `$this->seed()` inside a RefreshDatabase test is fine,
 * because the test's transaction rolls it back.
 */
class SampleDataIsolationTest extends PhpunitTestCase
{
    #[Test]
    public function no_test_class_has_the_database_built_with_sample_data(): void
    {
        $classes = self::databaseTestClasses();

        $this->assertNotSame([], $classes);
        $this->assertSame(
            [],
            array_values(array_filter($classes, self::buildsWithSampleData(...))),
            'Create the rows these tests need with factories, or call $this->seed() inside the test.',
        );
    }

    /**
     * @return array<string, array{TestCase, bool}>
     */
    public static function waysToAsk(): array
    {
        return [
            'not asking' => [new class('x') extends TestCase
            {
                use RefreshDatabase;
            }, false],
            '$seed' => [new class('x') extends TestCase
            {
                use RefreshDatabase;

                protected $seed = true;
            }, true],
            '$seeder' => [new class('x') extends TestCase
            {
                use RefreshDatabase;

                protected string $seeder = PageSeeder::class;
            }, true],
            '#[Seed]' => [new #[Seed] class('x') extends TestCase
            {
                use RefreshDatabase;
            }, true],
            '#[Seeder]' => [new #[Seeder(PageSeeder::class)] class('x') extends TestCase
            {
                use RefreshDatabase;
            }, true],
            'shouldSeed()' => [new class('x') extends TestCase
            {
                use RefreshDatabase;

                protected function shouldSeed(): bool
                {
                    return true;
                }
            }, true],
        ];
    }

    #[Test]
    #[DataProvider('waysToAsk')]
    public function each_way_of_asking_for_sample_data_is_recognised(TestCase $test, bool $asks): void
    {
        $this->assertSame($asks, self::buildsWithSampleData($test::class));
    }

    /**
     * Asks Laravel itself, so every way it offers of turning seeding on is covered.
     *
     * @param  class-string  $class
     */
    private static function buildsWithSampleData(string $class): bool
    {
        $test = new ReflectionClass($class);
        $options = $test->getMethod('migrateFreshUsing')->invoke($test->newInstanceWithoutConstructor());

        return ($options['--seed'] ?? false) || isset($options['--seeder']);
    }

    /**
     * Every class in the default suites that has Laravel build the test database.
     *
     * @return list<class-string>
     */
    private static function databaseTestClasses(): array
    {
        $tests = dirname(__DIR__);
        $classes = [];

        foreach (Finder::create()->files()->name('*Test.php')->in(["{$tests}/Feature", "{$tests}/Integration", "{$tests}/Unit"]) as $file) {
            $class = 'Tests'.str_replace([$tests, '.php', '/'], ['', '', '\\'], $file->getPathname());

            if (class_exists($class) && method_exists($class, 'migrateFreshUsing')) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
