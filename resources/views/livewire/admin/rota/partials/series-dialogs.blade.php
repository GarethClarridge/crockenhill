{{-- The series being planned from a service, or the one being looked at. --}}
@if($planningPlan)
    <livewire:admin.rota.plan-series :plan="$planningPlan" :material="$planningMaterial" :key="'plan-series-'.$planningPlan->id.'-'.$planningMaterial" />
@endif
@if($openSeries)
    @include('livewire.admin.rota.partials.series')
@endif
