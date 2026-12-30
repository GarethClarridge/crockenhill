{{-- A role's name, and whether somebody else is needed. --}}
@if($name)
    <span>{{ $name }}</span>
@elseif(! $plan->needsCover($role) && in_array($role, [\App\Enums\RotaRole::Leader, \App\Enums\RotaRole::Preacher], true))
    <span class="text-gray-500" aria-label="Nobody yet">—</span>
@endif
@if($plan->needsCover($role))
    <x-badge variant="amber" size="xs">Needs cover</x-badge>
@endif
