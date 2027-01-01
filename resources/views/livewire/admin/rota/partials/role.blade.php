{{-- Who is down for a role, and whether somebody else is needed. Who does it as usual is said only where there is room. --}}
@if($plan->planned($role))
    <span>{{ $plan->planned($role) }}</span>
@elseif(($showUsual ?? false) && $plan->duty($role)->isInherited())
    <span>{{ $plan->duty($role)->label() }}</span>
@elseif(! $plan->needsCover($role) && in_array($role, \App\Enums\RotaRole::required(), true))
    <span class="text-gray-500" aria-label="Nobody yet">—</span>
@endif
@if($plan->needsCover($role))
    <x-badge variant="amber" size="xs">Needs cover</x-badge>
@endif
