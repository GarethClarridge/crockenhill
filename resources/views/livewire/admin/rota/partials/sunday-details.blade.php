<p>@include('livewire.admin.rota.partials.sunday-link', ['label' => $sunday->date->format('j F Y')])</p>
@include('livewire.admin.rota.partials.date-label')
@if($sunday->notes)
    <p class="text-sm text-gray-700">{{ $sunday->notes }}</p>
@endif
@include('livewire.admin.rota.partials.note-button')
@if($sunday->latestChange)
    <p class="text-xs text-gray-600">{{ $sunday->latestChange->byline() }}</p>
@endif
