<?php

declare(strict_types=1);

namespace App\Data;

/**
 * What the naming rule concluded about one recording's speaker (W12 step 5, P9).
 *
 * Only `NAMED` carries a `preacherId`. Every other outcome leaves the speaker unnamed:
 * a proposal is ranked evidence for a person, a conflict is a question, and waiting means
 * no evidence reached any bar (P8), so nothing is published under a guessed name.
 */
final readonly class SpeakerNamingVerdict
{
    public const string NAMED = 'named';

    public const string PROPOSAL = 'proposal';

    public const string CONFLICT = 'conflict';

    public const string WAITS = 'waits';

    /**
     * @param  list<int>  $proposals  Preacher ids, most likely first.
     * @param  list<string>  $unresolvedNames  Written names that match no preacher, kept as said.
     */
    public function __construct(
        public string $outcome,
        public ?int $preacherId,
        public string $basis,
        public string $reason,
        public array $proposals = [],
        public array $unresolvedNames = [],
        public ?float $voiceSimilarity = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome,
            'preacher_id' => $this->preacherId,
            'basis' => $this->basis,
            'reason' => $this->reason,
            'proposals' => $this->proposals,
            'unresolved_names' => $this->unresolvedNames,
            'voice_similarity' => $this->voiceSimilarity,
        ];
    }
}
