<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Users;

use App\Actions\UpdateMemberList;
use App\Livewire\Traits\WithAdminSave;
use App\Livewire\Traits\WithNotifications;
use App\Models\User;
use App\Services\Members\MemberAccess;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Livewire\Component;

class EditUser extends Component
{
    use WithAdminSave, WithNotifications;

    public User $user;

    public string $name = '';

    public string $email = '';

    public string $password = '';

    public string $passwordConfirmation = '';

    public bool $isAdmin = false;

    public bool $changePassword = false;

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $rules = array_merge(
            User::validationRules($this->user),
            [
                'isAdmin' => 'boolean',
            ]
        );

        if ($this->changePassword) {
            $rules['password'] = [
                'required',
                'string',
                'max:100', // Defense in Depth against DoS
                'same:passwordConfirmation',
                Password::defaults(),
            ];
            $rules['passwordConfirmation'] = 'required';
        }

        return $rules;
    }

    public function mount(User $user): void
    {
        $this->user = $user;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->isAdmin = app(MemberAccess::class)->isOrWillBeAdmin($user);
    }

    /**
     * Update the specified user in storage.
     *
     * Security: Log data is sanitized to prevent log injection from user-controlled metadata.
     */
    public function save(): void
    {
        $this->authorizeAdmin();

        if ($this->user->id === auth()->id() && ! $this->isAdmin) {
            $this->error('Cannot remove your own admin status');

            return;
        }

        $validated = $this->validate();
        $changePassword = $this->changePassword;

        if ($validated['isAdmin'] && ! app(MemberAccess::class)->mayBeAdmin($validated['email'])) {
            $this->addError('isAdmin', 'Only somebody on the members\' list can be an admin. Add their address there first.');

            return;
        }

        $emailChanged = $this->user->email !== $validated['email'];

        $this->adminSave(
            save: function () use ($validated, $changePassword): array {
                $oldEmail = $this->user->email;
                $oldIsAdmin = app(MemberAccess::class)->isOrWillBeAdmin($this->user);
                $newIsAdmin = (bool) $validated['isAdmin'];

                $this->user->name = $validated['name'];
                $this->user->email = $validated['email'];

                // Set sensitive attributes via explicit assignment to bypass mass-assignment protection
                $this->user->is_admin = $newIsAdmin;

                if ($changePassword) {
                    $this->user->password = Hash::make($validated['password']);
                }

                $this->user->save();

                // What the form says now replaces any decision still waiting on the members' list.
                $updateMemberList = app(UpdateMemberList::class);
                $updateMemberList->setAdmin($this->user->email, $newIsAdmin);

                if ($oldEmail !== $this->user->email) {
                    $updateMemberList->setAdmin($oldEmail, false);
                }

                if ($oldIsAdmin === $newIsAdmin) {
                    return ['target_user_id' => $this->user->id];
                }

                return [
                    'target_user_id' => $this->user->id,
                    'target_user_email' => $this->sanitizeForLog($this->user->email),
                    'old_is_admin' => $oldIsAdmin,
                    'new_is_admin' => $newIsAdmin,
                ];
            },
            logAction: 'User admin status changed via edit form',
        );

        if ($changePassword && $this->user->is(auth()->user())) {
            // Keeps this session open: a new password ends every session that still holds the old one.
            auth()->setUser($this->user);
        }

        if ($emailChanged) {
            $this->user->sendEmailVerificationNotification();
        }

        $this->success($emailChanged ? 'User updated. They must confirm the new address before they can use the members\' area.' : 'User updated');
        $this->changePassword = false;
        $this->password = '';
        $this->passwordConfirmation = '';
    }

    public function render(): View
    {
        return view('livewire.admin.users.user-form', [
            'title' => 'Edit User',
            'isEditing' => true,
        ])->layout('layouts.admin', ['title' => 'Edit: '.$this->user->name, 'heading' => 'Edit User']);
    }
}
