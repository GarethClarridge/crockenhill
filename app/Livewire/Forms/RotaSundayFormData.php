<?php

declare(strict_types=1);

namespace App\Livewire\Forms;

use App\Models\RotaSunday;
use Livewire\Form;

class RotaSundayFormData extends Form
{
    public ?string $notes = null;

    public function setSunday(RotaSunday $sunday): void
    {
        $this->fill([
            'notes' => $sunday->notes,
        ]);
    }

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string|null> */
    public function validatedAttributes(): array
    {
        $this->validate();

        return [
            'notes' => trim((string) $this->notes) ?: null,
        ];
    }
}
