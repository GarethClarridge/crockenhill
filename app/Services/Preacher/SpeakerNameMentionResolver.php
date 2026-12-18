<?php

declare(strict_types=1);

namespace App\Services\Preacher;

use App\Models\Preacher;
use App\Models\PreacherAlias;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Resolves a mention's service and name without inventing either (W12 step 3, P9).
 *
 * The service: a reference is relative to its document, so "next Sunday" from a 5 May email
 * names 12 May. A reference that cannot be placed stays unplaced.
 *
 * The name: read-only against `preachers` and `preacher_aliases`; it never creates a preacher,
 * unlike {@see PreacherResolutionService::resolve()}. A full alias is `alias` and a first and last name matching one preacher `full_name`; a first name, or
 * a first name and initial, that fits exactly one preacher is `first_name`; one that fits more is
 * `ambiguous` with the candidates kept, for the voice to choose between; anything else is
 * `unresolved` and keeps the name as said.
 */
class SpeakerNameMentionResolver
{
    /** @var list<string> */
    private const array TITLES = ['rev', 'revd', 'reverend', 'pastor', 'dr', 'mr', 'mrs', 'ms', 'miss', 'brother', 'sister'];

    /** @var Collection<int, array{id: int, tokens: list<string>}>|null */
    private ?Collection $preachers = null;

    /**
     * @return array{date: string|null, service: string|null}
     */
    public function target(?string $documentDate, ?string $documentService, string $reference): array
    {
        if ($documentDate === null) {
            return ['date' => null, 'service' => null];
        }

        $date = Carbon::parse($documentDate)->startOfDay();
        $nextSunday = $date->copy()->next(Carbon::SUNDAY)->toDateString();
        $lastSunday = $date->copy()->previous(Carbon::SUNDAY)->toDateString();
        $today = $date->toDateString();

        return match ($reference) {
            'this_service' => ['date' => $today, 'service' => $documentService],
            'this_morning' => ['date' => $today, 'service' => 'morning'],
            'this_evening' => ['date' => $today, 'service' => 'evening'],
            'next_sunday' => ['date' => $nextSunday, 'service' => null],
            'next_sunday_morning' => ['date' => $nextSunday, 'service' => 'morning'],
            'next_sunday_evening' => ['date' => $nextSunday, 'service' => 'evening'],
            'last_sunday' => ['date' => $lastSunday, 'service' => null],
            'last_sunday_morning' => ['date' => $lastSunday, 'service' => 'morning'],
            'last_sunday_evening' => ['date' => $lastSunday, 'service' => 'evening'],
            default => ['date' => null, 'service' => null],
        };
    }

    /**
     * @return array{resolution: string, preacher_id: int|null, candidate_preacher_ids: list<int>|null}
     */
    public function preacher(string $spokenName): array
    {
        $tokens = $this->tokens($spokenName);
        if ($tokens === []) {
            return $this->result('unresolved');
        }

        $alias = PreacherAlias::query()->where('alias', implode(' ', $tokens))->first();
        if ($alias instanceof PreacherAlias) {
            return $this->result('alias', $alias->preacher_id, [$alias->preacher_id]);
        }

        $first = $this->canonicalFirstName($tokens[0]);
        $last = $tokens[count($tokens) - 1];
        $initialOnly = count($tokens) === 2 && mb_strlen($last) === 1;

        /** @var list<int> $candidates */
        $candidates = $this->preacherIndex()->filter(function (array $preacher) use ($tokens, $first, $last, $initialOnly): bool {
            $theirs = $preacher['tokens'];
            if ($theirs === [] || $this->canonicalFirstName($theirs[0]) !== $first) {
                return false;
            }
            if (count($tokens) === 1) {
                return true;
            }
            $theirLast = $theirs[count($theirs) - 1];

            return $initialOnly ? str_starts_with($theirLast, $last) : $theirLast === $last;
        })->map(static fn (array $preacher): int => $preacher['id'])->values()->all();

        $isPartialName = count($tokens) === 1 || $initialOnly;
        $variant = $candidates !== [] && $this->usedVariant($candidates, $tokens);

        if ($candidates === [] && ! $isPartialName) {
            $candidates = $this->surnameSlipCandidates($tokens, $first);
            $variant = true;
        }

        return match (true) {
            $candidates === [] => $this->result('unresolved'),
            count($candidates) === 1 && $isPartialName => $this->result('first_name', $candidates[0], $candidates),
            count($candidates) === 1 => $this->result($variant ? 'variant_name' : 'full_name', $candidates[0], $candidates),
            default => $this->result('ambiguous', null, $candidates),
        };
    }

    /**
     * The one preacher whose surname is a single character from the spoken one, with a matching
     * first name. A second such preacher, or a surname under six letters, leaves it unresolved.
     *
     * @param  list<string>  $tokens
     * @return list<int>
     */
    private function surnameSlipCandidates(array $tokens, string $first): array
    {
        $last = $tokens[count($tokens) - 1];

        if (mb_strlen($last) < 6) {
            return [];
        }

        /** @var list<int> $candidates */
        $candidates = $this->preacherIndex()->filter(function (array $preacher) use ($first, $last): bool {
            $theirs = $preacher['tokens'];

            return count($theirs) >= 2
                && $this->canonicalFirstName($theirs[0]) === $first
                && levenshtein($theirs[count($theirs) - 1], $last) === 1;
        })->map(static fn (array $preacher): int => $preacher['id'])->values()->all();

        return count($candidates) === 1 ? $candidates : [];
    }

    /**
     * Whether any candidate was reached only through a first-name variant or a different spelling.
     *
     * @param  list<int>  $candidates
     * @param  list<string>  $tokens
     */
    private function usedVariant(array $candidates, array $tokens): bool
    {
        return $this->preacherIndex()
            ->filter(fn (array $preacher): bool => in_array($preacher['id'], $candidates, true))
            ->contains(fn (array $preacher): bool => ($preacher['tokens'][0] ?? null) !== $tokens[0]);
    }

    /**
     * The first name's group key, so "john" and "jon" compare equal. A name in no group is its own.
     */
    private function canonicalFirstName(string $name): string
    {
        /** @var list<list<string>> $groups */
        $groups = config('media-processing.preacher.first_name_variants', []);

        foreach ($groups as $group) {
            if (in_array($name, $group, true)) {
                return $group[0];
            }
        }

        return $name;
    }

    /**
     * @return list<string>
     */
    public function tokens(string $name): array
    {
        $normalised = mb_strtolower(str_replace(['’', '‘'], "'", $name));
        $normalised = preg_replace("/[^\\p{L}\\s'-]+/u", ' ', $normalised) ?? $normalised;
        $tokens = array_values(array_filter(preg_split('/\s+/u', trim($normalised)) ?: [], static fn (string $token): bool => $token !== ''));

        while ($tokens !== [] && in_array($tokens[0], self::TITLES, true)) {
            array_shift($tokens);
        }

        return $tokens;
    }

    /**
     * @param  list<int>|null  $candidates
     * @return array{resolution: string, preacher_id: int|null, candidate_preacher_ids: list<int>|null}
     */
    private function result(string $resolution, ?int $preacherId = null, ?array $candidates = null): array
    {
        return ['resolution' => $resolution, 'preacher_id' => $preacherId, 'candidate_preacher_ids' => $candidates];
    }

    /**
     * @return Collection<int, array{id: int, tokens: list<string>}>
     */
    private function preacherIndex(): Collection
    {
        return $this->preachers ??= Preacher::query()->orderBy('id')->get(['id', 'name'])
            ->map(fn (Preacher $preacher): array => ['id' => $preacher->id, 'tokens' => $this->tokens($preacher->name)]);
    }
}
