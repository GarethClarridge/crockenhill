@php
    $addressLines = [
        config('church.name'),
        config('church.address.street'),
        config('church.address.locality'),
        config('church.address.region').' '.config('church.address.postal_code'),
    ];
@endphp

<div class="mt-6 text-center">
    <address class="not-italic text-lg text-gray-800">
        @foreach ($addressLines as $line)
            {{ $line }}<br>
        @endforeach
    </address>

    <div class="mt-4">
        <x-button
            link="https://www.google.com/maps/dir/?api=1&destination={{ urlencode(implode(', ', $addressLines)) }}"
            variant="feature"
            size="card"
            icon="map-pin"
            :navigate="false"
            inline
        >
            Get directions
        </x-button>
    </div>
</div>
