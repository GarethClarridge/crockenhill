{{-- With only the gaps shown: what the list leaves out, so that a short list is never mistaken for a full rota. --}}
@if($coverage->missing > 0)
    <x-alert type="info" class="mb-3">
        <p>{{ trans_choice("{1} 1 coming service in :year is not on the rota yet, so nobody is down for it.|[2,*] :count coming services in :year are not on the rota yet, so nobody is down for them.", $coverage->missing, ['year' => $year]) }}</p>
    </x-alert>
@endif
@if($coverage->isCovered())
    <x-empty-state :title="'No gaps in '.$year" description="Every coming service at Crockenhill has a leader and a preacher, and nobody needs cover." />
@elseif($coverage->held === 0)
    <x-empty-state
        :title="'No coming services to check in '.$year"
        description="The services on the rota have passed, or are marked “No service at Crockenhill”."
    />
@elseif($coverage->withGaps === 0)
    <x-empty-state title="No gaps in the services added so far" description="Each one held at Crockenhill has a leader and a preacher, and nobody needs cover." />
@endif
