<?php

declare(strict_types=1);

namespace Tests\Integration\Livewire;

use Livewire\Attributes\Computed;
use Livewire\Component;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Livewire remembers a `#[Computed]` value only when it is read as a property
 * (`$this->sermons`). Calling the method (`$this->sermons()`) runs its queries again each time.
 */
class ComputedPropertiesAreReadAsPropertiesTest extends TestCase
{
    #[Test]
    public function no_livewire_component_calls_a_computed_property_as_a_method(): void
    {
        $componentsChecked = 0;
        $calls = [];

        foreach ($this->livewireComponents() as $component) {
            $computed = $this->computedNames($component);

            if ($computed === []) {
                continue;
            }

            $componentsChecked++;
            $classFiles = $this->classFiles($component);
            $views = $this->viewFiles($classFiles);
            $this->assertNotSame([], $views, "No Blade view found for {$component->getName()}.");

            foreach ([...$classFiles, ...$views] as $file) {
                foreach ($this->methodCalls((string) file_get_contents($file), $computed) as $call) {
                    $calls[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file).": {$call}";
                }
            }
        }

        $this->assertGreaterThan(0, $componentsChecked, 'No component with a computed property was found.');
        $this->assertSame([], array_values(array_unique($calls)), 'Read computed properties without parentheses.');
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('sources')]
    public function the_scan_finds_calls_but_not_property_reads(string $source, array $expected): void
    {
        $this->assertSame($expected, $this->methodCalls($source, ['sermons']));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function sources(): iterable
    {
        yield 'call in a class' => ['<?php $total = $this->sermons()->total();', ['$this->sermons()']];
        yield 'call in a view' => ['@foreach ($this->sermons() as $sermon)', ['$this->sermons()']];
        yield 'property read' => ['<?php $total = $this->sermons->total();', []];
        yield 'longer method name' => ['<?php $this->sermonsForYear();', []];
        yield 'comments' => ["<?php // \$this->sermons()\n/** \$this->sermons() */ {{-- \$this->sermons() --}}", []];
    }

    /** @return iterable<ReflectionClass<object>> */
    private function livewireComponents(): iterable
    {
        foreach ((new Finder)->files()->in(app_path('Livewire'))->name('*.php') as $file) {
            $class = 'App\\Livewire\\'.str_replace([DIRECTORY_SEPARATOR, '.php'], ['\\', ''], $file->getRelativePathname());

            if (class_exists($class) && is_subclass_of($class, Component::class)) {
                yield new ReflectionClass($class);
            }
        }
    }

    /**
     * @param  ReflectionClass<object>  $component
     * @return list<string>
     */
    private function computedNames(ReflectionClass $component): array
    {
        $names = [];

        foreach ($component->getMethods() as $method) {
            if ($method->getAttributes(Computed::class) !== []) {
                $names[] = $method->getName();
            }
        }

        return $names;
    }

    /**
     * The component's own file and those of our traits and parent classes it is built from.
     *
     * @param  ReflectionClass<object>  $component
     * @return list<string>
     */
    private function classFiles(ReflectionClass $component): array
    {
        $files = [];
        $classes = [$component->getName(), ...class_parents($component->getName()), ...class_uses_recursive($component->getName())];

        foreach ($classes as $class) {
            $file = (string) (new ReflectionClass($class))->getFileName();

            if (str_starts_with($file, app_path())) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * The views the class files render, and every partial those views include.
     *
     * @param  list<string>  $classFiles
     * @return list<string>
     */
    private function viewFiles(array $classFiles): array
    {
        $found = [];
        $unread = $classFiles;

        while ($unread !== []) {
            $source = (string) file_get_contents(array_pop($unread));
            preg_match_all('/(?:\bview|@include\w*)\(\s*(?:[^\'"()]+,\s*)?[\'"]([\w.\-]+)[\'"]/', $source, $matches);

            foreach ($matches[1] as $view) {
                $file = resource_path('views/'.str_replace('.', '/', $view).'.blade.php');

                if (is_file($file) && ! in_array($file, $found, true)) {
                    $found[] = $file;
                    $unread[] = $file;
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $computed
     * @return list<string>
     */
    private function methodCalls(string $source, array $computed): array
    {
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
        $code = '';

        foreach (PhpToken::tokenize($source) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text;
        }

        preg_match_all('/\$this\s*->\s*(?:'.implode('|', $computed).')\s*\(\s*\)?/i', $code, $matches);

        return $matches[0];
    }
}
