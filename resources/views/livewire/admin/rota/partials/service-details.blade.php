@use('App\Enums\RotaRole')
{{-- What is filled in for a service, in its rough order. A blank slot is left out, unless every service must have it. --}}
@foreach(RotaRole::at($plan->service, communion: false) as $role)
    @if($role === RotaRole::Reader)
        @include('livewire.admin.rota.partials.detail', ['label' => 'Prayer topics', 'value' => $plan->prayer_topics])
    @endif
    @if(! in_array($role, $without, true) && ($plan->planned($role) || $plan->needsCover($role) || in_array($role, [RotaRole::Leader, RotaRole::Preacher], true)))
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
