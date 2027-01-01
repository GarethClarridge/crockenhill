{{-- Who is doing what at communion, or that it is planned with nobody down yet. --}}
@php($roles = array_filter(\App\Enums\RotaRole::communion(), fn ($role) => $plan->planned($role) || $plan->needsCover($role) || (($showUsual ?? false) && $plan->duty($role)->isInherited())))
@forelse($roles as $role)
    <p><span class="text-gray-600">{{ ['communion_leader' => 'Leading', 'communion_prayer' => 'Praying', 'communion_distribution' => 'Distributing'][$role->value] }}:</span>
        @include('livewire.admin.rota.partials.role')</p>
@empty
    Yes
@endforelse
