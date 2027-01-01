<x-admin.form-shell :title="$title" save-action="save">
    <x-slot:actions>
        <x-button link="{{ route('admin.preachers.index') }}" variant="outline" inline>
            Cancel
        </x-button>
        <x-form-button variant="primary" wire:click="save" icon="check" loading-label="Saving preacher...">
            Save preacher
        </x-form-button>
    </x-slot:actions>

    <x-card heading="Preacher details">
        <div class="space-y-4">
            <x-input label="Name" wire:model.live.debounce="name" required maxlength="255" autofocus />

            <div class="flex items-start gap-2">
                <div class="flex-1">
                    <x-input label="Slug" wire:model="slug" required maxlength="255"
                        hint="URL-friendly identifier (auto-generated from name)" />
                </div>
                <x-clipboard-button js-content="$wire.slug" hideLabel label="Copy Slug" title="Copy slug to clipboard" class="mt-7" />
            </div>

            <x-textarea label="Bio" wire:model="bio" rows="4" autogrow
                placeholder="Brief biography..." />
        </div>
    </x-card>

    @if(isset($aliases))
        <x-card heading="Aliases">
            <div class="space-y-4">
                <p class="text-sm text-gray-600">Aliases are used to automatically match sermon preacher names to this preacher record.</p>

                @if($aliases->isNotEmpty())
                    <ul class="space-y-2">
                        @foreach($aliases as $alias)
                            <li class="flex items-center justify-between py-2 border-b border-gray-100">
                                <span class="text-sm font-mono text-gray-700">{{ $alias->alias }}</span>
                                <x-form-button variant="ghost" size="xs" icon="trash" class="text-red-600"
                                    wire:click="removeAlias({{ $alias->id }})"
                                    wire:confirm="Remove alias '{{ $alias->alias }}'?"
                                    aria-label="Remove alias: {{ $alias->alias }}" />
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="text-sm text-gray-400">No aliases yet.</p>
                @endif

                <div class="flex gap-2 pt-2">
                    <x-input wire:model="newAlias" placeholder="New alias (lowercase)" class="flex-1" maxlength="255" />
                    <x-form-button variant="outline" wire:click="addAlias" icon="plus">
                        Add
                    </x-form-button>
                </div>
            </div>
        </x-card>
    @endif

    <x-slot:sidebar>
        <x-card heading="Status">
            <div class="space-y-4">
                <x-toggle label="Active" wire:model="isActive"
                    hint="Inactive preachers are hidden from public pages" />
            </div>
        </x-card>
    </x-slot:sidebar>
</x-admin.form-shell>
