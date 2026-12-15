<section class="space-y-3 rounded-lg border border-gray-200 bg-white p-4" aria-labelledby="ensemble-review-{{ $run->id }}" data-ensemble-summary>
    <h3 id="ensemble-review-{{ $run->id }}" class="font-display text-xl text-gray-900">Your answers</h3>

    @if($panel['awaiting_recut'])
        <div class="space-y-2 rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-900" role="status" data-ensemble-awaiting-recut>
            <p class="font-medium">
                @if($panel['questions'] === [])
                    Every question is answered. This run stays held until it is re-cut with the answers applied.
                @else
                    The answers so far are recorded. This run stays held until the rest are answered and it is re-cut with them applied.
                @endif
            </p>
            <details>
                <summary class="min-h-11 cursor-pointer text-cbc-teal-dark underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">For the maintainer: how to re-cut</summary>
                <p class="text-xs">Check the plan and the source recording first, then apply the answers and re-cut:</p>
                <pre class="mt-1 overflow-x-auto whitespace-pre-wrap break-all rounded bg-white p-2 font-mono text-xs text-gray-800">vendor/bin/sail artisan sermons:re-extract {{ $panel['processing_id'] }} --apply-answers --dry-run
vendor/bin/sail artisan sermons:re-extract {{ $panel['processing_id'] }} --apply-answers</pre>
            </details>
        </div>
    @endif

    @if($panel['recorded'] !== [])
        <details class="text-sm" @if($panel['questions'] !== [] || $panel['awaiting_recut'] || $ensembleAnsweredRunId === $run->id) open @endif>
            <summary class="min-h-11 cursor-pointer font-medium text-gray-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">Recorded answers ({{ count($panel['recorded']) }})</summary>
            <ul class="space-y-1" data-ensemble-recorded>
                @foreach($panel['recorded'] as $answer)
                    <li class="rounded border border-gray-200 bg-white px-3 py-2">
                        {{ $answer['text'] }}
                        @if($answer['answered_at'])
                            <span class="text-xs text-gray-500">· answered {{ \Illuminate\Support\Carbon::parse($answer['answered_at'])->format('j M Y H:i') }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    <details class="text-xs text-gray-600">
        <summary class="min-h-11 cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">Processing details</summary>
        <p>{{ count($panel['questions']) }} open · {{ $panel['deferred_count'] }} marked not sure · {{ $panel['stale_count'] }} stale answers · {{ $panel['applied_count'] }} applied answers</p>
    </details>
</section>
