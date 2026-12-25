<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Preachers;

use App\Livewire\Traits\WithAdminSave;
use App\Livewire\Traits\WithNotifications;
use App\Models\Preacher;
use App\Models\PreacherAlias;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Component;

class EditPreacher extends Component
{
    use WithAdminSave, WithNotifications;

    public Preacher $preacher;

    public string $name = '';

    public string $slug = '';

    public ?string $bio = null;

    public bool $isActive = true;

    public string $newAlias = '';

    public function mount(Preacher $preacher): void
    {
        $this->preacher = $preacher;
        $this->name = $preacher->name;
        $this->slug = $preacher->slug;
        $this->bio = $preacher->bio;
        $this->isActive = $preacher->is_active;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $modelRules = Preacher::validationRules($this->preacher);

        return [
            'name' => $modelRules['name'],
            'slug' => $modelRules['slug'],
            'bio' => $modelRules['bio'],
            'isActive' => 'boolean',
            'newAlias' => 'nullable|string|max:255',
        ];
    }

    public function updatedName(): void
    {
        $this->slug = Str::slug($this->name);
    }

    /**
     * Update the specified preacher in storage.
     *
     * Security: Log data is sanitized to prevent log injection from user-controlled metadata.
     */
    public function save(): void
    {
        $this->authorizeAdmin();

        $validated = $this->validate();

        $this->adminSave(
            save: function () use ($validated): array {
                $this->preacher->update([
                    'name' => $validated['name'],
                    'slug' => $validated['slug'],
                    'bio' => $validated['bio'],
                    'is_active' => $validated['isActive'],
                ]);

                $fresh = $this->preacher->fresh();

                return [
                    'preacher_id' => $this->preacher->id,
                    'name' => $this->sanitizeForLog($fresh instanceof Preacher ? (string) $fresh->name : (string) $this->preacher->name),
                    'slug' => $this->sanitizeForLog($fresh instanceof Preacher ? (string) $fresh->slug : (string) $this->preacher->slug),
                ];
            },
            logAction: 'Preacher updated by admin',
        );

        $this->success('Preacher updated');
    }

    public function addAlias(): void
    {

        $this->authorizeAdmin();

        $this->newAlias = strtolower(trim($this->newAlias));

        $this->validate([
            'newAlias' => PreacherAlias::validationRules()['alias'],
        ], [
            'newAlias.unique' => 'This alias already exists.',
        ]);

        PreacherAlias::query()->create([
            'alias' => $this->newAlias,
            'preacher_id' => $this->preacher->id,
        ]);

        $this->newAlias = '';
        $this->preacher->refresh();
    }

    /**
     * Remove an alias from the preacher.
     *
     * Security: Log data is sanitized to prevent log injection from user-controlled metadata.
     */
    public function removeAlias(int $aliasId): void
    {
        $this->adminSave(
            save: function () use ($aliasId): array {
                $alias = PreacherAlias::query()->where('id', $aliasId)
                    ->where('preacher_id', $this->preacher->id)
                    ->first();

                if ($alias) {
                    $alias->delete();

                    return [
                        'preacher_id' => $this->preacher->id,
                        'preacher_name' => $this->sanitizeForLog((string) $this->preacher->name),
                        'alias_id' => $alias->id,
                        'alias' => $this->sanitizeForLog((string) $alias->alias),
                    ];
                }

                return ['preacher_id' => $this->preacher->id];
            },
            logAction: 'Preacher alias removed by admin',
        );

        $this->preacher->refresh();
    }

    public function render(): View
    {
        return view('livewire.admin.preachers.preacher-form', [
            'title' => 'Edit Preacher',
            'aliases' => $this->preacher->aliases,
        ])->layout('layouts.admin', ['title' => 'Edit: '.$this->preacher->name, 'heading' => 'Edit Preacher']);
    }
}
