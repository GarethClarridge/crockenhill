<x-button :link="route('admin.rota.plan-service', $plan)" variant="ghost" size="xs" inline class="min-h-11 underline lg:min-h-6">
    <span>Plan<span class="sr-only"> the {{ $plan->service->value }} service on {{ $sunday->date->format('j F Y') }}</span></span>
</x-button>
