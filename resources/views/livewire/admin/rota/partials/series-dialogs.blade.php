{{-- The series being planned from a service, moved, or looked at. --}}
@if($planningPlan)
    <livewire:admin.rota.plan-series :plan="$planningPlan" :material="$planningMaterial" :key="'plan-series-'.$planningPlan->id.'-'.$planningMaterial" />
@endif
@if($openSeries)
    @include('livewire.admin.rota.partials.series')
@endif
@if($pendingEdit)
    <livewire:admin.rota.move-series :plan-id="$pendingEdit['planId']" :version="$pendingEdit['version']" :edit="$pendingEdit['edit']" :key="'move-series-'.md5(json_encode($pendingEdit))" />
@elseif($datingSeriesId)
    <livewire:admin.rota.move-series :series-id="$datingSeriesId" :key="'date-series-'.$datingSeriesId" />
@elseif($undoingId)
    <livewire:admin.rota.undo-move :operation="$undoingId" :key="'undo-move-'.$undoingId" />
@endif
