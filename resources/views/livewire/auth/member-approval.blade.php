<div class="mx-auto mt-8 w-full max-w-md">
    <div class="rounded-md border border-gray-200 bg-white p-8 shadow">
        @if($hasAsked)
            <x-alert type="success" title="We've passed on your request">
                Somebody from the church will check it. Once it's approved, log in to use the members' area.
            </x-alert>
        @else
            <p class="mb-4">
                You're logged in as <strong class="break-all">{{ $email }}</strong>, but this account can't use the
                members' area yet.
            </p>
            <p class="mb-4">
                The members' area is for members of {{ config('church.name') }}. If you're a member and the church has a
                different email address for you, you can ask us to approve this one.
            </p>
            <x-form-button type="button" variant="primary" class="w-full py-3" wire:click="ask">
                Ask to be approved
            </x-form-button>
            <p class="mt-4 text-sm text-gray-600">
                Not a member? You don't need an account to <a href="{{ route('sermons.index') }}" wire:navigate class="text-cbc-teal-dark underline">listen to sermons</a>
                or <a href="/church/find-us" wire:navigate class="text-cbc-teal-dark underline">visit us</a>.
            </p>
        @endif
        <form method="POST" action="{{ route('logout') }}" class="mt-6">
            @csrf
            <x-form-button variant="outline" class="w-full">Log out</x-form-button>
        </form>
    </div>
</div>
