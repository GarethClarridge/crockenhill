<x-admin.page
    title="Members and accounts"
    description="Who can use the members' area, and who is an admin. Only admins can see this."
    :show-heading="false"
>
    @if($listIsRequired)
        <x-alert type="success" title="The members' list is in use">
            Only people who have confirmed an address on this list can use the members' area.
        </x-alert>
    @else
        <x-alert type="warning" title="The members' list is not in use yet">
            Anyone who signs up and confirms an email address can still use the members' area. Fill in the list and
            check who would lose access below, then turn it on with <code>MEMBERS_LIST_REQUIRED=true</code> on the server.
        </x-alert>
    @endif

    @if($ownAddressMissing)
        <x-alert type="error" title="Your own address is not on the list">
            Approve it below before the list is turned on, or you will be locked out.
        </x-alert>
    @endif

    <x-card :heading="$listIsRequired ? 'Accounts waiting for approval' : 'Accounts that would lose access'">
        <p class="mb-4 text-sm text-gray-600">
            These accounts have confirmed an address that is not on the list. Approve only church members, and accounts
            the church itself uses. {{ trans_choice('{0} |{1} One other account has not confirmed its address.|[2,*] :count other accounts have not confirmed their address.', $unconfirmedCount) }}
        </p>

        @if($unlisted->isEmpty())
            <p class="text-sm text-gray-700">There are none.</p>
        @else
            <ul class="divide-y divide-gray-200">
                @foreach($unlisted as $account)
                    <li wire:key="account-{{ $account->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div class="min-w-0">
                            <p class="font-medium">{{ $account->name }}</p>
                            <p class="break-all text-sm text-gray-600">{{ $account->email }}</p>
                            <div class="mt-1 flex flex-wrap gap-2">
                                @if($account->member_approval_requested_at)
                                    <x-badge variant="amber">Asked on {{ $account->member_approval_requested_at->format('j F Y') }}</x-badge>
                                @endif
                                @if($account->is_admin)
                                    <x-badge variant="teal">Admin</x-badge>
                                @endif
                                @if($account->tokens_count > 0)
                                    <x-badge variant="info">Used by another program to upload</x-badge>
                                @endif
                            </div>
                        </div>
                        <x-form-button type="button" variant="primary" size="sm" icon="check" class="min-h-11"
                            wire:click="approveAccount({{ $account->id }})"
                            wire:confirm="Is {{ $account->name }} ({{ $account->email }}) a church member?{{ $account->is_admin ? ' This account is also an admin.' : '' }}">
                            Approve<span class="sr-only"> {{ $account->name }}</span>
                        </x-form-button>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>

    <x-card heading="Update from the contact list">
        <form wire:submit="checkChanges" class="space-y-4">
            <x-textarea label="Email addresses" wire:model.blur="pasted" rows="6" required
                hint="Copy only the email column from the members' contact list, and paste all of it. You can check the changes before anything is saved." />
            <x-form-button variant="outline" icon="magnifying-glass" wire:target="checkChanges">Check the changes</x-form-button>
        </form>

        @if($plan)
            <div class="mt-6 space-y-4 border-t border-gray-200 pt-6" role="region" aria-label="Changes to check">
                @if($plan->problem())
                    <x-alert type="error" title="This cannot be used">
                        {{ $plan->problem() }}
                        @if($plan->invalid)
                            <ul class="mt-2 list-disc pl-5">
                                @foreach(array_slice($plan->invalid, 0, 20) as $entry)
                                    <li class="break-all">{{ Str::limit($entry, 80) }}</li>
                                @endforeach
                            </ul>
                            @if(count($plan->invalid) > 20)
                                <p class="mt-1">And {{ count($plan->invalid) - 20 }} more.</p>
                            @endif
                        @endif
                    </x-alert>
                @else
                    @if($plan->shared)
                        <x-alert type="warning" title="These addresses are in the list more than once">
                            <p class="mb-3">A couple or family may share one. Anyone who can read that inbox could use the members' area. Tick the ones to add.</p>
                            <div class="space-y-2">
                                @foreach($plan->shared as $email)
                                    <x-checkbox :label="$email" id="shared-{{ $loop->index }}" value="{{ $email }}"
                                        wire:model.live="confirmedShared" wire:key="shared-{{ $email }}" />
                                @endforeach
                            </div>
                        </x-alert>
                    @endif

                    <div>
                        <h3 class="font-semibold">To add: {{ count($plan->added) }}</h3>
                        <ul class="mt-1 list-disc pl-5 text-sm">
                            @foreach($plan->added as $email)
                                <li class="break-all">{{ $email }}@if($accounts->has($email)) ({{ $accounts[$email]->name }} has an account) @endif</li>
                            @endforeach
                        </ul>
                    </div>

                    <div>
                        <h3 class="font-semibold">To remove: {{ count($plan->removed) }}</h3>
                        @if($plan->removed && $plan->looksIncomplete())
                            <x-alert type="error" title="Is this the whole list?" class="my-2">
                                It would remove {{ count($plan->removed) }} of the {{ $plan->currentCount }} addresses from the last copy.
                            </x-alert>
                        @endif
                        <ul class="mt-1 list-disc pl-5 text-sm">
                            @foreach($plan->removed as $email)
                                <li class="break-all">{{ $email }}@if($accounts->has($email)) ({{ $accounts[$email]->name }} will lose access{{ $accounts[$email]->is_admin ? ' and stop being an admin' : '' }}) @endif</li>
                            @endforeach
                        </ul>
                    </div>

                    @if($plan->adopted)
                        <p class="text-sm">
                            Already approved, and now on the contact list too: {{ implode(', ', $plan->adopted) }}.
                            If the contact list drops one later, this page will offer to remove it.
                        </p>
                    @endif

                    @if($plan->changesNothing())
                        <p class="text-sm font-medium">The members' list already matches.</p>
                    @else
                        @if($plan->removed)
                            <x-checkbox label="These people should lose access" wire:model="confirmRemovals" />
                        @endif
                        <x-form-button type="button" variant="primary" icon="check" wire:click="approveChanges">Save these changes</x-form-button>
                    @endif
                @endif
            </div>
        @endif
    </x-card>

    <x-card heading="Add somebody">
        <form wire:submit="addEmail" class="space-y-4">
            <x-input label="Email address" type="email" wire:model="newEmail" required
                hint="For a member who isn't on the contact list, or who uses a second address. Updates from the contact list leave it alone." />
            <x-checkbox label="Make them an admin" wire:model="newIsAdmin"
                hint="If they have no account yet, they become one when they have signed up and confirmed this address." />
            <x-form-button variant="outline" icon="plus" wire:target="addEmail">Add</x-form-button>
        </form>
    </x-card>

    <x-card heading="Everybody">
        <div class="mb-4 flex flex-wrap items-end gap-4">
            <x-input label="Search" type="search" wire:model.live.debounce="search" icon="magnifying-glass" class="w-64" />
            <x-select label="Show" placeholder="Everybody" wire:model.live="group" class="w-64"
                :options="collect(\App\Livewire\Admin\Members\ManageMemberList::GROUPS)->map(fn ($name, $id) => compact('id', 'name'))->values()->all()" />
        </div>

        <p class="mb-2 text-sm text-gray-600" aria-live="polite">{{ trans_choice('{0} Nobody matches.|{1} One person.|[2,*] :count people.', count($people)) }}</p>

        <ul class="divide-y divide-gray-200">
            @foreach($people as $person)
                @php(['email' => $email, 'account' => $account, 'entry' => $entry, 'isAdmin' => $isAdmin] = $person)
                @php($name = $account->name ?? $email)
                @php($isSelf = $email === auth()->user()->email)
                <li wire:key="person-{{ $email }}" class="py-3">
                    <p class="break-words font-medium">{{ $name }}</p>
                    @if($account)
                        <p class="break-all text-sm text-gray-600">{{ $email }}</p>
                    @endif
                    <div class="mt-1 flex flex-wrap gap-2">
                        @if($isAdmin)
                            <x-badge variant="teal">{{ $account?->email_verified_at ? 'Admin' : 'Admin once they confirm their address' }}</x-badge>
                        @endif
                        @if(! $account)
                            <x-badge>No account yet</x-badge>
                        @elseif(! $account->email_verified_at)
                            <x-badge variant="warning">Address not confirmed</x-badge>
                        @endif
                        @if(! $entry)
                            <x-badge variant="amber">Not on the members' list</x-badge>
                        @elseif($entry->source === \App\Enums\MemberEmailSource::Approved)
                            <x-badge>Added by an admin</x-badge>
                        @else
                            <x-badge>From the contact list</x-badge>
                        @endif
                    </div>

                    @if($account || ! $isSelf)
                        <details class="mt-1">
                            <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-medium text-cbc-teal-dark underline">Change<span class="sr-only"> {{ $name }}</span></summary>
                            <div class="flex flex-wrap gap-2 pt-1">
                                @if($account)
                                    <x-button link="{{ route('admin.users.edit', $account) }}" variant="outline" size="sm" icon="pencil" class="min-h-11" inline>Edit account</x-button>
                                @endif
                                @if(! $isSelf)
                                    @if($isAdmin || $entry || ! $listIsRequired)
                                        <x-form-button type="button" variant="outline" size="sm" :icon="$isAdmin ? 'shield-exclamation' : 'shield-check'" class="min-h-11"
                                            wire:click="setAdmin({{ Js::from($email) }}, {{ $isAdmin ? 'false' : 'true' }})"
                                            wire:confirm="{{ $isAdmin ? 'Stop '.$name.' being an admin?' : 'Make '.$name.' an admin? They will be able to change everything on the website.' }}">
                                            {{ $isAdmin ? 'Stop being an admin' : 'Make an admin' }}
                                        </x-form-button>
                                    @endif
                                    @if($entry)
                                        <x-form-button type="button" variant="outline" size="sm" icon="user-minus" class="min-h-11"
                                            wire:click="removeEmail({{ $entry->id }})"
                                            wire:confirm="Take {{ $email }} off the members' list?{{ $account ? ' '.$name.' will lose access'.($isAdmin ? ' and stop being an admin' : '').'.' : '' }}">
                                            Take off the members' list
                                        </x-form-button>
                                    @endif
                                    @if($account)
                                        <x-form-button type="button" variant="danger" size="sm" icon="trash" class="min-h-11"
                                            wire:click="deleteAccount({{ $account->id }})"
                                            wire:confirm="Delete the account of {{ $name }}?{{ $entry ? ' Their address stays on the members\' list, so they could sign up again.' : '' }}">
                                            Delete account
                                        </x-form-button>
                                    @endif
                                @endif
                            </div>
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>

        <div class="mt-4 border-t border-gray-200 pt-4">
            <x-button link="{{ route('admin.users.create') }}" variant="outline" size="sm" icon="plus" class="min-h-11" inline>Create an account for somebody</x-button>
        </div>
    </x-card>
</x-admin.page>
