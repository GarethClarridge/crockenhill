{{-- Who is down for a role, and whether somebody else is needed. --}}
@if($plan->planned($role))
    <span>{{ $plan->planned($role) }}</span>
@elseif(! $plan->needsCover($role) && (($showBlank ?? false) || in_array($role, [\App\Enums\RotaRole::Leader, \App\Enums\RotaRole::Preacher], true)))
    <span class="text-gray-500" aria-label="Nobody yet">—</span>
@endif
@if($plan->needsCover($role))
    <x-badge variant="amber" size="xs">Needs cover</x-badge>
@endif
