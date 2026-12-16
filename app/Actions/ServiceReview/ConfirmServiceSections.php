<?php

declare(strict_types=1);

namespace App\Actions\ServiceReview;

use App\Models\ChurchService;
use App\Queries\ServiceReviewDashboardQuery;
use App\Support\SectionReviewQuestions;

class ConfirmServiceSections
{
    public function __construct(
        private readonly ConfirmServiceSection $confirmSection,
        private readonly ServiceReviewDashboardQuery $query,
    ) {}

    /**
     * @param  list<int>|null  $displayedIds  Restrict confirmation to items the reviewer saw.
     * @return array{confirmed_count:int,skipped_reasons:array<string,int>}
     */
    public function execute(ChurchService $service, int $userId, ?array $displayedIds = null): array
    {
        $confirmedCount = 0;
        $skippedReasons = [];

        foreach ($this->query->reviewSectionsForService($service) as $section) {
            $skipReason = $this->query->confirmationSkipReason($section);

            if ($skipReason !== null) {
                $skippedReasons[$skipReason] = ($skippedReasons[$skipReason] ?? 0) + 1;

                continue;
            }

            if ($displayedIds !== null && ! in_array($section->id, $displayedIds, true)) {
                continue;
            }

            // Each section answers only the question it is being asked, and only one a Yes can answer.
            $question = SectionReviewQuestions::open($section, array_column($this->query->reviewReasons($section), 'key'))[0] ?? null;
            if ($question === null || $question->yesLabel() === null) {
                $skippedReasons['asks something else first'] = ($skippedReasons['asks something else first'] ?? 0) + 1;

                continue;
            }

            $this->confirmSection->execute($section, $question, $userId);
            $confirmedCount++;
        }

        return [
            'confirmed_count' => $confirmedCount,
            'skipped_reasons' => $skippedReasons,
        ];
    }
}
