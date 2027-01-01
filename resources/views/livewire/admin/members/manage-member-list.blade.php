<x-admin.page
    title="Members' list"
    description="The email addresses that open the members' area. Only admins can see this."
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

    <x-card heading="On the list: {{ $entries->count() }}">
        <form wire:submit="addEmail" class="mb-6 flex flex-wrap items-end gap-3">
            <div class="min-w-64 flex-1">
                <x-input label="Add one address" type="email" wire:model="newEmail" required
                    hint="For a member who isn't on the contact list, or who uses a second address. Updates from the contact list leave it alone." />
            </div>
            <x-form-button variant="outline" icon="plus" wire:target="addEmail">Add</x-form-button>
        </form>

        @if($entries->isEmpty())
            <p class="text-sm text-gray-700">The list is empty.</p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            @foreach(['Address', 'Account', 'Added from'] as $header)
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">{{ $header }}</th>
                            @endforeach
                            <th scope="col" class="px-4 py-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 bg-white">
                        @foreach($entries as $entry)
                            @php($account = $accounts->get($entry->email))
                            <tr wire:key="entry-{{ $entry->id }}" class="hover:bg-gray-50">
                                <td class="break-all px-4 py-3 text-sm">{{ $entry->email }}</td>
                                <td class="px-4 py-3 text-sm">
                                    @if(! $account)
                                        <span class="text-gray-500">No account yet</span>
                                    @else
                                        {{ $account->name }}{{ $account->email_verified_at ? '' : ' (address not confirmed)' }}
                                        @if($account->is_admin) <x-badge variant="teal" size="xs">Admin</x-badge> @endif
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-sm">{{ $entry->source === \App\Enums\MemberEmailSource::ContactList ? 'Contact list' : 'Approved by an admin' }}</td>
                                <td class="px-4 py-3 text-right">
                                    @if($entry->email !== auth()->user()->email)
                                        <x-form-button type="button" variant="ghost" size="xs" icon="trash" class="text-red-600"
                                            wire:click="removeEmail({{ $entry->id }})"
                                            wire:confirm="Remove {{ $entry->email }}?{{ $account ? ' '.$account->name.' will lose access'.($account->is_admin ? ' and stop being an admin' : '').'.' : '' }}"
                                            aria-label="Remove {{ $entry->email }}" />
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>
</x-admin.page>
