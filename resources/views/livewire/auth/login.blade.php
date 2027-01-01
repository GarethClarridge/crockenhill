<form wire:submit.prevent="login" class="w-full max-w-md mx-auto mt-8">
    <div class="bg-white p-8 rounded-md shadow border border-gray-200">
        <x-alert type="info" title="This is for church members" class="mb-6">
            <p class="mt-2">Visiting, or listening online? You don't need an account. <a href="/church/find-us" wire:navigate class="underline">Visit us</a> or <a href="{{ route('sermons.index') }}" wire:navigate class="underline">listen to sermons</a>.</p>
        </x-alert>

        @if ($error)
            <x-alert type="error" class="mb-4">{{ $error }}</x-alert>
        @endif

        <div class="space-y-4">
            <x-input
                label="Email"
                type="email"
                id="email"
                wire:model="email"
                icon="envelope"
                required
                autofocus
            />

            <x-input
                label="Password"
                type="password"
                id="password"
                wire:model="password"
                icon="lock-closed"
                required
            />

            <x-checkbox label="Remember me" id="remember" wire:model="remember" />
        </div>

        <div class="mt-6">
            <x-form-button variant="primary" class="w-full text-xl py-3">
                Log in
            </x-form-button>
        </div>

        <div class="mt-6 space-y-2 text-center text-sm">
            <div>
                <a href="{{ route('password.request') }}" wire:navigate class="text-cbc-teal-dark hover:text-cbc-teal transition-colors">Forgot your password?</a>
            </div>
            <div>
                @if (config('church.members.list_required'))
                    <a href="{{ route('register') }}" wire:navigate class="text-cbc-teal-dark hover:text-cbc-teal transition-colors">A church member without an account? Sign up</a>
                @else
                    A church member without an account? Email <a href="mailto:{{ config('church.email_admin') }}" class="text-cbc-teal-dark hover:text-cbc-teal transition-colors">{{ config('church.email_admin') }}</a>
                @endif
            </div>
        </div>
    </div>
</form>
