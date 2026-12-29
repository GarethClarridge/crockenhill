{{-- The last words of a talk and the time it should finish: expects $section, $boundaryEvidence and
     $followingSections. A talk never prepared has no ending to show yet. --}}
@php
    $talkEnding = is_array($boundaryEvidence) ? $this->talkEndingFor($section) : null;
@endphp
<div class="mt-3 space-y-3" data-talk-ending="{{ $section->id }}">
    @if($talkEnding !== null)
        <h3 class="font-semibold">{{ $talkEnding['recorded'] ? 'How this clip ends' : 'Words near the proposed ending' }}</h3>
        @unless($talkEnding['recorded'])
            <p class="text-sm text-gray-600">We can’t match these words to a clip, so check the ending by listening.</p>
        @endunless
        <blockquote class="space-y-1 break-words border-l-2 border-gray-300 pl-3">
            @foreach($talkEnding['lines'] as $line)
                <p>
                    {{ $line['text'] }}
                    @if($line['crosses'])
                        <span class="block text-sm text-amber-800">{{ $talkEnding['recorded']
                            ? 'The clip cuts across this line, so you may hear only part of it.'
                            : 'The proposed cut falls within this line.' }}</span>
                    @endif
                </p>
            @endforeach
        </blockquote>
    @endif
    @if(!empty($followingSections[0]['title']))
        <p>Next in the service · {{ $followingSections[0]['title'] }}</p>
    @endif
    <x-input label="Where should the talk finish?"
            wire:model="sectionEdits.{{ $section->id }}.end_time"
            hint="Use minutes:seconds from the service recording. Shortening the clip creates a new version for you to check before publication." />
</div>
