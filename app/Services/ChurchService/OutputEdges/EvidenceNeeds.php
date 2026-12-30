<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\PrepareOutputEdgeEvidence;
use Closure;

/**
 * What the rules of one planning pass asked for and did not find, for {@see PrepareOutputEdgeEvidence} to gather before it
 * plans again.
 *
 * Asking changes nothing the rule then does: evidence that is missing stays missing for the rest of the pass, so a rule
 * takes the same branch here as when an output is cut. What was gathered before and still cannot be read (a provider that
 * cannot decode a window as asked) is not asked for twice.
 */
final class EvidenceNeeds
{
    /** @var array<string, array{stage: EvidenceStage, what: array<string, mixed>}> */
    private array $needs = [];

    /** @var array<string, array{start: float, end: float, window_rule?: string, word_timing?: string}> The windows among them */
    private array $windows = [];

    private bool $quiet = false;

    /** @param array<string, true> $gathered The keys gathered in earlier passes */
    public function __construct(private readonly array $gathered = []) {}

    /** @param array<string, mixed> $what */
    public function note(EvidenceStage $stage, string $key, array $what): void
    {
        if (! $this->quiet && ! isset($this->gathered[$key])) {
            $this->needs[$key] ??= ['stage' => $stage, 'what' => $what];
        }
    }

    /** @param array{start: float, end: float, window_rule?: string, word_timing?: string, ...<string, mixed>} $window */
    public function noteWindow(string $key, array $window): void
    {
        $this->note(EvidenceStage::ofWindow($window), $key, []);

        if (! $this->quiet && isset($this->needs[$key])) {
            // The wide read may have requested the same clip before the spoken edge.
            if (! isset($this->windows[$key]) || ($window['spoken_start'] ?? false)) {
                $this->windows[$key] = $window;
            }
        }
    }

    /**
     * A reading of another output, or a second measure of a cut, whose own plan asks for what it needs.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function unasked(Closure $read): mixed
    {
        $before = $this->quiet;
        $this->quiet = true;

        try {
            return $read();
        } finally {
            $this->quiet = $before;
        }
    }

    /** The first stage with anything outstanding, or null when nothing is. */
    public function stage(): ?EvidenceStage
    {
        return array_find(EvidenceStage::cases(), fn (EvidenceStage $stage): bool => $this->of($stage) !== []);
    }

    /** @return array<string, array{start: float, end: float, window_rule?: string, word_timing?: string}> The windows outstanding at a stage, by key */
    public function windowsAt(EvidenceStage $stage): array
    {
        return array_intersect_key($this->windows, $this->of($stage));
    }

    /** @return array<string, array<string, mixed>> What is outstanding at a stage, by key */
    public function of(EvidenceStage $stage): array
    {
        return array_map(static fn (array $need): array => $need['what'], array_filter($this->needs, static fn (array $need): bool => $need['stage'] === $stage));
    }
}
