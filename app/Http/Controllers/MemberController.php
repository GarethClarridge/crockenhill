<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Queries\AdminAttentionCounts;
use App\Services\Monitoring\Checks\UnfinishedRecordingsCheck;
use Illuminate\Contracts\View\View;
use Spatie\Health\Enums\Status;
use Spatie\Health\ResultStores\ResultStore;
use Spatie\Health\ResultStores\StoredCheckResults\StoredCheckResult;

class MemberController extends Controller
{
    public function __invoke(AdminAttentionCounts $attentionCounts, ResultStore $healthResults): View
    {
        $isAdmin = auth()->user()?->canAccessAdmin() === true;

        return view('members.home', [
            'heading' => 'Members',
            'reviewInboxCount' => $isAdmin ? $attentionCounts->total($attentionCounts->cached()) : 0,
            'approvalRequestCount' => $isAdmin ? User::query()->whereNotNull('member_approval_requested_at')->count() : 0,
            'websiteProblems' => $isAdmin ? $this->websiteProblems($healthResults) : [],
        ]);
    }

    /**
     * What the latest health check found wrong, so that a fault shows even when no email can be sent.
     * Warnings stay on /health, except stopped recordings: those need somebody to act, and are emailed once.
     *
     * @return list<string>
     */
    private function websiteProblems(ResultStore $healthResults): array
    {
        $problems = collect($healthResults->latestResults()->storedCheckResults ?? [])
            ->filter(fn (StoredCheckResult $result): bool => in_array($result->status, [Status::failed()->value, Status::crashed()->value], true)
                || ($result->name === UnfinishedRecordingsCheck::new()->getName() && $result->status === Status::warning()->value))
            ->map(fn (StoredCheckResult $result): string => $result->notificationMessage ?: "The “{$result->label}” check could not run.")
            ->all();

        return array_values($problems);
    }
}
