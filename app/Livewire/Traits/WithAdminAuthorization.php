<?php

declare(strict_types=1);

namespace App\Livewire\Traits;

/**
 * Admin authorization safety net for routed Livewire components.
 *
 * Routed admin Livewire components live behind the `auth`, `verified`, `admin`
 * middleware group when the page loads, and `AppServiceProvider` has Livewire
 * repeat it when the open page calls an action. This trait is a deliberate
 * second check that does not depend on either: every admin Livewire component
 * MUST use this trait, and every action that changes something MUST call
 * `$this->authorizeAdmin()` as its first statement, before it validates or
 * returns early. Calls in `mount()` are optional because route middleware
 * already covers the initial render.
 *
 * An action changes something when it writes to the database or a file,
 * deletes, queues a job, sends a message or calls an outside service. One that
 * only alters the open page (filters, an unsaved row, a pending choice) does
 * not need the check.
 *
 * `tests/Integration/Livewire/Traits/AdminLivewireComponentsUseTraitTest.php`
 * records which kind every action is, and pins this contract.
 */
trait WithAdminAuthorization
{
    protected function authorizeAdmin(): void
    {
        $user = auth()->user();

        abort_unless(
            $user?->canAccessAdmin() === true,
            403,
            'Unauthorized',
        );
    }

    /**
     * Livewire calls this before each action the browser asks for, and needs it public. Its own
     * upload actions write and delete temporary files, and have no body of ours to hold the check.
     */
    public function callWithAdminAuthorization(string $methodName): void
    {
        if (in_array($methodName, ['_startUpload', '_finishUpload', '_removeUpload'], true)) {
            $this->authorizeAdmin();
        }
    }
}
