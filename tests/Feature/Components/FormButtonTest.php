<?php

declare(strict_types=1);

namespace Tests\Feature\Components;

use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Livewire disables an element with an untargeted `wire:loading.attr` during every request its
 * component makes, page refreshes included, and a press on a disabled button is lost (#1455).
 */
class FormButtonTest extends TestCase
{
    #[Test]
    #[DataProvider('buttonsWithoutALivewireAction')]
    public function a_button_without_a_livewire_action_ignores_livewire_requests(string $template): void
    {
        $rendered = Blade::render($template);

        $this->assertStringNotContainsString('wire:loading', $rendered);
        $this->assertStringNotContainsString('Loading...', $rendered);
        $this->assertStringContainsString('Replay', $rendered);
    }

    /** @return array<string, array{string}> */
    public static function buttonsWithoutALivewireAction(): array
    {
        return [
            'Alpine only' => ['<x-form-button type="button" x-on:click="replay()">Replay</x-form-button>'],
            'Alpine only, with an icon and loading label' => ['<x-form-button type="button" icon="play" loading-label="Wait" @click="replay()">Replay</x-form-button>'],
            'Alpine reading a Livewire property' => ['<x-form-button type="button" x-on:click="playTyped($wire.times[0].start)">Replay</x-form-button>'],
        ];
    }

    #[Test]
    #[DataProvider('buttonsWithALivewireAction')]
    public function a_button_with_a_livewire_action_is_disabled_only_while_that_action_runs(string $template, string $target): void
    {
        $rendered = Blade::render($template);

        $this->assertMatchesRegularExpression('/<button[^>]* wire:loading\.attr="disabled"[^>]* wire:target="'.preg_quote($target, '/').'"/', $rendered);
        $this->assertStringContainsString('Loading...', $rendered);
    }

    /** @return array<string, array{string, string}> */
    public static function buttonsWithALivewireAction(): array
    {
        return [
            'wire:click' => ['<x-form-button type="button" wire:click="save">Save</x-form-button>', 'save'],
            'wire:click with arguments' => ['<x-form-button type="button" wire:click="remove(3)">Remove</x-form-button>', 'remove(3)'],
            'wire:click with modifiers' => ['<x-form-button type="button" wire:click.stop.prevent="save">Save</x-form-button>', 'save'],
            'explicit wire:target' => ['<x-form-button type="button" x-on:click="$wire.set(\'time\', now)" wire:target="time">Use this time</x-form-button>', 'time'],
        ];
    }

    /**
     * The component cannot see which form it submits, or which action an Alpine handler calls, so
     * these still wait for any request rather than risk a double submit.
     */
    #[Test]
    #[DataProvider('buttonsWithAnUnnamedAction')]
    public function a_button_whose_action_cannot_be_named_is_disabled_during_any_request(string $template): void
    {
        $rendered = Blade::render($template);

        $this->assertMatchesRegularExpression('/<button[^>]* wire:loading\.attr="disabled"/', $rendered);
        $this->assertStringNotContainsString('wire:target', $rendered);
        $this->assertStringContainsString('Loading...', $rendered);
    }

    /** @return array<string, array{string}> */
    public static function buttonsWithAnUnnamedAction(): array
    {
        return [
            'submit by default' => ['<form wire:submit="save"><x-form-button>Save</x-form-button></form>'],
            'submit with an Alpine handler' => ['<form wire:submit="save"><x-form-button type="submit" x-on:click="tidy()">Save</x-form-button></form>'],
            'Alpine calling a Livewire action' => ['<x-form-button type="button" x-on:click="$wire.publish()">Publish</x-form-button>'],
            'Alpine calling a Livewire action another way' => ['<x-form-button type="button" x-on:click="$wire?.[\'publish\']()">Publish</x-form-button>'],
            'Alpine calling a Livewire magic action' => ['<x-form-button type="button" x-on:click="$wire.$set(\'time\', now)">Use this time</x-form-button>'],
        ];
    }
}
