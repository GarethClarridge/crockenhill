@use('App\Enums\RotaRole')
{{-- What is filled in for a service, in its rough order. A blank slot is left out, unless every service must have it.
    One switched off for the morning is said only where there is room, not in the table. --}}
@foreach(array_udiff(RotaRole::cases(), RotaRole::communion(), fn ($a, $b) => $a->value <=> $b->value) as $role)
    @if($role === RotaRole::Reader)
        @include('livewire.admin.rota.partials.detail', ['label' => 'Prayer topics', 'value' => $plan->prayer_topics])
    @endif
    @if($plan->omits($role) && ($showOmitted ?? false))
        @include('livewire.admin.rota.partials.detail', ['label' => $role->label(), 'value' => 'None this morning'])
    @endif
    @if(! in_array($role, $without, true) && ($plan->planned($role) || $plan->needsCover($role) || in_array($role, RotaRole::required(), true) || (($showUsual ?? false) && $plan->duty($role)->isInherited())))
        <div>
            <dt class="inline text-gray-600">{{ $role->label() }}</dt>
            <dd class="inline">@include('livewire.admin.rota.partials.role')</dd>
        </div>
    @endif
@endforeach
@include('livewire.admin.rota.partials.detail', ['label' => 'Sermon', 'value' => $plan->sermon()])
@include('livewire.admin.rota.partials.detail', ['label' => 'Passage', 'value' => $plan->passage])
@if($plan->communion)
    <div>
        <dt class="inline text-gray-600">Communion</dt>
        <dd class="inline [&>p]:inline [&>p]:pr-1">@include('livewire.admin.rota.partials.communion')</dd>
    </div>
@endif
