<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceProjection;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceOccurrenceState;
use App\Enums\ChurchServiceSource;
use App\Enums\HistoricVideoCorroborationGrade;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceSourceRecord;
use App\Models\LivestreamSegment;
use App\Models\Song;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Support\CanonicalJson;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

class ChurchServiceProjector
{
    /**
     * 4 (2026-08-21): planned evidence resolves song identity against the catalogue at
     * normalisation, so tier-1 `song_identity` matching applies to historic sources.
     * Projections and bundles produced under version 3 compared raw titles and must be
     * reprojected rather than re-interpreted. See §2.5 and §3.2 of
     * `docs/plans/HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md`.
     *
     * 5 (2026-08-22): a NIP ("not in Praise!") line resolves to a song the hymnbook does not
     * number ahead of an identically titled numbered song, so keys move again on those lines.
     *
     * 6 (2026-12-02): when an observed group has no start time, its livestream section position
     * breaks ties in plan position before the canonical identity. This restores recording order
     * for livestream-only services and can change their projection hashes.
     *
     * 7 (2026-12-03): a livestream item's source segments hash by portable segment key rather than
     * local row id, so a bundle's pre-review hash reproduces on the destination (W10). Every
     * projection with livestream segment provenance changes hash; its items do not change.
     *
     * 8 (2026-12-10): a heard reading matches the planned reading whose passage contains it, or
     * that it contains, as the removed item sync did ("Job 1:1-12" heard, "Job 1:1-22" planned).
     * Planned readings from two plans still match only on the same reference. Services holding
     * such a pair project one reading where version 7 projected two. An item's title has its
     * whitespace collapsed, as the removed sync did: OpenLP catalogue titles carry double spaces
     * ("May The Mind Of Christ  My Saviour #810") that song matching copies onto sections.
     *
     * 9 (2026-12-18): an email song the catalogue could not name joins the song every witness has
     * in its slot when its words fit that song or name none ("Song – still to be chosen"), so it
     * projects once where version 8 projected it beside the slide. A below-threshold email's songs
     * are corroborated claim by claim: a run reaching a stated end ("Final hymn: …") is
     * corroborated without listing every song, and a mismatch names the songs a witness refutes.
     *
     * 10 (2026-12-18): an email item that is not a song joins the full recording's section of the
     * same stored type in its slot, where the type occurs once on each side and the joins keep the
     * recording's order, so a prayer, sermon or talk projects once rather than twice. Readings are
     * left to the passage join. A prayer, sermon, talk, welcome or notices item the recording
     * witnessed takes the recording's title rather than the email's.
     *
     * 11 (2026-12-18): an identified recording supplies the song title ahead of email notes
     * when there is no slide. A recorded "Hymn 900" can join a slide ending in "#900".
     *
     * 12 (2026-12-19): keep email-only lines between the items their own plan shares with
     * the slides or recording, without changing the relative order of either source.
     *
     * 13 (2026-12-19): a passage written only in a labelled email reading can identify
     * a unique recorded reading. Preserve reader notes in the source title.
     *
     * 14 (2026-12-19): a spelling variant at an unlabelled end can join when the rest
     * of the list agrees. Contradictory explicit hymn numbers prevent a title or slot join.
     *
     * 15 (2026-12-19): use newly matched sections as boundaries when checking
     * remaining planned items against a full recording.
     *
     * 16 (2026-12-19): exact verse coverage can join a labelled email reading
     * to an existing slide and recording pair, even across a chapter boundary.
     *
     * 17 (2026-12-19): display a slide's Praise! number as a suffix when its
     * own saved song key agrees with the words and any explicit number.
     *
     * 18 (2026-12-19): a name credit on an identified song does not by
     * itself make the email selection conditional.
     *
     * 19 (2026-12-19): a quoted refrain can identify the unique unnumbered
     * song between two matched neighbours when the catalogue confirms it.
     *
     * 20 (2026-12-19): a communion or before-service song on the slides is
     * neutral when the livestream lacks it; the stream was off for it. A
     * recording that shows a hedged selection once, in order, confirms it.
     *
     * 21 (2026-12-19): an email song resolved by a bare name that is also the
     * witnessed song's title or first line joins it beside an agreed
     * neighbour; an uncatalogued birthday song is not in the song list.
     *
     * 22 (2026-12-19): two plans ordering items differently ask nothing when
     * one qualifying recording places both items of every disputed pair.
     *
     * 23 (2026-12-19): a retired run's withdrawal is no witness. A plan line
     * labelled for communion that names a song is that song. The slides'
     * trailing songs are neutral when a qualifying recording agrees with the
     * email and lacks them; they were sung after the stream ended.
     *
     * 24 (2026-12-19): a hymn left for someone to choose can join the
     * single recorded song in its slot when the other witnesses agree.
     *
     * 25 (2026-12-19): unique email and slide readings covering exactly the
     * same continuous passage identify one planned occurrence.
     *
     * 26 (2026-12-19): a lone OpenLP reading heading can label the following
     * passage when the email independently confirms the one reading.
     */
    public const int PROJECTION_POLICY_VERSION = 26;

    public const string PROJECTION_POLICY_FORMAT = 'church-service-projection';

    /**
     * The longest base identity {@see self::boundedIdentity()} will emit.
     *
     * `church_service_items.canonical_identity` is a `varchar(255)`; the rest of
     * the budget is the `#{occurrence}` suffix appended when the same base
     * identity occurs more than once in one service.
     */
    private const MaxBaseIdentityLength = 200;

    /** {@see self::namesCommunionSong()} */
    private const string COMMUNION_SONG_LINE = '/^\s*(?:>\s*)?communion(?:\s+(?:hymn|song))?\s*[:–-]?\s*(?:nip\b|#?\d{1,4}[a-z]?\b)/iu';

    public function __construct(
        private readonly ChurchServiceSourceRevisionLineageInspector $lineageInspector,
        private readonly ScriptureReferenceResolver $scriptureResolver,
        private readonly int $policyVersion = self::PROJECTION_POLICY_VERSION,
    ) {}

    /** @return array{format: string, version: int} */
    public function policyFingerprint(): array
    {
        return [
            'format' => self::PROJECTION_POLICY_FORMAT,
            'version' => $this->policyVersion,
        ];
    }

    /**
     * @param  Collection<int, ChurchServiceSourceRecord>  $sourceRecords
     * @return Collection<int, ChurchServiceSourceRecord>
     */
    public function activeSourceRecords(Collection $sourceRecords): Collection
    {
        return $this->activeRecords($sourceRecords);
    }

    /**
     * @param  Collection<int, ChurchServiceSourceRecord>  $sourceRecords
     */
    public function activeManualSourceRecord(Collection $sourceRecords): ?ChurchServiceSourceRecord
    {
        return $this->manualRecord($this->activeRecords($sourceRecords));
    }

    /**
     * The audit is complete only when the portable explanation manifest accounts
     * for the whole projection in both directions: every active assertion that
     * contributed carries a field decision, every decision names an item that
     * survived into the projection, every projected item is explained by at
     * least one decision, and no unresolved conflict remains.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $sourceRecords
     */
    public function hasCompleteAudit(
        Collection $sourceRecords,
        ChurchServiceProjection $projection,
    ): bool {
        if ($projection->conflicts !== []) {
            return false;
        }

        return $this->hasCompleteFieldDecisionAudit($sourceRecords, $projection);
    }

    /**
     * The explanation half of {@see hasCompleteAudit()} on its own: does the field-
     * decision manifest account for the projection in both directions?
     *
     * Split out because a caller that reports conflicts separately must not also
     * report them as a missing audit. {@see IngestChurchServiceSourceRevision}
     * appends `$projection->conflicts` to its staging reasons, so asking the
     * combined question there put `incomplete_projection_audit` on every conflicted
     * proposal — a reason that named nothing an operator could act on and masked the
     * class each proposal genuinely belonged to.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $sourceRecords
     */
    public function hasCompleteFieldDecisionAudit(
        Collection $sourceRecords,
        ChurchServiceProjection $projection,
    ): bool {
        $activeRecords = $this->activeRecords($sourceRecords);
        $expected = $this->projectionRecords($activeRecords, $this->manualRecord($activeRecords))
            ->flatMap(fn (ChurchServiceSourceRecord $record): Collection => $record->assertions
                ->map(fn (ChurchServiceItemAssertion $assertion): string => $this->fieldDecisionKey($assertion)))
            ->sort()
            ->values()
            ->all();
        $actual = array_keys($projection->fieldDecisions);
        sort($actual, SORT_STRING);

        if ($expected !== $actual) {
            return false;
        }

        $projectedIdentities = array_column($projection->items, 'canonical_identity');
        $explainedIdentities = array_values(array_unique(array_map(
            static fn (array $decision): mixed => $decision['canonical_identity'] ?? null,
            $projection->fieldDecisions,
        )));
        sort($projectedIdentities, SORT_STRING);
        sort($explainedIdentities, SORT_STRING);

        return $projectedIdentities === $explainedIdentities;
    }

    /**
     * @param  Collection<int, ChurchServiceSourceRecord>  $sourceRecords
     */
    public function project(Collection $sourceRecords): ChurchServiceProjection
    {
        $activeRecords = $this->activeRecords($sourceRecords);
        $manualRecord = $this->manualRecord($activeRecords);
        $projectionRecords = $this->projectionRecords($activeRecords, $manualRecord);
        $matching = $this->matchedAssertionGroups($projectionRecords);
        $groups = $matching['groups'];
        $decisions = $this->fieldDecisions($groups);
        $heading = $this->readingHeading($groups);
        if ($heading !== null) {
            [$label, $passage] = $heading;
            $key = $this->fieldDecisionKey($label);
            unset($groups[$decisions[$key]['canonical_identity']]);
            $decisions[$key]['canonical_identity'] = $passage;
            $decisions[$key]['selected_fields'] = [];
            $decisions[$key]['match_method'] = 'reading_heading';
            $decisions[$key]['match_tier'] = 2;
            $decisions[$key]['explanation'] = 'The OpenLP heading introduces the following reading confirmed by email.';
        }
        $serviceContent = $this->projectServiceContent($activeRecords, $manualRecord);
        $items = [];

        foreach ($this->orderedGroupIdentities($groups) as $index => $identity) {
            $item = $this->projectItem($groups[$identity], $identity);
            if ($heading !== null && $identity === $passage) {
                $item['metadata']['source_assertion_hashes'][] = $label->sourceRecord->revision_hash.':'.$label->assertion_key;
                sort($item['metadata']['source_assertion_hashes'], SORT_STRING);
            }
            $item['position'] = $index + 1;
            unset($item['_order']);
            $items[] = $item;
        }

        $conflicts = [
            ...$this->repeatConflicts($groups),
            ...$this->orderConflicts($groups, array_column($items, 'title', 'canonical_identity')),
            ...$matching['conflicts'],
            ...$this->fieldConflicts($groups),
            ...$this->contentCorroborationConflicts($projectionRecords, $groups),
            ...$this->serviceContentConflicts($activeRecords, $manualRecord),
        ];
        $sourceSummary = $manualRecord instanceof ChurchServiceSourceRecord
            ? ChurchServiceSource::Manual->value
            : $this->machineSourceSummary($activeRecords);
        $hash = CanonicalJson::hash([
            'items' => $this->portableHashItems($items),
            'service_content' => $serviceContent,
        ]);

        return new ChurchServiceProjection(
            items: $items,
            serviceContent: $serviceContent,
            sourceSummary: $sourceSummary,
            hash: $hash,
            fieldDecisions: $decisions,
            conflicts: $conflicts,
            policyFingerprint: $this->policyFingerprint(),
        );
    }

    /**
     * Database identifiers remain on projected items for relationship updates,
     * but canonical identity must survive export into another database.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function portableHashItems(array $items): array
    {
        $segmentKeys = $this->portableSegmentKeys($items);

        return array_map(function (array $item) use ($segmentKeys): array {
            unset($item['song_id'], $item['livestream_service_section_id']);

            if (is_array($item['metadata'] ?? null)) {
                unset(
                    $item['metadata']['song_id'],
                    $item['metadata']['oos_item_id'],
                    $item['metadata']['livestream_service_section_id'],
                );

                $item['metadata'] = $this->withPortableSegmentKeys($item['metadata'], $segmentKeys);
            }

            return $item;
        }, $items);
    }

    /**
     * A livestream item names its source segments by local row id; an exported assertion names them
     * by `{processing_id}:segment:{segment_index}`, as both bundle exporters write them. The hash reads
     * either as the key, so the same evidence projects to the same hash in every database (W10, 12-03).
     * An id with no surviving segment keeps its id, as before.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array<int, string>  $segmentKeys
     * @return array<string, mixed>
     */
    private function withPortableSegmentKeys(array $metadata, array $segmentKeys): array
    {
        $ids = $metadata['livestream_projection']['source_segment_ids'] ?? null;
        if (! is_array($ids) || ! is_array($metadata['livestream_projection'])) {
            return $metadata;
        }

        $resolved = [];
        foreach ($ids as $id) {
            $key = is_numeric($id) ? ($segmentKeys[(int) $id] ?? null) : null;
            if ($key === null) {
                return $metadata;
            }
            $resolved[] = $key;
        }

        unset($metadata['livestream_projection']['source_segment_ids']);
        $metadata['livestream_projection']['source_segment_keys'] = $resolved;

        return $metadata;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<int, string>
     */
    private function portableSegmentKeys(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            foreach ((array) ($item['metadata']['livestream_projection']['source_segment_ids'] ?? []) as $id) {
                if (is_numeric($id)) {
                    $ids[(int) $id] = true;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        return LivestreamSegment::query()
            ->join('media_processing_logs', 'media_processing_logs.id', '=', 'livestream_segments.media_processing_log_id')
            ->whereIn('livestream_segments.id', array_keys($ids))
            ->get(['livestream_segments.id', 'livestream_segments.segment_index', 'media_processing_logs.processing_id'])
            ->mapWithKeys(fn (LivestreamSegment $segment): array => [
                $segment->id => "{$segment->getAttribute('processing_id')}:segment:{$segment->segment_index}",
            ])
            ->all();
    }

    /**
     * The records a projection is actually built from: one Manual revision if a
     * person has spoken, otherwise every active machine revision except a retired
     * run's withdrawal, which is no evidence and must not stand as a recording that
     * lacks every song. Both the
     * projection and its audit must agree on this set, so they share it.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $activeRecords
     * @return Collection<int, ChurchServiceSourceRecord>
     */
    private function projectionRecords(
        Collection $activeRecords,
        ?ChurchServiceSourceRecord $manualRecord,
    ): Collection {
        if ($manualRecord instanceof ChurchServiceSourceRecord) {
            return collect([$manualRecord]);
        }

        return $activeRecords
            ->filter(fn (ChurchServiceSourceRecord $record): bool => $record->source !== ChurchServiceSource::Manual
                && $record->payload_complete
                && ! $record->isWithdrawal())
            ->values();
    }

    /**
     * Keep only the unique leaf for each stable source lineage. Source revision
     * timestamps and primary keys are deliberately absent from this decision.
     *
     * Pruning is idempotent: callers may hand back a collection this method has
     * already reduced, so a supersession edge to an ancestor that is no longer
     * loaded means "already pruned", not "corrupt".
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $records
     * @return Collection<int, ChurchServiceSourceRecord>
     */
    private function activeRecords(Collection $records): Collection
    {
        $this->lineageInspector->assertNoCrossLineageSupersession($records);

        $supersededIds = $records
            ->pluck('supersedes_id')
            ->filter()
            ->flip();
        $active = $records
            ->reject(fn (ChurchServiceSourceRecord $record): bool => $supersededIds->has($record->id))
            ->values();

        return $active
            ->groupBy(fn (ChurchServiceSourceRecord $record): string => $this->sourceRecordKey($record))
            ->map(fn (Collection $revisions): ChurchServiceSourceRecord => $this->lineageInspector->activeLeaf($revisions, $active)
                ?? throw new RuntimeException('A source revision lineage must have exactly one active leaf.'))
            ->sortBy(fn (ChurchServiceSourceRecord $record): string => $this->sourceRecordKey($record))
            ->values();
    }

    /** @param Collection<int, ChurchServiceSourceRecord> $activeRecords */
    private function manualRecord(Collection $activeRecords): ?ChurchServiceSourceRecord
    {
        $manualRecords = $activeRecords
            ->filter(fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Manual)
            ->values();

        if ($manualRecords->isEmpty()) {
            return null;
        }

        return $manualRecords
            ->sort(function (ChurchServiceSourceRecord $left, ChurchServiceSourceRecord $right): int {
                $capturedComparison = ($left->captured_at?->getTimestamp() ?? 0)
                    <=> ($right->captured_at?->getTimestamp() ?? 0);

                if ($capturedComparison !== 0) {
                    return $capturedComparison;
                }

                return strcmp($this->sourceRecordKey($left)."\0{$left->revision_hash}", $this->sourceRecordKey($right)."\0{$right->revision_hash}");
            })
            ->last();
    }

    private function sourceRecordKey(ChurchServiceSourceRecord $record): string
    {
        return "{$record->source->value}\0{$record->source_key}";
    }

    /**
     * Match assertions in deterministic source order. A group contains at most one
     * assertion from a source revision, so repeated assertions remain separate while
     * compatible incomplete assertions can still converge on one occurrence.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $records
     * @return array{
     *     groups: array<string, array{
     *         assertions: Collection<int, ChurchServiceItemAssertion>,
     *         base_identity: string,
     *         match_tier: int,
     *         match_method: string,
     *         created_index: int,
     *     }>,
     *     conflicts: list<array<string, mixed>>,
     * }
     */
    private function matchedAssertionGroups(Collection $records): array
    {
        /** @var list<array{assertion: ChurchServiceItemAssertion, record_key: string}> $nodes */
        $nodes = [];

        foreach ($records->sortBy(fn (ChurchServiceSourceRecord $record): string => $this->sourceRecordKey($record)) as $record) {
            foreach ($this->orderedAssertions($record) as $assertion) {
                $nodes[] = [
                    'assertion' => $assertion,
                    'record_key' => $this->sourceRecordKey($record),
                ];
            }
        }

        /** @var list<array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}> $workingGroups */
        $workingGroups = [];
        $conflicts = [];

        foreach ($nodes as $node) {
            $candidates = [];

            foreach ($workingGroups as $groupIndex => $group) {
                $match = $this->matchGroup($node['assertion'], $node['record_key'], $group);

                if ($match === null) {
                    continue;
                }

                $candidates[] = [
                    'group_index' => $groupIndex,
                    'tier' => $match['tier'],
                    'method' => $match['method'],
                ];
            }

            if ($candidates === []) {
                $workingGroups[] = [
                    'assertions' => [$node['assertion']],
                    'base_identity' => $this->baseIdentity($node['assertion']),
                    'match_tier' => 5,
                    'match_method' => 'sole_source',
                    'created_index' => count($workingGroups),
                ];

                continue;
            }

            $bestTier = min(array_column($candidates, 'tier'));
            $bestCandidates = array_values(array_filter(
                $candidates,
                static fn (array $candidate): bool => $candidate['tier'] === $bestTier,
            ));
            $baseIdentities = array_values(array_unique(array_map(
                fn (array $candidate): string => $workingGroups[$candidate['group_index']]['base_identity'],
                $bestCandidates,
            )));

            if (count($bestCandidates) > 1 && count($baseIdentities) > 1) {
                $conflicts[] = [
                    'kind' => 'ambiguous_match',
                    'assertion_key' => $node['assertion']->assertion_key,
                    'candidate_identities' => $baseIdentities,
                    'reason' => 'More than one compatible canonical occurrence survived the same matching tier.',
                ];
                $workingGroups[] = [
                    'assertions' => [$node['assertion']],
                    'base_identity' => $this->baseIdentity($node['assertion']),
                    'match_tier' => 5,
                    'match_method' => 'sole_source',
                    'created_index' => count($workingGroups),
                ];

                continue;
            }

            usort($bestCandidates, static fn (array $left, array $right): int => $left['group_index'] <=> $right['group_index']);
            $selected = $bestCandidates[0];
            $group = &$workingGroups[$selected['group_index']];
            $group['assertions'][] = $node['assertion'];
            $group['match_tier'] = min($group['match_tier'], $selected['tier']);
            $group['match_method'] = $this->strongerMatchMethod(
                $group['match_method'],
                $selected['method'],
            );
            unset($group);
        }

        $workingGroups = $this->joinHeardReadingsToPlannedReadings($workingGroups);
        $workingGroups = $this->joinEquivalentPlanReadings($workingGroups);
        $workingGroups = $this->joinPlannedSongsToTheirSlots($workingGroups, $records);
        // A matched talk can separate two otherwise ambiguous prayers. Each
        // successful pass removes at least one group and creates no new ones.
        do {
            $previousCount = count($workingGroups);
            $workingGroups = $this->joinPlannedItemsToTheirSlots($workingGroups, $records);
        } while (count($workingGroups) < $previousCount);

        /** @var array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}> $groups */
        $groups = [];
        $occurrenceNumbers = [];

        foreach ($workingGroups as $group) {
            $baseIdentity = $this->groupBaseIdentity($group['assertions']);
            $occurrenceNumbers[$baseIdentity] = ($occurrenceNumbers[$baseIdentity] ?? 0) + 1;
            $identity = "{$baseIdentity}#{$occurrenceNumbers[$baseIdentity]}";
            $groups[$identity] = [
                'assertions' => collect($group['assertions']),
                'base_identity' => $baseIdentity,
                'match_tier' => $group['match_tier'],
                'match_method' => $group['match_method'],
                'created_index' => $group['created_index'],
            ];
        }

        ksort($groups, SORT_STRING);

        return compact('groups', 'conflicts');
    }

    /** @return Collection<int, ChurchServiceItemAssertion> */
    private function orderedAssertions(ChurchServiceSourceRecord $record): Collection
    {
        return $record->assertions
            ->sort(function (ChurchServiceItemAssertion $left, ChurchServiceItemAssertion $right): int {
                $positionComparison = ((int) $left->source_position) <=> ((int) $right->source_position);

                if ($positionComparison !== 0) {
                    return $positionComparison;
                }

                return strcmp((string) $left->assertion_key, (string) $right->assertion_key);
            })
            ->values();
    }

    /**
     * @param  array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}  $group
     * @return array{tier: int, method: string}|null
     */
    private function matchGroup(
        ChurchServiceItemAssertion $assertion,
        string $recordKey,
        array $group,
    ): ?array {
        foreach ($group['assertions'] as $existing) {
            if ($this->sourceRecordKey($existing->sourceRecord) === $recordKey) {
                return null;
            }
        }

        $best = null;

        foreach ($group['assertions'] as $existing) {
            $match = $this->matchPair($assertion, $existing);

            if ($match === null || ($best !== null && $match['tier'] >= $best['tier'])) {
                continue;
            }

            $best = $match;
        }

        return $best;
    }

    /** @return array{tier: int, method: string}|null */
    private function matchPair(
        ChurchServiceItemAssertion $left,
        ChurchServiceItemAssertion $right,
    ): ?array {
        if ($this->semanticType($left) !== $this->semanticType($right)) {
            return null;
        }

        $leftIdentity = $this->strongIdentity($left);
        $rightIdentity = $this->strongIdentity($right);

        if ($leftIdentity !== null && $rightIdentity !== null) {
            if ($leftIdentity === $rightIdentity) {
                return [
                    'tier' => 1,
                    'method' => str_starts_with($leftIdentity, 'song:') ? 'song_identity' : 'scripture_reference',
                ];
            }

            // Two song identities may differ only because the catalogue holds the
            // same hymn twice — once with its praise number baked into the title
            // and once without. Without this, the mismatch hard-stops before the
            // title tiers and both sources project their own item, duplicating the
            // hymn. Scripture identities stay strict: a different reference is a
            // different passage.
            if ($this->sameSongIgnoringPraiseNumber($leftIdentity, $rightIdentity)) {
                return ['tier' => 1, 'method' => 'song_identity_praise_number'];
            }

            return null;
        }

        if ($this->semanticType($left) === 'song') {
            if ($this->differentHymnNumbers($left, $right)) {
                return null;
            }

            [$recording, $slide] = $left->sourceRecord->source === ChurchServiceSource::Livestream
                ? [$left, $right] : [$right, $left];

            if ($recording->sourceRecord->source === ChurchServiceSource::Livestream
                && $slide->sourceRecord->source === ChurchServiceSource::OpenLp
                && $this->strongIdentity($recording) === null
                && $recording->song_id === null
                && $slide->song_id !== null
                && preg_match('/^Hymn\s+([1-9]\d*)$/i', trim($recording->title), $number)
                && str_ends_with(trim($slide->title), ' #'.$number[1])) {
                return ['tier' => 2, 'method' => 'hymn_number'];
            }
        }

        if ($this->sameNormalizedTitle($left, $right)) {
            return ['tier' => 2, 'method' => 'normalized_title'];
        }

        if ($this->anchoredTitleCompatibility($left, $right)) {
            return ['tier' => 3, 'method' => 'anchored_title'];
        }

        if ($this->anchoredPositionCompatibility($left, $right)) {
            return ['tier' => 4, 'method' => 'anchored_position'];
        }

        return null;
    }

    /**
     * Keep the heading as evidence only. It cannot win a field or change the
     * passage's order. A recording or plan claiming the heading vetoes the join.
     *
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>}>  $groups
     * @return array{ChurchServiceItemAssertion, string}|null
     */
    private function readingHeading(array $groups): ?array
    {
        $slides = [];
        $emails = [];
        foreach ($groups as $identity => $group) {
            foreach ($group['assertions'] as $item) {
                if ($item->section_type !== ServiceSectionType::BibleReading || $item->evidence_kind !== ChurchServiceEvidenceKind::Planned) {
                    continue;
                }
                if ($item->sourceRecord->source === ChurchServiceSource::OpenLp) {
                    $slides[] = [$identity, $item];
                } elseif ($item->sourceRecord->source === ChurchServiceSource::Email) {
                    $emails[] = [$identity, $item];
                }
            }
        }

        if (count($slides) !== 2 || count($emails) !== 1) {
            return null;
        }

        usort($slides, static fn (array $a, array $b): int => $a[1]->source_position <=> $b[1]->source_position);
        [[$label, $heading], [$passage, $reading]] = $slides;
        [[$confirmed, $email]] = $emails;
        if ($groups[$label]['assertions']->count() !== 1 || $confirmed !== $passage
            || ! $reading->sourceRecord->is($heading->sourceRecord)
            || $reading->source_position !== $heading->source_position + 1
            || $heading->scripture_reference !== null
            || ! in_array(Str::lower(Str::squish($heading->title)), ['reading', 'bible reading'], true)) {
            return null;
        }

        $reference = $email->scripture_reference ?? $this->emailReadingPassage($email, allowChapterPrefix: true);
        $slide = $reading->scripture_reference;
        if ($reference === null || $slide === null || (! $this->scriptureResolver->sameContinuousReading($reference, $slide)
            && ! $this->scriptureResolver->sameContinuousReading($slide, $reference))) {
            return null;
        }

        return [$heading, $passage];
    }

    /**
     * Count even already matched readings when checking uniqueness. An exact
     * match elsewhere must not make a repeated passage look unambiguous.
     *
     * @param  list<array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>  $workingGroups
     * @return list<array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>
     */
    private function joinEquivalentPlanReadings(array $workingGroups): array
    {
        $emails = [];
        $slides = [];
        foreach ($workingGroups as $index => $group) {
            foreach ($group['assertions'] as $item) {
                if ($item->evidence_kind !== ChurchServiceEvidenceKind::Planned || $item->section_type !== ServiceSectionType::BibleReading) {
                    continue;
                }

                $reference = $item->scripture_reference ?? $this->emailReadingPassage($item, allowChapterPrefix: true);
                if ($reference === null) {
                    continue;
                }

                if ($item->sourceRecord->source === ChurchServiceSource::Email) {
                    $emails[$index] = $reference;
                } elseif ($item->sourceRecord->source === ChurchServiceSource::OpenLp) {
                    $slides[$index] = $reference;
                }
            }
        }

        $candidates = [];
        foreach ($emails as $email => $reference) {
            foreach ($slides as $slide => $passage) {
                if ($this->scriptureResolver->sameContinuousReading($reference, $passage)
                    || $this->scriptureResolver->sameContinuousReading($passage, $reference)) {
                    $candidates[$email][] = $slide;
                }
            }
        }

        $counts = array_count_values(array_merge(...array_values($candidates)));
        foreach ($candidates as $email => $matches) {
            $slide = $matches[0];
            if (count($matches) !== 1 || $counts[$slide] !== 1 || isset($slides[$email]) || isset($emails[$slide])) {
                continue;
            }

            // Never collapse two recorded occurrences or absorb a third plan.
            $items = [...$workingGroups[$slide]['assertions'], ...$workingGroups[$email]['assertions']];
            if (count($items) > 3 || count(array_filter($items, static fn (ChurchServiceItemAssertion $item): bool => $item->evidence_kind === ChurchServiceEvidenceKind::Planned)) !== 2) {
                continue;
            }

            $target = $workingGroups[$slide];
            $workingGroups[$slide] = [
                'assertions' => $items,
                'base_identity' => $target['base_identity'],
                'created_index' => $target['created_index'],
                'match_tier' => 1,
                'match_method' => 'equivalent_plan_reading',
            ];
            unset($workingGroups[$email]);
        }

        return array_values($workingGroups);
    }

    /**
     * Join a heard reading to the planned reading it is a different extent of.
     *
     * A detector names the passage it heard, which is often a part of the planned passage ("Job
     * 1:1-12" of "Job 1:1-22") or the whole chapter around it. Either way round it is the planned
     * reading, as long as neither side reads past the other: "Luke 18:40-50" against "Luke
     * 18:31-43" is a second reading. The removed item sync merged these; without it every such
     * pair projected twice.
     *
     * It runs after matching, so an exact reference always claims its own reading first, and it
     * only pairs a reading nothing planned matched with a planned reading nothing heard matched.
     * Where several planned readings lie inside one heard chapter, the heard reading joins the
     * first in plan order. Two plans are never joined this way: a plan names its passage exactly,
     * and a different one is a different reading.
     *
     * @param  list<array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>  $workingGroups
     * @return list<array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>
     */
    private function joinHeardReadingsToPlannedReadings(array $workingGroups): array
    {
        $readingOf = function (array $group, ChurchServiceEvidenceKind $kind): ?string {
            $assertions = $group['assertions'];

            foreach ($assertions as $assertion) {
                if ($assertion->evidence_kind !== $kind || $this->semanticType($assertion) !== 'scripture') {
                    return null;
                }
            }

            $reference = $assertions[0]->scripture_reference;

            return filled($reference) ? (string) $reference : null;
        };

        $planned = [];

        foreach ($workingGroups as $index => $group) {
            $reference = $readingOf($group, ChurchServiceEvidenceKind::Planned);

            if ($reference !== null) {
                $planned[$index] = $reference;
            }
        }

        foreach ($workingGroups as $index => $group) {
            $heard = $readingOf($group, ChurchServiceEvidenceKind::Observed);

            if ($heard === null) {
                continue;
            }

            foreach ($planned as $plannedIndex => $plannedReference) {
                if (! $this->scriptureResolver->referencesAgree($heard, $plannedReference)) {
                    continue;
                }

                $target = $workingGroups[$plannedIndex];
                $workingGroups[$plannedIndex] = [
                    'assertions' => [...$target['assertions'], ...$group['assertions']],
                    'base_identity' => $target['base_identity'],
                    'match_tier' => 1,
                    'match_method' => 'scripture_within',
                    'created_index' => $target['created_index'],
                ];
                unset($workingGroups[$index], $planned[$plannedIndex]);

                break;
            }
        }

        // Structured references have first claim. A label alone cannot disambiguate
        // repeated readings or competing plans for the same recorded passage.
        $labels = [];
        $exactOnly = [];
        $slideReadings = [];
        $recordings = [];
        foreach ($workingGroups as $index => $group) {
            $items = $group['assertions'];
            if (count($items) === 1 && ($label = $this->emailReadingPassage($items[0], allowReader: true)) !== null) {
                $labels[$index] = $label;
                $exactOnly[$index] = $this->emailReadingPassage($items[0]) === null;
            }
            $reference = $readingOf($group, ChurchServiceEvidenceKind::Observed);
            if ($reference !== null) {
                $recordings[$index] = $reference;
            } elseif (count($items) === 2 && $group['match_method'] === 'scripture_reference') {
                $bySource = collect($items)->keyBy(fn (ChurchServiceItemAssertion $item): string => $item->sourceRecord->source->value);
                $slide = $bySource->get(ChurchServiceSource::OpenLp->value);
                $heard = $bySource->get(ChurchServiceSource::Livestream->value);
                if ($slide !== null && $heard?->evidence_kind === ChurchServiceEvidenceKind::Observed
                    && $slide->scripture_reference !== null && $slide->scripture_reference === $heard->scripture_reference) {
                    $recordings[$index] = $slide->scripture_reference;
                    $slideReadings[$index] = true;
                }
            }
        }

        $candidates = [];
        foreach ($labels as $index => $label) {
            foreach ($recordings as $recorded => $passage) {
                $matches = $exactOnly[$index] || isset($slideReadings[$recorded])
                    ? $this->scriptureResolver->sameContinuousReading($label, $passage)
                    : $this->scriptureResolver->referencesAgree($label, $passage);
                if ($matches) {
                    $candidates[$index][] = $recorded;
                }
            }
        }
        $counts = array_count_values(array_merge(...array_values($candidates)));
        foreach ($candidates as $index => $matches) {
            if (count($matches) !== 1 || $counts[$matches[0]] !== 1) {
                continue;
            }
            $target = $matches[0];
            $recording = $workingGroups[$target];
            $workingGroups[$target] = [
                'assertions' => [...$recording['assertions'], $workingGroups[$index]['assertions'][0]],
                'base_identity' => $recording['base_identity'],
                'created_index' => $recording['created_index'],
                'match_method' => 'email_reading_passage',
                'match_tier' => 2,
            ];
            unset($workingGroups[$index]);
        }

        return array_values($workingGroups);
    }

    private function emailReadingPassage(ChurchServiceItemAssertion $item, bool $allowReader = false, bool $allowChapterPrefix = false): ?string
    {
        if ($item->sourceRecord->source !== ChurchServiceSource::Email
            || $item->section_type !== ServiceSectionType::BibleReading
            || $this->strongIdentity($item) !== null) {
            return null;
        }

        $pattern = '/^(?:main )?(?:bible )?(?:reading|verses from)\s*:?\s+((?:[123] )?[a-z]+ \d+(?::\d+)?(?:[-–](?:\d+:)?\d+)?)(?:\s+\([^()\d]*\))?$/iu';
        $title = Str::squish($item->title);
        if ($allowChapterPrefix) {
            $title = preg_replace('/ Ch\.\s*(?=\d)/i', ' ', $title) ?? $title;
        }
        if ($allowReader && ! preg_match($pattern, $title)) {
            // Do not treat an instruction or alternative as a reader's name.
            if (preg_match('/\b(?:not|no|or|maybe|possibly|optional|omit|cancelled|instead|unless|alternative)\b/i', $title) === 1) {
                return null;
            }

            $title = preg_replace('/ +[-–] [A-Z][a-z]+(?: [A-Z][a-z]*)?$/u', '', $title) ?? $title;
            $title = preg_replace('/^((?i:bible reading)) [A-Z][a-z]+ (?=[A-Z][a-z]+ \d)/u', '$1 ', $title) ?? $title;
            $title = preg_replace('/(?<=\d) *[-–] *(?=\d)/u', '-', $title) ?? $title;
        }
        if (! preg_match($pattern, $title, $matches)) {
            return null;
        }

        return $this->scriptureResolver->normalizeAll($matches[1]) !== null ? $matches[1] : null;
    }

    /**
     * Join a planned song the catalogue could not name to the song every witness has in its slot.
     *
     * An email names songs loosely ("NIP 'Come of fount of every blessing'") or leaves the choice
     * open ("Song – still to be chosen"), so catalogue resolution misses them and the song projected
     * twice: once as the email's unnamed line and once from the slides. Its slot is fixed by its
     * neighbours: the email songs either side, each matched to exactly one song in the witness, or
     * the end of the list when the line says it is the first, final or communion song. A recording
     * abstains for a communion or before-service song it has nothing for. When every witness
     * (OpenLP, a full livestream) has exactly one song in that slot, the same one, the line joins
     * it — but only if the line's own words fit that song or it named no song at all. A line that
     * names a different song ("Mary, did you know" where the slides have "Jesus, Joy of the Highest
     * Heaven") stays apart, because the plan changed and a reviewer should see that.
     *
     * @param  list<array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>  $workingGroups
     * @param  Collection<int, ChurchServiceSourceRecord>  $records
     * @return list<array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>
     */
    private function joinPlannedSongsToTheirSlots(array $workingGroups, Collection $records): array
    {
        $witnesses = $records->filter(fn (ChurchServiceSourceRecord $record): bool => $this->sourceProvesDimension($record, 'song_order'))->values();
        if ($witnesses->isEmpty()) {
            return $workingGroups;
        }

        $groupOf = $this->groupIndexByAssertion($workingGroups);
        $merges = [];

        foreach ($records->filter(fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Email) as $email) {
            $songs = $this->songAssertions($email);

            $plan = array_map(fn (ChurchServiceItemAssertion $item): int => $groupOf[spl_object_id($item)], $songs);
            foreach ($songs as $index => $song) {
                $own = $groupOf[spl_object_id($song)] ?? null;
                if ($own === null || count($workingGroups[$own]['assertions']) !== 1) {
                    continue;
                }
                // A bare name the catalogue resolved can still be ambiguous; a number cannot.
                $named = $this->strongIdentity($song) !== null;
                if ($named && preg_match('/\d/u', (string) ($song->source_title ?? $song->title)) === 1) {
                    continue;
                }

                $position = $this->songClaimPosition($song, $email);
                // A trailing placeholder needs a matched predecessor and exactly
                // one song left in every qualifying list.
                if (! $named && $index > 0 && $index === count($songs) - 1 && $this->delegatedSongChoice($song)) {
                    $position = 'last';
                }
                $slot = null;
                foreach ($witnesses as $witness) {
                    $heard = $this->songAssertions($witness);
                    $sequence = array_map(fn (ChurchServiceItemAssertion $item): int => $groupOf[spl_object_id($item)], $heard);
                    $candidate = $this->slotBetween(
                        $sequence,
                        isset($songs[$index - 1]) ? ($groupOf[spl_object_id($songs[$index - 1])] ?? null) : null,
                        isset($songs[$index + 1]) ? ($groupOf[spl_object_id($songs[$index + 1])] ?? null) : null,
                        $index === 0,
                        $index === count($songs) - 1,
                        $position,
                    );
                    if ($candidate === null && $named) {
                        $candidate = $this->adjacentSlot(
                            $sequence,
                            isset($songs[$index - 1]) ? ($groupOf[spl_object_id($songs[$index - 1])] ?? null) : null,
                            isset($songs[$index + 1]) ? ($groupOf[spl_object_id($songs[$index + 1])] ?? null) : null,
                        );
                    }
                    if ($candidate === null && $position === 'none'
                        && ($index === 0 || $index === count($songs) - 1)
                        && count($songs) >= 3 && count($songs) === count($heard)
                        && array_keys(array_diff_assoc($plan, $sequence)) === [$index]
                        && $this->sameEndTitle($song, $heard[$index])) {
                        $candidate = $sequence[$index];
                    }
                    // The stream was off for communion and before the service: a recording with
                    // nothing in that slot abstains rather than disagrees.
                    if ($candidate === null && $witness->source === ChurchServiceSource::Livestream
                        && in_array($position, ['communion', 'before_service'], true)) {
                        continue;
                    }
                    if ($candidate === null || ($slot !== null && $slot !== $candidate)) {
                        $slot = null;

                        break;
                    }
                    $slot = $candidate;
                }

                if ($slot === null
                    || isset($merges[$slot])
                    || collect($workingGroups[$slot]['assertions'])->contains(fn (ChurchServiceItemAssertion $item): bool => $item->sourceRecord->source === ChurchServiceSource::Email)) {
                    continue;
                }

                if ($named) {
                    if (! $this->namesWitnessedSongToo($song, $workingGroups[$slot]['assertions'])) {
                        continue;
                    }
                } elseif (! $this->plannedSongFitsSlot($song, $workingGroups[$slot]['assertions'])) {
                    if ($index === 0 || $index === count($songs) - 1 || $position !== 'none'
                        || ! $this->quotesUniqueRefrain($song, $workingGroups[$slot]['assertions'])) {
                        continue;
                    }
                    $workingGroups[$slot] = [
                        ...$workingGroups[$slot],
                        'match_method' => 'quoted_refrain',
                        'match_tier' => 3,
                    ];
                }

                $merges[$slot] = $own;
            }
        }

        foreach ($merges as $slot => $own) {
            $target = $workingGroups[$slot];
            $target['assertions'] = [...$target['assertions'], ...$workingGroups[$own]['assertions']];
            $workingGroups[$slot] = $target;
            unset($workingGroups[$own]);
        }

        return array_values($workingGroups);
    }

    /**
     * Join an email item that is not a song to the livestream section of the same type in its slot.
     *
     * The email lists every part of the service ("Prayer", "Sermon", "Children's talk – …") and the
     * recording names the same parts in its own words ("Opening prayer", the sermon's title), so no
     * title tier matches them and the projection showed each part twice. A run of such email items
     * lies between two neighbours that did match; the recording's unclaimed sections between the same
     * neighbours are their slot. An item joins when its stored section type occurs exactly once in
     * the run and exactly once in that slot of every full recording, the same section each time. Two
     * prayers in one slot, an untyped line, a type the slot lacks, or joins that would cross the
     * recording's order leave the items apart. Readings are left to
     * {@see self::joinHeardReadingsToPlannedReadings()}: an email reading often carries no reference
     * or a typo'd one, and joining by type alone would let it rename a reading of another passage.
     *
     * @param  list<array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>  $workingGroups
     * @param  Collection<int, ChurchServiceSourceRecord>  $records
     * @return list<array{assertions: list<ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>
     */
    private function joinPlannedItemsToTheirSlots(array $workingGroups, Collection $records): array
    {
        $witnesses = $records
            ->filter(fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Livestream && $this->sourceProvesDimension($record, 'song_order'))
            ->values();
        if ($witnesses->isEmpty()) {
            return $workingGroups;
        }

        $groupOf = $this->groupIndexByAssertion($workingGroups);
        $hasEmail = fn (int $group): bool => collect($workingGroups[$group]['assertions'])
            ->contains(fn (ChurchServiceItemAssertion $item): bool => $item->sourceRecord->source === ChurchServiceSource::Email);
        $isLooseItem = fn (ChurchServiceItemAssertion $item): bool => count($workingGroups[$groupOf[spl_object_id($item)]]['assertions']) === 1
            && $this->semanticType($item) !== 'song';
        $merges = [];

        foreach ($records->filter(fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Email) as $email) {
            $items = $this->orderedAssertions($email)->values()->all();
            $count = count($items);
            $offStream = [];
            foreach ($this->songAssertions($email) as $song) {
                if ($this->songClaimPosition($song, $email) === 'communion') {
                    $offStream[$groupOf[spl_object_id($song)]] = true;
                }
            }

            for ($start = 0; $start < $count; $start++) {
                if (! $isLooseItem($items[$start])) {
                    continue;
                }
                $end = $start;
                while ($end < $count && $isLooseItem($items[$end])) {
                    $end++;
                }
                $run = array_slice($items, $start, $end - $start);
                $previous = $start > 0 ? $groupOf[spl_object_id($items[$start - 1])] : null;
                $next = $end < $count ? $groupOf[spl_object_id($items[$end])] : null;
                $start = $end;

                if ($previous === null && $next === null) {
                    continue;
                }

                $typesInRun = array_count_values(array_filter(array_map(fn (ChurchServiceItemAssertion $item): ?string => $this->plannedSectionType($item), $run)));
                $runJoins = [];
                $sequences = [];

                foreach ($run as $item) {
                    $type = $this->plannedSectionType($item);
                    if ($type === null || $typesInRun[$type] !== 1) {
                        continue;
                    }

                    $slot = null;
                    foreach ($witnesses as $witness) {
                        $sequence = $sequences[$witness->id] ??= array_map(fn (ChurchServiceItemAssertion $section): int => $groupOf[spl_object_id($section)], $this->orderedAssertions($witness)->values()->all());
                        $at = function (?int $group, int $default) use ($sequence, $offStream): ?int {
                            $hits = $group === null ? [] : array_keys($sequence, $group, true);
                            // The communion song, sung after the stream ended, bounds nothing it shows.
                            if ($group === null || ($hits === [] && isset($offStream[$group]))) {
                                return $default;
                            }

                            return count($hits) === 1 ? $hits[0] : null;
                        };
                        $low = $at($previous, -1);
                        $high = $at($next, count($sequence));
                        $candidates = [];
                        if ($low !== null && $high !== null && $low < $high) {
                            foreach (array_slice($sequence, $low + 1, $high - $low - 1) as $group) {
                                $section = $workingGroups[$group]['assertions'][0];
                                if (! $hasEmail($group) && $this->plannedSectionType($section) === $type) {
                                    $candidates[$group] = $section;
                                }
                            }
                        }
                        $candidate = count($candidates) === 1 ? array_key_first($candidates) : null;
                        if ($candidate === null || ($slot !== null && $slot !== $candidate)) {
                            $slot = null;

                            break;
                        }
                        $slot = $candidate;
                    }

                    if ($slot !== null && ! isset($merges[$slot])) {
                        $runJoins[$slot] = $groupOf[spl_object_id($item)];
                    }
                }

                // The run's joins must keep the recording's order, or the join itself manufactures an inversion.
                foreach ($sequences as $sequence) {
                    $positions = array_map(fn (int $slot): int|false => array_search($slot, $sequence, true), array_keys($runJoins));
                    $sorted = $positions;
                    sort($sorted);
                    if ($positions !== $sorted) {
                        $runJoins = [];
                    }
                }
                $merges += $runJoins;
            }
        }

        foreach ($merges as $slot => $own) {
            $target = $workingGroups[$slot];
            $target['assertions'] = [...$target['assertions'], ...$workingGroups[$own]['assertions']];
            $workingGroups[$slot] = $target;
            unset($workingGroups[$own]);
        }

        return array_values($workingGroups);
    }

    /**
     * The section type an item states for itself, or null when it states none a slot join can rely on.
     * Only the stored type counts: inferring one from the title would let the email's untyped line
     * win the joined row's section type, which the email's authority over that field would allow.
     * Songs and readings have joins of their own.
     */
    private function plannedSectionType(ChurchServiceItemAssertion $item): ?string
    {
        $type = $item->section_type;

        return $type === null || in_array($type, [ServiceSectionType::Other, ServiceSectionType::Song, ServiceSectionType::BibleReading], true) ? null : $type->value;
    }

    /**
     * The one witness group between two neighbours, or at a list end a position label anchors.
     *
     * @param  list<?int>  $sequence  The witness's songs, as group indexes, in order.
     */
    private function slotBetween(array $sequence, ?int $previous, ?int $next, bool $firstClaim, bool $lastClaim, string $position): ?int
    {
        $at = function (?int $group) use ($sequence): ?int {
            $hits = array_keys($sequence, $group, true);

            return $group !== null && count($hits) === 1 ? $hits[0] : null;
        };
        $count = count($sequence);

        $low = match (true) {
            $previous !== null => $at($previous),
            $firstClaim && $position === 'first' => -1,
            $firstClaim && $lastClaim && $position === 'last' => $count - 2,
            default => null,
        };
        $high = match (true) {
            $next !== null => $at($next),
            $lastClaim && in_array($position, ['last', 'communion'], true) => $count,
            $firstClaim && $position === 'first' => 1,
            default => null,
        };

        if ($low === null || $high === null || $high - $low !== 2) {
            return null;
        }

        return $sequence[$low + 1] ?? null;
    }

    private function differentHymnNumbers(ChurchServiceItemAssertion $left, ChurchServiceItemAssertion $right): bool
    {
        $a = Song::praiseNumberFromTitle($left->source_title) ?? Song::praiseNumberFromTitle($left->title);
        $b = Song::praiseNumberFromTitle($right->source_title) ?? Song::praiseNumberFromTitle($right->title);

        return $a !== null && $b !== null && Song::normalisePraiseNumber($a) !== Song::normalisePraiseNumber($b);
    }

    /**
     * With no outside anchor, require the whole title in order. Allow a single letter
     * in one long word ("Savior"/"Saviour", "found"/"fount"), never a number or a short word.
     */
    private function sameEndTitle(ChurchServiceItemAssertion $plan, ChurchServiceItemAssertion $witness): bool
    {
        if ($this->strongIdentity($witness) === null) {
            return false;
        }

        $words = static function (string $title): array {
            $title = preg_replace('/\s+(?:\([^()]*\)|\[[^\]]+\]\(https?:\/\/\S*)$/u', '', $title) ?? $title;
            $key = preg_replace('/^(?:song |hymn )?(?:nip )?/', '', Song::matchKey($title)) ?? '';

            return explode(' ', $key);
        };
        $left = $words($plan->source_title ?? $plan->title);
        $right = $words($witness->title);
        if (count($left) < 4 || count($left) !== count($right)) {
            return false;
        }

        $differences = array_diff_assoc($left, $right);
        if ($differences === []) {
            return true;
        }
        $index = array_key_first($differences);

        return count($differences) === 1
            && preg_match('/^[a-z]{5,}$/', $left[$index]) === 1
            && preg_match('/^[a-z]{5,}$/', $right[$index]) === 1
            && levenshtein($left[$index], $right[$index]) === 1;
    }

    /**
     * Whether a planned song line fits the witnessed song: it names no song (a placeholder), its
     * hymn number is that song's, or its words share at least two significant words with the song's
     * title or alternate title — or all of them, for a one-word title.
     *
     * @param  list<ChurchServiceItemAssertion>|Collection<int, ChurchServiceItemAssertion>  $witnessed
     */
    private function plannedSongFitsSlot(ChurchServiceItemAssertion $planned, array|Collection $witnessed): bool
    {
        if (collect($witnessed)->contains(fn (ChurchServiceItemAssertion $item): bool => $this->differentHymnNumbers($planned, $item))) {
            return false;
        }

        $witnessed = collect($witnessed)->filter(fn (ChurchServiceItemAssertion $item): bool => $item->sourceRecord->source !== ChurchServiceSource::Email
            && $this->strongIdentity($item) !== null
            && str_starts_with((string) $this->strongIdentity($item), 'song:'));
        if ($witnessed->isEmpty()) {
            return false;
        }

        $line = (string) ($planned->source_title ?? $planned->title);
        if (preg_match('/\b(?:to be (?:chosen|confirmed|decided|announced)|still to be|chosen by|tb[acd])\b/iu', $line) === 1) {
            return true;
        }

        if ($this->delegatedSongChoice($planned)) {
            return $witnessed->contains(fn (ChurchServiceItemAssertion $item): bool => $item->sourceRecord->source === ChurchServiceSource::Livestream
                && $this->livestreamProvesSongDimensions($item->sourceRecord));
        }

        $songs = Song::query()->whereKey($witnessed->pluck('song_id')->filter()->unique()->all())->get(['id', 'title', 'alternate_title', 'praise_number']);
        $titles = [...$witnessed->pluck('title')->all(), ...$songs->pluck('title')->all(), ...$songs->pluck('alternate_title')->filter()->all()];

        preg_match_all('/\d{1,4}/', $line, $numbers);
        $praiseNumbers = $songs->pluck('praise_number')->filter()->map(fn (string $number): string => ltrim($number, '0'))->all();
        foreach ($titles as $title) {
            if (preg_match('/#0*(\d{1,4})\b/', (string) $title, $match) === 1) {
                $praiseNumbers[] = $match[1];
            }
        }
        if (array_intersect(array_map(fn (string $number): string => ltrim($number, '0'), $numbers[0]), $praiseNumbers) !== []) {
            return true;
        }

        $words = $this->significantWords($line);
        if ($words === []) {
            // Nothing but a label is a placeholder; a bare number naming another hymn is not.
            return $numbers[0] === [];
        }

        foreach ($titles as $title) {
            $other = $this->significantWords((string) $title);
            $shared = array_intersect($words, $other);
            if (count($shared) >= 2 || ($shared !== [] && $words === $other)) {
                return true;
            }
        }

        return false;
    }

    private function delegatedSongChoice(ChurchServiceItemAssertion $song): bool
    {
        return preg_match('/^\s*(?:(?:closing|final|last)\s+)?(?:hymn|song)\s*[:–—-]?\s*\p{L}+\s+to choose\s*$/iu', $song->source_title ?? $song->title) === 1;
    }

    /**
     * The witnessed song beside one matched neighbour: just after the email's previous song, or just
     * before its next one. Used only for a song the email named, where the name is the evidence.
     *
     * @param  list<?int>  $sequence
     */
    private function adjacentSlot(array $sequence, ?int $previous, ?int $next): ?int
    {
        $at = function (?int $group) use ($sequence): ?int {
            $hits = array_keys($sequence, $group, true);

            return $group !== null && count($hits) === 1 ? $hits[0] : null;
        };
        $after = ($found = $at($previous)) === null ? null : ($sequence[$found + 1] ?? null);
        $before = ($found = $at($next)) === null || $found === 0 ? null : $sequence[$found - 1];
        if ($after !== null && $before !== null && $after !== $before) {
            return null;
        }

        return $after ?? $before;
    }

    /**
     * Whether an email line the catalogue resolved by a bare name also names the song witnessed in
     * its slot. “Bless the Lord O my soul” is one song's exact title and another's first line; the
     * resolver takes the exact title, the slides and recording show which one was sung. The line's
     * words (without labels, “NIP” or notes) must be the witnessed song's title, alternate title or
     * first line, or begin it, and run to at least three words.
     *
     * @param  list<ChurchServiceItemAssertion>|Collection<int, ChurchServiceItemAssertion>  $witnessed
     */
    private function namesWitnessedSongToo(ChurchServiceItemAssertion $planned, array|Collection $witnessed): bool
    {
        $line = (string) ($planned->source_title ?? $planned->title);
        $line = preg_replace('/\([^()]*\)/u', ' ', $line) ?? $line;
        $line = preg_replace('/^\s*(?:(?:song|hymn)\s*:\s*)?(?:NIP\s+)?/iu', '', $line) ?? $line;
        $words = Song::matchKey($line);
        if (count(explode(' ', $words)) < 3) {
            return false;
        }

        $ids = collect($witnessed)
            ->filter(fn (ChurchServiceItemAssertion $item): bool => $item->sourceRecord->source !== ChurchServiceSource::Email && $item->song_id !== null)
            ->pluck('song_id')
            ->unique()
            ->values();
        if ($ids->count() !== 1 || $ids->first() === $planned->song_id) {
            return false;
        }

        $song = Song::query()->whereKey($ids->first())->first(['id', 'title', 'alternate_title', 'first_line_key']);
        foreach ([$song?->title, $song?->alternate_title, $song?->first_line_key] as $name) {
            $key = Song::matchKey((string) $name);
            if ($key !== '' && ($key === $words || str_starts_with($key, $words.' '))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A plan may quote the refrain instead of the first line. Only consult the rest
     * of the catalogue after the witnessed song repeats that complete line.
     *
     * @param  list<ChurchServiceItemAssertion>  $witnesses
     */
    private function quotesUniqueRefrain(ChurchServiceItemAssertion $plan, array $witnesses): bool
    {
        $line = trim($plan->source_title ?? $plan->title);
        if (! preg_match('/^NIP\s+[‘\x27"]([\pL ,.!?–-]+)[’\x27"]$/iu', $line, $match)) {
            return false;
        }

        $phrase = Song::matchKey($match[1]);
        $id = $witnesses[0]->song_id;
        if (count(explode(' ', $phrase)) < 6 || $id === null
            || ! array_all($witnesses, fn (ChurchServiceItemAssertion $item): bool => $item->song_id === $id
                && Song::praiseNumberFromTitle($item->title) === null && Song::praiseNumberFromTitle($item->source_title) === null)) {
            return false;
        }

        $song = Song::query()->whereNull('praise_number')->find($id, ['id', 'lyrics_plain']);
        if ($song === null) {
            return false;
        }

        $occurrences = static function (?string $lyrics) use ($phrase): int {
            $lines = preg_split('/\R/u', (string) $lyrics) ?: [];

            return count(array_keys(array_map(Song::matchKey(...), $lines), $phrase, true));
        };
        if ($occurrences($song->lyrics_plain) < 2) {
            return false;
        }

        foreach (Song::query()->whereKeyNot($song->id)->select(['title', 'alternate_title', 'lyrics_plain'])->cursor() as $other) {
            if ($occurrences($other->lyrics_plain) > 0
                || Song::matchKey($other->title) === $phrase
                || Song::matchKey((string) $other->alternate_title) === $phrase) {
                return false;
            }
        }

        return true;
    }

    /**
     * A title's words that can tell one song from another: no position labels, notes in
     * brackets, hymnbook markers, numbers or short connecting words.
     *
     * @return list<string>
     */
    private function significantWords(string $text): array
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[\(\[][^\)\]]*[\)\]]/u', ' ', $text) ?? $text;
        $text = preg_replace('/^\s*(?:>\s*)?(?:(?:the\s+)?(?:final|closing|last|concluding|opening|first|communion)\s+)?(?:hymn|song)\b(?:\s+for\s+(?:sunday\s+)?(?:morning|evening)(?:\s+service)?)?/u', ' ', $text) ?? $text;
        $text = str_replace(['’', "'"], '', $text);
        $words = preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = ['the', 'and', 'for', 'you', 'your', 'our', 'with', 'are', 'his', 'her', 'its', 'from', 'that', 'this', 'who', 'all', 'but', 'not',
            'have', 'has', 'nip', 'new', 'song', 'songs', 'hymn', 'hymns', 'final', 'closing', 'opening', 'communion', 'praise', 'tune', 'version'];
        $words = array_values(array_unique(array_filter($words, fn (string $word): bool => mb_strlen($word) >= 3 && ! in_array($word, $stop, true))));
        sort($words);

        return $words;
    }

    /**
     * Group index of every assertion, by object identity: an assertion belongs to one group.
     *
     * @template TKey of array-key
     *
     * @param  iterable<TKey, array{assertions: list<ChurchServiceItemAssertion>|Collection<int, ChurchServiceItemAssertion>}>  $groups
     * @return array<int, TKey>
     */
    private function groupIndexByAssertion(iterable $groups): array
    {
        $index = [];
        foreach ($groups as $key => $group) {
            foreach ($group['assertions'] as $assertion) {
                $index[spl_object_id($assertion)] = $key;
            }
        }

        return $index;
    }

    /**
     * A song in the service's song list. “Happy Birthday” is sung for whoever has a birthday, never
     * planned, and carries no catalogue identity; counting it made an agreeing plan look incomplete.
     */
    private function isServiceSong(ChurchServiceItemAssertion $assertion): bool
    {
        return $this->semanticType($assertion) === 'song'
            && ! ($assertion->song_id === null && preg_match('/\bbirthday\b/iu', (string) ($assertion->source_title ?? $assertion->title)) === 1);
    }

    /** @return list<ChurchServiceItemAssertion> */
    private function songAssertions(ChurchServiceSourceRecord $record): array
    {
        return array_values($this->orderedAssertions($record)
            ->filter(fn (ChurchServiceItemAssertion $assertion): bool => $this->isServiceSong($assertion))
            ->all());
    }

    /**
     * Whether two strong identities are both songs naming one hymn whose catalogue
     * rows disagree only about the praise number. Surfaced as its own match method
     * so the underlying catalogue duplication stays visible in projection evidence
     * rather than being silently absorbed.
     */
    private function sameSongIgnoringPraiseNumber(string $left, string $right): bool
    {
        if (! str_starts_with($left, 'song:') || ! str_starts_with($right, 'song:')) {
            return false;
        }

        return Song::sameHymnIgnoringPraiseNumber(
            Str::after($left, 'song:'),
            Str::after($right, 'song:'),
        );
    }

    private function sameNormalizedTitle(
        ChurchServiceItemAssertion $left,
        ChurchServiceItemAssertion $right,
    ): bool {
        $leftTitle = $this->normalizedTitle($left);
        $rightTitle = $this->normalizedTitle($right);

        return $leftTitle !== '' && $leftTitle === $rightTitle;
    }

    private function anchoredTitleCompatibility(
        ChurchServiceItemAssertion $left,
        ChurchServiceItemAssertion $right,
    ): bool {
        if ($left->evidence_kind !== ChurchServiceEvidenceKind::Planned
            || $right->evidence_kind !== ChurchServiceEvidenceKind::Planned
            || $left->sourceRecord->source === $right->sourceRecord->source
        ) {
            return false;
        }

        $sources = collect([$left->sourceRecord->source, $right->sourceRecord->source])
            ->map(fn (ChurchServiceSource $source): string => $source->value)
            ->sort()
            ->values()
            ->all();

        if ($sources !== [ChurchServiceSource::Email->value, ChurchServiceSource::OpenLp->value]) {
            return false;
        }

        $leftTokens = $this->titleTokens($left);
        $rightTokens = $this->titleTokens($right);
        $overlap = array_intersect($leftTokens, $rightTokens);

        return $overlap !== []
            && $left->source_position === $right->source_position;
    }

    private function anchoredPositionCompatibility(
        ChurchServiceItemAssertion $left,
        ChurchServiceItemAssertion $right,
    ): bool {
        if ($left->source_position !== $right->source_position) {
            return false;
        }

        if (filled($left->normalized_title) && filled($right->normalized_title)) {
            return false;
        }

        $leftWindow = $left->metadata['anchor_window'] ?? null;
        $rightWindow = $right->metadata['anchor_window'] ?? null;

        return is_string($leftWindow) && $leftWindow !== '' && $leftWindow === $rightWindow;
    }

    /** @return list<string> */
    private function titleTokens(ChurchServiceItemAssertion $assertion): array
    {
        $tokens = preg_split('/\s+/u', $this->normalizedTitle($assertion), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($tokens) ? $tokens : [];
    }

    private function normalizedTitle(ChurchServiceItemAssertion $assertion): string
    {
        return Str::of((string) ($assertion->normalized_title ?? $assertion->title))
            ->lower()
            ->squish()
            ->value();
    }

    private function semanticType(ChurchServiceItemAssertion $assertion): string
    {
        if ($this->strongIdentity($assertion) !== null && str_starts_with((string) $this->strongIdentity($assertion), 'song:')) {
            return 'song';
        }

        if ($this->strongIdentity($assertion) !== null) {
            return 'scripture';
        }

        $sectionType = $assertion->section_type?->value;
        if ($sectionType === 'song') {
            return 'song';
        }

        if ($sectionType === 'bible_reading') {
            return 'scripture';
        }

        if (($sectionType === null || $sectionType === 'other') && $this->namesCommunionSong($assertion)) {
            return 'song';
        }

        $type = Str::of((string) $assertion->type)->lower()->squish()->value();

        return match ($type) {
            'song', 'songs' => 'song',
            'bible', 'bibles', 'scripture', 'scriptures' => 'scripture',
            default => $sectionType !== null && $sectionType !== 'other'
                ? "section:{$sectionType}"
                : "type:{$type}",
        };
    }

    /**
     * A plan line labelled for communion that names a song by number or as “NIP”: “Communion – NIP
     * ‘Behold the Lamb’”, “Communion: 1118 …”, “Communion song – 430 …”. The email extraction keeps
     * the shorter labels as custom items, so the song they name would otherwise never meet the
     * slides' copy of it. A label naming no song (“Communion – led by David”) stays an item.
     */
    private function namesCommunionSong(ChurchServiceItemAssertion $assertion): bool
    {
        return $assertion->sourceRecord->source === ChurchServiceSource::Email
            && preg_match(self::COMMUNION_SONG_LINE, (string) ($assertion->source_title ?? $assertion->title)) === 1;
    }

    private function strongIdentity(ChurchServiceItemAssertion $assertion): ?string
    {
        if (filled($assertion->song_canonical_key)) {
            return 'song:'.Str::of((string) $assertion->song_canonical_key)->lower()->squish()->value();
        }

        if (filled($assertion->normalized_scripture_key)) {
            return 'scripture:'.Str::of((string) $assertion->normalized_scripture_key)->lower()->squish()->value();
        }

        if (filled($assertion->scripture_reference)) {
            return 'scripture:'.Str::of((string) $assertion->scripture_reference)->lower()->squish()->value();
        }

        $stableKey = $assertion->metadata['source_stable_key'] ?? null;

        return is_string($stableKey) && $stableKey !== '' ? 'stable:'.mb_strtolower($stableKey) : null;
    }

    private function baseIdentity(ChurchServiceItemAssertion $assertion): string
    {
        $strongIdentity = $this->strongIdentity($assertion);

        if ($strongIdentity !== null) {
            return $this->boundedIdentity($strongIdentity);
        }

        return $this->boundedIdentity(mb_strtolower("{$assertion->type}:{$this->normalizedTitle($assertion)}"));
    }

    /** @param list<ChurchServiceItemAssertion> $assertions */
    private function groupBaseIdentity(array $assertions): string
    {
        foreach ($assertions as $assertion) {
            $identity = $this->strongIdentity($assertion);

            if ($identity !== null) {
                return $this->boundedIdentity($identity);
            }
        }

        return $this->baseIdentity($assertions[0]);
    }

    /**
     * Bound an identity to the column that has to store it.
     *
     * A base identity is composed from a title, song key or scripture reference,
     * none of which is length-limited, and the result is written to
     * `church_service_items.canonical_identity` — a `varchar(255)`. The 2026-08-11
     * Email staging run lost a whole service to that mismatch: a conversational
     * note was parsed as an order of service, one 265-character line became an
     * item title, and the insert failed after the service's run had begun.
     *
     * Truncating alone would trade a crash for something worse, because two long
     * titles sharing a prefix would collapse into one identity and project as the
     * same item. The digest keeps them distinct while the retained prefix keeps
     * the identity readable in a census or conflict report, and hashing the whole
     * input keeps it stable across runs — identities are matched between
     * revisions, so a value that changed per run would break idempotency.
     */
    private function boundedIdentity(string $identity): string
    {
        if (mb_strlen($identity) <= self::MaxBaseIdentityLength) {
            return $identity;
        }

        return mb_substr($identity, 0, self::MaxBaseIdentityLength - 33)
            .'~'.substr(hash('sha256', $identity), 0, 32);
    }

    private function strongerMatchMethod(string $current, string $incoming): string
    {
        $methods = [
            'song_identity' => 1,
            'scripture_reference' => 1,
            'scripture_within' => 1,
            'hymn_number' => 2,
            'normalized_title' => 2,
            'anchored_title' => 3,
            'anchored_position' => 4,
            'sole_source' => 5,
        ];

        return ($methods[$incoming] ?? 5) < ($methods[$current] ?? 5) ? $incoming : $current;
    }

    /**
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>  $groups
     * @return list<string>
     */
    private function orderedGroupIdentities(array $groups): array
    {
        $order = $this->recordingAndPlanOrder($groups);
        $fixed = [];
        $anchors = [];
        $lines = [];

        foreach ($order as $identity) {
            $items = $groups[$identity]['assertions'];
            $emails = $items->filter(fn (ChurchServiceItemAssertion $item): bool => $item->sourceRecord->source === ChurchServiceSource::Email);
            if ($emails->count() === $items->count()) {
                $lines[$identity] = [count($fixed), $emails];

                continue;
            }

            foreach ($emails as $email) {
                $anchors[$this->sourceRecordKey($email->sourceRecord)][] = [$email->source_position, count($fixed)];
            }
            $fixed[] = $identity;
        }

        if ($lines === [] || $anchors === []) {
            return $order;
        }

        /*
         * OpenLP positions take precedence, so a welcome with no slide can land after every
         * song (1280). Bound its gap using all shared items in the same email. Keep the old
         * gap when the anchors disagree or the line is already within bounds.
         */
        $gaps = array_fill(0, count($fixed) + 1, []);
        foreach ($lines as $identity => [$gap, $emails]) {
            $first = 0;
            $last = count($fixed);
            foreach ($emails as $email) {
                foreach ($anchors[$this->sourceRecordKey($email->sourceRecord)] ?? [] as [$position, $index]) {
                    if ($position < $email->source_position) {
                        $first = max($first, $index + 1);
                    } elseif ($position > $email->source_position) {
                        $last = min($last, $index);
                    }
                }
            }
            if ($first <= $last) {
                $gap = max($first, min($gap, $last));
            }
            $gaps[$gap][] = $identity;
        }

        $ordered = [];
        foreach ($fixed as $index => $identity) {
            $ordered = [...$ordered, ...$gaps[$index], $identity];
        }

        return [...$ordered, ...$gaps[count($fixed)]];
    }

    /**
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>  $groups
     * @return list<string>
     */
    private function recordingAndPlanOrder(array $groups): array
    {
        $observed = array_keys(array_filter(
            $groups,
            fn (array $group): bool => $this->hasEvidenceKind($group['assertions'], ChurchServiceEvidenceKind::Observed),
        ));
        $timedObserved = array_values(array_filter(
            $observed,
            fn (string $identity): bool => $this->observedStart($groups[$identity]['assertions']) !== null,
        ));
        $untimedObserved = array_values(array_diff($observed, $timedObserved));
        usort($timedObserved, fn (string $left, string $right): int => $this->compareObservedGroups($groups[$left], $groups[$right], $left, $right));
        usort($untimedObserved, fn (string $left, string $right): int => $this->comparePlanGroups($groups[$left], $groups[$right], $left, $right, useLivestreamPosition: true));
        $observedOrder = [...$timedObserved, ...$untimedObserved];

        $plannedOrder = array_keys(array_filter(
            $groups,
            fn (array $group): bool => $this->hasEvidenceKind($group['assertions'], ChurchServiceEvidenceKind::Planned),
        ));
        usort($plannedOrder, fn (string $left, string $right): int => $this->comparePlanGroups($groups[$left], $groups[$right], $left, $right));

        if ($observedOrder === []) {
            return $plannedOrder === [] ? $this->createdGroupOrder($groups) : $plannedOrder;
        }

        $observedIndexes = array_flip($observedOrder);
        $buckets = array_fill(0, count($observedOrder) + 1, []);

        foreach ($plannedOrder as $index => $identity) {
            if (isset($observedIndexes[$identity])) {
                continue;
            }

            /*
             * Plan order ranks every group with a slide before every group only the email
             * lists, so it does not order the slides' last song against the email's welcome:
             * the unrecorded communion song took the recorded welcome as its next neighbour and
             * led the service. Where the item shares a plan with recorded items, its neighbours
             * are those that plan puts before and after it.
             */
            [$previousObservedIndex, $nextObservedIndex] = $this->observedNeighboursInSharedPlan($groups[$identity], $groups, $observedOrder);

            if ($previousObservedIndex === null && $nextObservedIndex === null) {
                for ($cursor = $index - 1; $cursor >= 0; $cursor--) {
                    if (isset($observedIndexes[$plannedOrder[$cursor]])) {
                        $previousObservedIndex = $observedIndexes[$plannedOrder[$cursor]];
                        break;
                    }
                }

                for ($cursor = $index + 1, $count = count($plannedOrder); $cursor < $count; $cursor++) {
                    if (isset($observedIndexes[$plannedOrder[$cursor]])) {
                        $nextObservedIndex = $observedIndexes[$plannedOrder[$cursor]];
                        break;
                    }
                }
            }

            $bucket = $nextObservedIndex
                ?? ($previousObservedIndex === null ? 0 : $previousObservedIndex + 1);
            $buckets[$bucket][] = $identity;
        }

        $ordered = [];

        foreach ($observedOrder as $index => $identity) {
            $ordered = [...$ordered, ...$buckets[$index], $identity];
        }

        return [...$ordered, ...$buckets[count($observedOrder)]];
    }

    /**
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}>  $groups
     * @return list<string>
     */
    private function createdGroupOrder(array $groups): array
    {
        uasort($groups, static fn (array $left, array $right): int => $left['created_index'] <=> $right['created_index']);

        return array_keys($groups);
    }

    /** @param Collection<int, ChurchServiceItemAssertion> $assertions */
    private function hasEvidenceKind(Collection $assertions, ChurchServiceEvidenceKind $kind): bool
    {
        return $assertions->contains(fn (ChurchServiceItemAssertion $assertion): bool => $assertion->evidence_kind === $kind);
    }

    /**
     * @param  array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}  $left
     * @param  array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}  $right
     */
    private function compareObservedGroups(array $left, array $right, string $leftIdentity, string $rightIdentity): int
    {
        $leftStart = $this->observedStart($left['assertions']);
        $rightStart = $this->observedStart($right['assertions']);

        if ($leftStart !== $rightStart) {
            return $leftStart <=> $rightStart;
        }

        return strcmp($leftIdentity, $rightIdentity);
    }

    /**
     * @param  array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}  $left
     * @param  array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}  $right
     */
    private function comparePlanGroups(
        array $left,
        array $right,
        string $leftIdentity,
        string $rightIdentity,
        bool $useLivestreamPosition = false,
    ): int {
        $sources = [ChurchServiceSource::OpenLp, ChurchServiceSource::Email];

        /*
         * The recording is the authority on what happened in what order, so untimed observed
         * items follow its section order first; plan positions only break ties. Ranking the plan
         * first sent every item the plan lacked to the end (service 529, 2026-12-10).
         */
        if ($useLivestreamPosition) {
            array_unshift($sources, ChurchServiceSource::Livestream);
        }

        foreach ($sources as $source) {
            $kind = $source === ChurchServiceSource::Livestream ? ChurchServiceEvidenceKind::Observed : ChurchServiceEvidenceKind::Planned;
            $leftPosition = $this->sourcePosition($left['assertions'], $source, $kind);
            $rightPosition = $this->sourcePosition($right['assertions'], $source, $kind);

            if ($leftPosition === $rightPosition) {
                continue;
            }

            if ($leftPosition === null) {
                return 1;
            }

            if ($rightPosition === null) {
                return -1;
            }

            return $leftPosition <=> $rightPosition;
        }

        return strcmp($leftIdentity, $rightIdentity);
    }

    /**
     * The last recorded item a shared plan puts before this one and the first it puts after, as
     * indexes into the recorded order. Each recorded item is compared in the first plan both
     * appear in, slides before email, matching {@see self::comparePlanGroups()}.
     *
     * @param  array{assertions: Collection<int, ChurchServiceItemAssertion>}  $group
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>}>  $groups
     * @param  list<string>  $observedOrder
     * @return array{0: ?int, 1: ?int}
     */
    private function observedNeighboursInSharedPlan(array $group, array $groups, array $observedOrder): array
    {
        $previous = null;
        $next = null;
        foreach ($observedOrder as $observedIndex => $identity) {
            foreach ([ChurchServiceSource::OpenLp, ChurchServiceSource::Email] as $source) {
                $own = $this->sourcePosition($group['assertions'], $source, ChurchServiceEvidenceKind::Planned);
                $other = $this->sourcePosition($groups[$identity]['assertions'], $source, ChurchServiceEvidenceKind::Planned);
                if ($own === null || $other === null || $own === $other) {
                    continue;
                }
                if ($other < $own) {
                    $previous = max($previous ?? -1, $observedIndex);
                } else {
                    $next = min($next ?? PHP_INT_MAX, $observedIndex);
                }

                break;
            }
        }

        return [$previous, $next];
    }

    /** @param Collection<int, ChurchServiceItemAssertion> $assertions */
    private function sourcePosition(Collection $assertions, ChurchServiceSource $source, ChurchServiceEvidenceKind $kind): ?int
    {
        $positions = $assertions
            ->filter(fn (ChurchServiceItemAssertion $assertion): bool => $assertion->evidence_kind === $kind
                && $assertion->sourceRecord->source === $source)
            ->pluck('source_position')
            ->map(fn (mixed $position): int => (int) $position)
            ->sort()
            ->values();

        return $positions->first();
    }

    /** @param Collection<int, ChurchServiceItemAssertion> $assertions */
    private function observedStart(Collection $assertions): ?float
    {
        $starts = $assertions
            ->filter(fn (ChurchServiceItemAssertion $assertion): bool => $assertion->evidence_kind === ChurchServiceEvidenceKind::Observed)
            ->pluck('start_seconds')
            ->filter(fn (mixed $value): bool => $value !== null)
            ->map(fn (mixed $value): float => (float) $value)
            ->sort()
            ->values();

        return $starts->first();
    }

    /**
     * @param  array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string, match_tier: int, match_method: string, created_index: int}  $group
     * @return array<string, mixed>
     */
    private function projectItem(array $group, string $canonicalIdentity): array
    {
        $assertions = $group['assertions'];
        $selected = $this->fieldWinner($assertions, 'title')
            ?? $assertions->sortBy(fn (ChurchServiceItemAssertion $assertion): string => $this->assertionOrder($assertion))->firstOrFail();
        $typeWinner = $this->fieldWinner($assertions, 'type');
        $type = $typeWinner instanceof ChurchServiceItemAssertion ? $typeWinner->type : $selected->type;
        $sectionType = $this->fieldWinner($assertions, 'section_type')?->section_type?->value;
        $sourceTitle = $this->fieldWinner($assertions, 'source_title')?->source_title;
        $planned = $this->hasEvidenceKind($assertions, ChurchServiceEvidenceKind::Planned);
        $observed = $this->hasEvidenceKind($assertions, ChurchServiceEvidenceKind::Observed);
        $manual = $this->hasEvidenceKind($assertions, ChurchServiceEvidenceKind::Manual);
        $observedAssertion = $assertions
            ->filter(fn (ChurchServiceItemAssertion $assertion): bool => $assertion->evidence_kind === ChurchServiceEvidenceKind::Observed)
            ->sort(function (ChurchServiceItemAssertion $left, ChurchServiceItemAssertion $right): int {
                $leftStart = $left->start_seconds;
                $rightStart = $right->start_seconds;

                if ($leftStart !== $rightStart) {
                    if ($leftStart === null) {
                        return 1;
                    }

                    if ($rightStart === null) {
                        return -1;
                    }

                    return $leftStart <=> $rightStart;
                }

                return strcmp($this->assertionOrder($left), $this->assertionOrder($right));
            })
            ->first();
        $selectedMetadata = $selected->metadata ?? [];
        $observedMetadata = $observedAssertion instanceof ChurchServiceItemAssertion
            ? ($observedAssertion->metadata ?? [])
            : [];
        $metadata = [
            ...$selectedMetadata,
            ...$observedMetadata,
            'source_assertion_hashes' => $assertions
                ->map(fn (ChurchServiceItemAssertion $assertion): string => $assertion->sourceRecord->revision_hash.':'.$assertion->assertion_key)
                ->sort()
                ->values()
                ->all(),
            'source_assertion_sources' => $assertions
                ->map(fn (ChurchServiceItemAssertion $assertion): string => $assertion->sourceRecord->source->value)
                ->unique()
                ->sort()
                ->values()
                ->all(),
        ];

        return [
            'canonical_identity' => $canonicalIdentity,
            'type' => $type,
            'section_type' => $sectionType,
            'source' => $selected->sourceRecord->source->value,
            'title' => in_array($group['match_method'], ['email_reading_passage', 'equivalent_plan_reading'], true)
                ? ($assertions->first(fn (ChurchServiceItemAssertion $item): bool => $item->sourceRecord->source === ChurchServiceSource::OpenLp)->scripture_reference
                    ?? $this->emailReadingPassage($selected, allowReader: true) ?? $selected->title)
                : $this->projectedTitle($selected, $assertions),
            'source_title' => $sourceTitle,
            'openlp_search_title' => $this->openLpSearchTitle($assertions),
            'song_id' => $this->authoritativeSongId($assertions),
            'occurrence_state' => match (true) {
                $manual => ChurchServiceOccurrenceState::ManuallyConfirmed->value,
                $planned && $observed => ChurchServiceOccurrenceState::PlannedAndObserved->value,
                $observed => ChurchServiceOccurrenceState::ObservedOnly->value,
                default => ChurchServiceOccurrenceState::PlannedOnly->value,
            },
            'manual_occurrence_decision' => $manual ? true : null,
            'livestream_processing_id' => $observedMetadata['livestream_processing_id'] ?? null,
            'livestream_service_section_id' => $observedMetadata['livestream_service_section_id'] ?? null,
            'metadata' => $metadata,
            '_order' => $group['created_index'],
        ];
    }

    /**
     * A recording often omits the Praise! suffix. When replacing email instructions, keep
     * the number only if the winning stored song key is the same title plus that number.
     *
     * @param  Collection<int, ChurchServiceItemAssertion>  $assertions
     */
    private function projectedTitle(ChurchServiceItemAssertion $selected, Collection $assertions): string
    {
        $title = Str::squish($selected->title);
        if ($selected->sourceRecord->source === ChurchServiceSource::OpenLp && $this->semanticType($selected) === 'song') {
            return $this->numberedSlideTitle($title, (string) $selected->song_canonical_key);
        }

        if ($selected->sourceRecord->source !== ChurchServiceSource::Livestream
            || $this->semanticType($selected) !== 'song'
            || ! $assertions->contains(fn (ChurchServiceItemAssertion $item): bool => $item->sourceRecord->source === ChurchServiceSource::Email)) {
            return $title;
        }

        $key = $this->fieldWinner($assertions, 'song_canonical_key')?->song_canonical_key;
        if (preg_match('/^#?(\d{1,4}[a-z]?)\s+(.+)$/i', (string) $key, $parts)
            && Song::matchKey($parts[2]) === Song::matchKey($title)) {
            return $title.' #'.strtoupper($parts[1]);
        }

        [$base, $number] = Song::splitPraiseNumber((string) $key);

        return $number !== null && Song::matchKey($base) === Song::matchKey($title)
            ? $title.' #'.strtoupper($number)
            : $title;
    }

    /** Use the portable key captured with this slide, never another source's number. */
    private function numberedSlideTitle(string $title, string $key): string
    {
        $words = $title;
        $explicit = null;
        if (preg_match('/^#(\d{1,4}[a-z]?) (.+)$/i', $title, $parts)) {
            $explicit = Song::normalisePraiseNumber($parts[1]);
            $words = $parts[2];
        }
        if (str_contains($words, '#') || preg_match('/^(?:psalm|psalms)$/i', $words)) {
            return $title;
        }

        if ($explicit !== null && preg_match('/^#?(\d{1,4}[a-z]?) (.+)$/i', $key, $parts)) {
            $number = Song::normalisePraiseNumber($parts[1]);
            $base = $parts[2];
        } else {
            [$base, $number] = Song::splitPraiseNumber($key);
        }

        if ($number === null || ! preg_match('/^[1-9]\d{0,3}[a-z]?$/i', $number)
            || ($explicit !== null && $explicit !== $number)
            || Song::matchKey($base) !== Song::matchKey($words)) {
            return $title;
        }

        return $words.' #'.strtoupper($number);
    }

    /** @param Collection<int, ChurchServiceItemAssertion> $assertions */
    private function authoritativeSongId(Collection $assertions): ?int
    {
        return $this->fieldWinner($assertions, 'song_id')?->song_id;
    }

    /** @param Collection<int, ChurchServiceItemAssertion> $assertions */
    private function openLpSearchTitle(Collection $assertions): ?string
    {
        $openLp = $assertions
            ->filter(fn (ChurchServiceItemAssertion $assertion): bool => $assertion->sourceRecord->source === ChurchServiceSource::OpenLp)
            ->sortBy(fn (ChurchServiceItemAssertion $assertion): string => $this->assertionOrder($assertion))
            ->first();

        if (! $openLp instanceof ChurchServiceItemAssertion) {
            return null;
        }

        return $openLp->metadata['openlp_search_title']
            ?? $openLp->source_title
            ?? $openLp->title;
    }

    /** @param Collection<int, ChurchServiceItemAssertion> $assertions */
    private function fieldWinner(Collection $assertions, string $field): ?ChurchServiceItemAssertion
    {
        $candidates = $assertions->filter(fn (ChurchServiceItemAssertion $assertion): bool => $this->hasFieldValue($assertion, $field));
        $winner = $this->rankedFieldWinner($candidates, $field);

        /*
         * The email names a part of the service before it happens; the recording names what took
         * place. Decided 2026-12-18 after the corpus showed email lines are mostly labels and
         * planning notes ("Sermon: details to be confirmed", "Children's talk – LE"): a prayer,
         * sermon, talk, welcome or notices item the recording witnessed takes the recording's title.
         * The email line stays on the row as evidence. Songs keep the catalogue's title and readings
         * the planned passage; OpenLP still loses to the email, so a file name never wins this way.
         */
        if ($field === 'title'
            && $winner?->sourceRecord->source === ChurchServiceSource::Email
            && ! in_array($this->semanticType($winner), ['song', 'scripture'], true)) {
            return $this->rankedFieldWinner(
                $candidates->filter(fn (ChurchServiceItemAssertion $assertion): bool => $assertion->sourceRecord->source === ChurchServiceSource::Livestream),
                $field,
            ) ?? $winner;
        }

        return $winner;
    }

    /** @param Collection<int, ChurchServiceItemAssertion> $candidates */
    private function rankedFieldWinner(Collection $candidates, string $field): ?ChurchServiceItemAssertion
    {
        return $candidates
            ->sort(function (ChurchServiceItemAssertion $left, ChurchServiceItemAssertion $right) use ($field): int {
                $rankComparison = $this->fieldAuthorityRank($left, $field) <=> $this->fieldAuthorityRank($right, $field);

                if ($rankComparison !== 0) {
                    return $rankComparison;
                }

                return strcmp($this->assertionOrder($left), $this->assertionOrder($right));
            })
            ->first();
    }

    private function hasFieldValue(ChurchServiceItemAssertion $assertion, string $field): bool
    {
        return match ($field) {
            'title' => filled($assertion->title),
            'source_title' => filled($assertion->source_title),
            'type' => filled($assertion->type),
            'section_type' => $assertion->section_type !== null,
            'song_id' => $assertion->song_id !== null,
            'song_canonical_key' => filled($assertion->song_canonical_key),
            'scripture_reference' => filled($assertion->scripture_reference),
            default => false,
        };
    }

    private function fieldAuthorityRank(ChurchServiceItemAssertion $assertion, string $field): int
    {
        if ($assertion->sourceRecord->source === ChurchServiceSource::Manual) {
            return 0;
        }

        if (in_array($field, ['song_id', 'song_canonical_key', 'scripture_reference'], true)) {
            return match ($assertion->sourceRecord->source) {
                ChurchServiceSource::OpenLp => 10,
                ChurchServiceSource::Email => 20,
                ChurchServiceSource::Livestream => 30,
            };
        }

        if ($field === 'title' && $this->semanticType($assertion) === 'song') {
            return match ($assertion->sourceRecord->source) {
                ChurchServiceSource::OpenLp => 10,
                ChurchServiceSource::Email => 20,
                ChurchServiceSource::Livestream => $this->strongIdentity($assertion) !== null ? 15 : 30,
            };
        }

        return match ($assertion->sourceRecord->source) {
            ChurchServiceSource::Email => 10,
            ChurchServiceSource::OpenLp => 20,
            ChurchServiceSource::Livestream => 30,
        };
    }

    private function assertionOrder(ChurchServiceItemAssertion $assertion): string
    {
        $record = $assertion->sourceRecord;

        return $this->sourceRecordKey($record)."\0".
            str_pad((string) $assertion->source_position, 10, '0', STR_PAD_LEFT).
            "\0{$assertion->assertion_key}";
    }

    private function fieldDecisionKey(ChurchServiceItemAssertion $assertion): string
    {
        $record = $assertion->sourceRecord;

        return implode(':', [
            $record->source->value,
            $record->source_key,
            $record->revision_hash,
            $assertion->assertion_key,
        ]);
    }

    /**
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, match_method: string, match_tier: int}>  $groups
     * @return array<string, array<string, mixed>>
     */
    private function fieldDecisions(array $groups): array
    {
        $decisions = [];

        foreach ($groups as $identity => $group) {
            $assertions = $group['assertions'];
            $selected = $this->fieldWinner($assertions, 'title')
                ?? $assertions->sortBy(fn (ChurchServiceItemAssertion $assertion): string => $this->assertionOrder($assertion))->firstOrFail();
            $songWinner = $this->fieldWinner($assertions, 'song_id');
            $openLpWinner = $assertions
                ->filter(fn (ChurchServiceItemAssertion $assertion): bool => $assertion->sourceRecord->source === ChurchServiceSource::OpenLp)
                ->sortBy(fn (ChurchServiceItemAssertion $assertion): string => $this->assertionOrder($assertion))
                ->first();
            $method = $assertions->count() === 1 ? 'sole_source' : $group['match_method'];

            foreach ($assertions as $assertion) {
                $fields = [];

                foreach (['type', 'section_type', 'title', 'source_title'] as $field) {
                    if ($this->fieldWinner($assertions, $field)?->is($assertion)) {
                        $fields[] = $field;
                    }
                }

                if ($songWinner?->is($assertion)) {
                    $fields[] = 'song_id';
                }

                if ($openLpWinner?->is($assertion)) {
                    $fields[] = 'openlp_search_title';
                }

                if ($assertion->evidence_kind === ChurchServiceEvidenceKind::Observed) {
                    $fields[] = 'occurrence';
                }

                $record = $assertion->sourceRecord;
                $decisions[$this->fieldDecisionKey($assertion)] = [
                    'assertion_key' => $assertion->assertion_key,
                    'source' => $record->source->value,
                    'source_key' => $record->source_key,
                    'canonical_identity' => $identity,
                    'match_method' => $method,
                    'match_tier' => $group['match_tier'],
                    'selected_fields' => array_values(array_unique($fields)),
                    'explanation' => $this->explain($assertions, $assertion, $method, $fields),
                ];
            }
        }

        ksort($decisions, SORT_STRING);

        return $decisions;
    }

    /**
     * @param  Collection<int, ChurchServiceItemAssertion>  $assertions
     * @param  list<string>  $fields
     */
    private function explain(
        Collection $assertions,
        ChurchServiceItemAssertion $assertion,
        string $method,
        array $fields,
    ): string {
        $source = str_replace('openlp', 'OpenLP', ucfirst($assertion->sourceRecord->source->value));
        $others = $assertions->count() - 1;
        $sentence = match ($method) {
            'sole_source' => "Only {$source} asserted this item; no other active source corroborates it.",
            'quoted_refrain' => 'The email quotes a repeated lyric line unique to the song between the same two neighbours.',
            'song_identity' => "Matched across {$others} other source assertion(s) by song identity.",
            'equivalent_plan_reading' => 'The email and slides name the same continuous passage exactly once.',
            'email_reading_passage' => 'The email reading names a unique recorded passage.',
            'scripture_reference' => "Matched across {$others} other source assertion(s) by normalised scripture reference.",
            'anchored_title' => "Matched across {$others} other source assertion(s) by a compatible title inside the same plan anchor.",
            'anchored_position' => "Matched across {$others} other source assertion(s) by compatible position inside the same anchor window.",
            default => "Matched across {$others} other source assertion(s) by normalised title and occurrence order.",
        };

        if ($fields === []) {
            return "{$sentence} {$source} supplied no canonical field; a higher-authority source won every field.";
        }

        return "{$sentence} {$source} supplied ".implode(', ', $fields).'.';
    }

    private function sourceLabel(ChurchServiceSource $source): string
    {
        return match ($source) {
            ChurchServiceSource::Email => 'The email',
            ChurchServiceSource::OpenLp => 'OpenLP',
            ChurchServiceSource::Livestream => 'The livestream',
            ChurchServiceSource::Manual => 'The manual plan',
        };
    }

    /**
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, base_identity: string}>  $groups
     * @return list<array<string, mixed>>
     */
    private function repeatConflicts(array $groups): array
    {
        $counts = [];
        $titles = [];
        $labels = [];

        foreach ($groups as $group) {
            $stronglyIdentified = $group['assertions']->contains(
                fn (ChurchServiceItemAssertion $assertion): bool => $this->strongIdentity($assertion) !== null,
            );

            if ($stronglyIdentified) {
                continue;
            }

            foreach ($group['assertions'] as $assertion) {
                $sourceKey = $this->sourceRecordKey($assertion->sourceRecord);
                $titles[$group['base_identity']][$sourceKey] ??= Str::squish($assertion->title);
                $labels[$sourceKey] = $this->sourceLabel($assertion->sourceRecord->source);
                $counts[$group['base_identity']][$sourceKey] = ($counts[$group['base_identity']][$sourceKey] ?? 0) + 1;
            }
        }

        $conflicts = [];

        foreach ($counts as $base => $bySource) {
            if (count($bySource) < 2 || min($bySource) === max($bySource)) {
                continue;
            }

            ksort($bySource, SORT_STRING);
            $sentences = [];
            $previous = null;
            foreach ($bySource as $key => $count) {
                $title = $titles[$base][$key];
                $item = $previous === $title ? 'it' : "‘{$title}’";
                $frequency = match ($count) {
                    1 => 'once',
                    2 => 'twice',
                    default => "{$count} times",
                };
                $sentences[] = "{$labels[$key]} lists {$item} {$frequency}.";
                $previous = $title;
            }

            $conflicts[] = [
                'kind' => 'ambiguous_repeat_match',
                'canonical_identity' => $base,
                'reason' => implode(' ', $sentences).' Check the pairings in source order.',
                'occurrences_by_source' => $this->readableCounts($bySource),
            ];
        }

        return $conflicts;
    }

    /**
     * @param  array<string, int>  $bySource
     * @return array<string, int>
     */
    private function readableCounts(array $bySource): array
    {
        $readable = [];

        foreach ($bySource as $key => $count) {
            $readable[str_replace("\0", ':', $key)] = $count;
        }

        ksort($readable, SORT_STRING);

        return $readable;
    }

    /**
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>}>  $groups
     * @param  array<string, string>  $titles
     * @return list<array<string, mixed>>
     */
    private function orderConflicts(array $groups, array $titles): array
    {
        $sequences = [];
        $labels = [];

        foreach ($groups as $identity => $group) {
            if ($this->placedByLabel($group['assertions'])) {
                continue;
            }
            foreach ($group['assertions'] as $assertion) {
                if ($assertion->evidence_kind !== ChurchServiceEvidenceKind::Planned) {
                    continue;
                }

                $record = $assertion->sourceRecord;
                $key = $this->sourceRecordKey($record);
                $labels[$key] = $this->sourceLabel($record->source);
                $sequences[$key][] = [
                    'order' => $this->assertionOrder($assertion),
                    'identity' => $identity,
                ];
            }
        }

        foreach ($sequences as $key => $entries) {
            usort($entries, static fn (array $left, array $right): int => strcmp($left['order'], $right['order']));
            $sequences[$key] = array_flip(array_column($entries, 'identity'));
        }

        ksort($sequences, SORT_STRING);
        $keys = array_keys($sequences);
        $conflicts = [];

        for ($left = 0; $left < count($keys); $left++) {
            for ($right = $left + 1; $right < count($keys); $right++) {
                $inversion = $this->firstInversion($sequences[$keys[$left]], $sequences[$keys[$right]]);

                if ($inversion === null) {
                    continue;
                }

                [$first, $second] = $inversion;
                if ($this->recordingOrdersEveryInversion($sequences[$keys[$left]], $sequences[$keys[$right]], $groups)) {
                    continue;
                }
                $from = $labels[$keys[$left]];
                $other = $labels[$keys[$right]];
                if ($from === $other) {
                    $from = 'The first plan';
                    $other = 'The second plan';
                }
                $reason = "{$from} places ‘{$titles[$first]}’ before ‘{$titles[$second]}’. {$other} lists them in the opposite order.";
                $order = $this->recordedPairOrder($groups[$first]['assertions'], $groups[$second]['assertions']);
                if ($order !== null) {
                    $supported = $order < 0 ? $from : $other;
                    $reason .= ' The recording follows '.str_replace('The ', 'the ', $supported).' for this pair.';
                }
                $conflicts[] = [
                    'kind' => 'order_inversion',
                    'sources' => [
                        str_replace("\0", ':', (string) $keys[$left]),
                        str_replace("\0", ':', (string) $keys[$right]),
                    ],
                    'reason' => $reason,
                    'canonical_identities' => $inversion,
                ];
            }
        }

        return $conflicts;
    }

    /**
     * Whether the email gives this song's place in words: the communion song, or a song before
     * the service. Its place in either list then asks nothing. Slides list readings after every
     * song, so a communion song nobody recorded otherwise “disputed” its order with each reading.
     *
     * @param  Collection<int, ChurchServiceItemAssertion>  $assertions
     */
    private function placedByLabel(Collection $assertions): bool
    {
        return $assertions->contains(fn (ChurchServiceItemAssertion $assertion): bool => $assertion->sourceRecord->source === ChurchServiceSource::Email
            && $this->isServiceSong($assertion)
            && in_array($this->songClaimPosition($assertion, $assertion->sourceRecord), ['communion', 'before_service'], true));
    }

    /**
     * Report relative order only when one qualifying recording contains both
     * sections and any timestamps agree with the recorded section positions.
     *
     * @param  Collection<int, ChurchServiceItemAssertion>  $first
     * @param  Collection<int, ChurchServiceItemAssertion>  $second
     */
    private function recordedPairOrder(Collection $first, Collection $second): ?int
    {
        $observed = fn (ChurchServiceItemAssertion $item): bool => $item->evidence_kind === ChurchServiceEvidenceKind::Observed
            && $item->sourceRecord->source === ChurchServiceSource::Livestream
            && $this->livestreamProvesSongDimensions($item->sourceRecord);
        $left = $first->filter($observed);
        $right = $second->filter($observed);
        if ($left->count() !== 1 || $right->count() !== 1) {
            return null;
        }

        $a = $left->sole();
        $b = $right->sole();
        $order = $a->source_position <=> $b->source_position;
        if ($order === 0 || $this->sourceRecordKey($a->sourceRecord) !== $this->sourceRecordKey($b->sourceRecord)) {
            return null;
        }
        if ($a->start_seconds !== null && $b->start_seconds !== null && ($a->start_seconds <=> $b->start_seconds) !== $order) {
            return null;
        }

        return $order;
    }

    /**
     * Whether one qualifying recording places both items of every pair the two plans order
     * differently. The projection already lists recorded items in the recording's order, so the
     * plans' disagreement is settled by what happened and asks the reviewer nothing.
     *
     * @param  array<string, int>  $left
     * @param  array<string, int>  $right
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>}>  $groups
     */
    private function recordingOrdersEveryInversion(array $left, array $right, array $groups): bool
    {
        $shared = array_keys(array_intersect_key($left, $right));
        foreach ($shared as $index => $one) {
            foreach (array_slice($shared, $index + 1) as $two) {
                if (($left[$one] <=> $left[$two]) !== ($right[$one] <=> $right[$two])
                    && $this->recordedPairOrder($groups[$one]['assertions'], $groups[$two]['assertions']) === null) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, int>  $left
     * @param  array<string, int>  $right
     * @return array{string, string}|null
     */
    private function firstInversion(array $left, array $right): ?array
    {
        $shared = array_keys(array_intersect_key($left, $right));
        usort($shared, static fn (string $one, string $two): int => $left[$one] <=> $left[$two]);

        for ($index = 1; $index < count($shared); $index++) {
            if ($right[$shared[$index]] < $right[$shared[$index - 1]]) {
                return [$shared[$index - 1], $shared[$index]];
            }
        }

        return null;
    }

    /**
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>}>  $groups
     * @return list<array<string, mixed>>
     */
    private function fieldConflicts(array $groups): array
    {
        $conflicts = [];

        foreach ($groups as $identity => $group) {
            foreach (['title', 'type', 'section_type', 'song_canonical_key', 'scripture_reference'] as $field) {
                $valuesByRank = [];

                foreach ($group['assertions'] as $assertion) {
                    if (! $this->hasFieldValue($assertion, $field)) {
                        continue;
                    }

                    $rank = $this->fieldAuthorityRank($assertion, $field);
                    $value = $this->fieldValue($assertion, $field);
                    $valuesByRank[$rank][(string) $value] = $value;
                }

                if ($valuesByRank === []) {
                    continue;
                }

                ksort($valuesByRank, SORT_NUMERIC);
                $rank = (int) array_key_first($valuesByRank);

                if (count($valuesByRank[$rank]) < 2) {
                    continue;
                }

                $fieldName = match ($field) {
                    'section_type' => 'section type',
                    'song_canonical_key' => 'song identity',
                    'scripture_reference' => 'Bible reference',
                    default => $field,
                };
                $choices = collect(array_keys($valuesByRank[$rank]))
                    ->map(fn (string|int $value): string => "‘{$value}’")
                    ->join(', ', ' or ');

                $conflicts[] = [
                    'kind' => 'field_conflict',
                    'canonical_identity' => $identity,
                    'field' => $field,
                    'authority_rank' => $rank,
                    'values' => array_values($valuesByRank[$rank]),
                    'reason' => "Which {$fieldName} should this item use, {$choices}?",
                ];
            }
        }

        return $conflicts;
    }

    private function fieldValue(ChurchServiceItemAssertion $assertion, string $field): mixed
    {
        return match ($field) {
            'section_type' => $assertion->section_type?->value,
            default => $assertion->{$field},
        };
    }

    /**
     * An email plan admitted as evidence did not clear the existing
     * confidence-and-consensus route. It can nevertheless settle unattended when
     * an independent source proves the same content dimension. Absence of a
     * corroborating source is deliberately not a disagreement; it leaves the
     * dimension unfinalised and therefore stages a proposal. A contradictory
     * independent source is an explicit mismatch.
     *
     * A source proves only what it witnesses (HIR-D8), and an email proves only what it claims. When
     * its song list differs from a witness's, each song it names is checked as a claim against that
     * witness ({@see self::songClaims()}). The witness corroborates the email when every claim holds
     * and either the lists are the same songs in the same slots, or the claims are one unbroken run
     * of the witness's songs reaching an end the email names ("Final hymn: …", "Opening hymn: …"). A
     * bare subset never does: an email that lost a song in extraction looks exactly like one that
     * listed only some, and only a stated end tells them apart. A mismatch names the claims each
     * witness refutes, so the reviewer is asked about those songs rather than about a list.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $records
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, match_method: string}>  $groups
     * @return list<array<string, mixed>>
     */
    private function contentCorroborationConflicts(Collection $records, array $groups): array
    {
        $conflicts = [];
        $groupOf = $this->groupIndexByAssertion($groups);

        foreach ($records->filter(fn (ChurchServiceSourceRecord $record): bool => $this->requiresContentCorroboration($record)) as $email) {
            $claimsBy = [];

            foreach (['song_membership', 'song_count', 'song_order'] as $dimension) {
                $emailValue = $this->songDimensionValue($email, $dimension);
                $candidates = $records
                    ->filter(fn (ChurchServiceSourceRecord $record): bool => $this->sourceProvesDimension($record, $dimension))
                    ->values();

                if ($candidates->isEmpty()) {
                    $conflicts[] = $this->unfinalisedDimension($email, $dimension, $records);

                    continue;
                }

                $mismatches = $candidates
                    ->filter(function (ChurchServiceSourceRecord $witness) use ($dimension, $emailValue, $email, $groups, $groupOf, $candidates, &$claimsBy): bool {
                        if ($this->songDimensionValue($witness, $dimension) === $emailValue) {
                            return false;
                        }

                        $claimsBy[$witness->id] ??= $this->songClaims($email, $witness, $groups, $groupOf, $candidates);

                        return ! $claimsBy[$witness->id]['corroborates'];
                    })
                    ->values();

                if ($mismatches->isNotEmpty()) {
                    $refuted = array_values($mismatches
                        ->flatMap(fn (ChurchServiceSourceRecord $witness): array => $claimsBy[$witness->id]['refuted'])
                        ->all());

                    $questions = $mismatches
                        ->flatMap(fn (ChurchServiceSourceRecord $record): array => $claimsBy[$record->id]['questions'])
                        ->unique();
                    if ($refuted !== []) {
                        $questions->prepend($this->refutedClaimsReason($refuted));
                    }

                    $conflicts[] = [
                        'kind' => 'corroboration_mismatch',
                        'dimension' => $dimension,
                        'email_source_key' => $email->source_key,
                        'sources' => $mismatches
                            ->map(fn (ChurchServiceSourceRecord $record): string => $record->source->value.':'.$record->source_key)
                            ->sort()
                            ->values()
                            ->all(),
                        'refuted_claims' => $refuted,
                        'reason' => $questions->implode(' '),
                    ];
                }
            }
        }

        return $conflicts;
    }

    /**
     * Each song an email names, checked against one witness.
     *
     * A claim is identified when the catalogue named it, or when it fits the witnessed song it was
     * matched to ({@see self::plannedSongFitsSlot()}). It is refuted when the witness lacks it, has
     * it out of order, or has it away from the end its wording names; it is undetermined when it is
     * unidentified, conditional ("Grace or Bread"), labelled for the other service, or repeated in
     * the witness. A recording that shows a conditional song once confirms it, because the recording
     * shows the choice that was made. A position the witness cannot show ("hymn to follow sermon")
     * still confirms the song but cannot anchor a partial list. A communion or before-service song
     * the recording lacks is neutral when the slides carry it ({@see self::sungOffStream()}), and
     * so are the slides' trailing songs ({@see self::sungAfterRecordingEnded()}).
     *
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, match_method: string}>  $groups
     * @param  array<int, string>  $groupOf
     * @param  Collection<int, ChurchServiceSourceRecord>  $witnesses  Every source that proves the dimension being checked.
     * @return array{corroborates: bool, questions: list<string>, refuted: list<array{claim: string, verdict: string, witness: string}>}
     */
    private function songClaims(ChurchServiceSourceRecord $email, ChurchServiceSourceRecord $witness, array $groups, array $groupOf, Collection $witnesses): array
    {
        $claims = $this->songAssertions($email);
        $songs = $this->songAssertions($witness);
        $sequence = array_map(fn (ChurchServiceItemAssertion $item): ?string => $groupOf[spl_object_id($item)] ?? null, $songs);
        $count = count($sequence);
        $positions = array_map(fn (ChurchServiceItemAssertion $claim): string => $this->songClaimPosition($claim, $email), $claims);
        $verdicts = [];
        $found = [];

        foreach ($claims as $index => $claim) {
            $group = $groupOf[spl_object_id($claim)] ?? null;
            $position = $positions[$index];
            $identified = $this->strongIdentity($claim) !== null
                || ($group !== null && $groups[$group]['match_method'] === 'quoted_refrain')
                || ($group !== null && $this->plannedSongFitsSlot($claim, $groups[$group]['assertions']));
            $hits = $group === null ? [] : array_keys($sequence, $group, true);

            // What was sung settles a hedged plan: a recording showing the named song once,
            // in order, confirms it. Slides are only another plan and cannot.
            $settledByRecording = $position === 'conditional'
                && $witness->source === ChurchServiceSource::Livestream
                && $identified
                && count($hits) === 1;

            $verdicts[$index] = match (true) {
                $position === 'other_service' => $position,
                $position === 'conditional' && ! $settledByRecording => $position,
                ! $identified => 'unidentified',
                $hits === [] && $this->sungOffStream($position, $witness, $group, $groups) => 'off_stream',
                $hits === [] => 'absent',
                count($hits) > 1 => 'repeated',
                default => 'confirmed',
            };
            if ($verdicts[$index] !== 'confirmed') {
                continue;
            }

            $at = $hits[0];
            $communionFollows = ($positions[$index + 1] ?? null) === 'communion';
            if ($position === 'last' && $at !== $count - 1 && ! ($communionFollows && $at === $count - 2)) {
                $verdicts[$index] = 'not_last';
            } elseif ($position === 'first' && $at !== 0) {
                $verdicts[$index] = 'not_first';
            } elseif ($position === 'communion' && ($positions[$index - 1] ?? null) === 'last' && $at !== $count - 1) {
                $verdicts[$index] = 'not_last';
            } else {
                $found[$index] = $at;
            }
        }

        $highest = -1;
        foreach ($found as $index => $at) {
            if ($at < $highest) {
                $verdicts[$index] = 'order';
                unset($found[$index]);
            }
            $highest = max($highest, $at);
        }

        $refuted = [];
        foreach ($verdicts as $index => $verdict) {
            if (in_array($verdict, ['absent', 'order', 'not_last', 'not_first'], true)) {
                $refuted[] = ['claim' => (string) ($claims[$index]->source_title ?? $claims[$index]->title), 'verdict' => $verdict, 'witness' => $witness->source->value];
            }
        }

        $slots = array_values($found);
        // Claims sung while the recording was paused say nothing about the recorded list.
        $considered = array_keys(array_filter($verdicts, fn (string $verdict): bool => $verdict !== 'off_stream'));
        $unbroken = $slots !== [] && count($slots) === count($considered) && $slots === range($slots[0], $slots[0] + count($slots) - 1);
        $lastClaim = $considered === [] ? -1 : end($considered);
        $beforeLast = $considered[count($considered) - 2] ?? null;
        $reachesEnd = $unbroken && $lastClaim >= 0 && (
            ($slots[0] === 0 && count($slots) === $count)
            || (end($slots) === $count - 1 && ($positions[$lastClaim] === 'last' || ($positions[$lastClaim] === 'communion' && $beforeLast !== null && $positions[$beforeLast] === 'last')))
            || ($slots[0] === 0 && $positions[$considered[0]] === 'first')
        );
        $anchorable = ! in_array('unverifiable', $positions, true) || ($unbroken && count($slots) === $count);

        $corroborates = ($reachesEnd && $anchorable)
            || ($unbroken && $anchorable && $refuted === [] && $slots[0] === 0
                && $this->sungAfterRecordingEnded($email, $witness, array_slice($sequence, end($slots) + 1), $groups, $groupOf, $witnesses));
        $questions = [];
        $source = $witness->source === ChurchServiceSource::OpenLp ? 'OpenLP' : 'The livestream';
        foreach ($verdicts as $index => $verdict) {
            if ($verdict === 'absent' && ($note = $this->numberedClaimNote($claims[$index])) !== null) {
                $questions[] = $note;
            }
        }
        if (! $corroborates && $refuted === []) {
            foreach ($claims as $index => $claim) {
                $line = $claim->source_title ?? $claim->title;
                $question = match ($verdicts[$index]) {
                    'conditional' => "The email leaves ‘{$line}’ conditional.",
                    'other_service' => "The email line ‘{$line}’ names another service.",
                    'unidentified' => "Could not identify ‘{$line}’ in the email plan.",
                    'repeated' => "{$source} includes ‘{$line}’ more than once.",
                    default => $positions[$index] === 'unverifiable'
                        ? "{$source} cannot confirm the position of ‘{$line}’."
                        : null,
                };
                if ($question !== null) {
                    $questions[] = $question;
                }
            }

            // Only describe extras once every email line is accounted for. An unnamed
            // song could itself be the apparently extra song in the recording.
            if ($questions === []) {
                $extras = array_map(
                    fn (ChurchServiceItemAssertion $song): string => '‘'.$song->title.'’',
                    array_diff_key($songs, array_flip($slots)),
                );
                $prefix = $witness->source === ChurchServiceSource::OpenLp ? 'OpenLP also lists ' : 'The livestream also includes ';
                $questions[] = $prefix.implode(', ', $extras).'. Check whether the email plan is complete.';
            }
        }

        // Show what occupied the one disputed position without treating position
        // alone as evidence that these songs are the same.
        if ($count > 1 && $count === count($claims) && count($considered) === count($claims) && count($found) === $count - 1 && array_keys($found) === $slots) {
            $index = array_key_first(array_diff_key($claims, $found));
            if ($index !== null && in_array($verdicts[$index], ['unidentified', 'absent'], true)) {
                $number = $index + 1;
                $song = $songs[$index];
                $title = $this->numberedSlideTitle($song->title, (string) $song->song_canonical_key);
                $questions[] = "{$source} lists ‘{$title}’ as song {$number}.";
            }
        }

        return ['corroborates' => $corroborates, 'refuted' => $refuted, 'questions' => $questions];
    }

    /**
     * Whether the songs the slides list after the email's last one were sung after the stream ended.
     *
     * Communion follows the service, after the stream has stopped, so its song is the last on the
     * slides and often missing from the email. A qualifying recording that agrees with the email
     * and has none of those trailing songs shows the service the email describes ended without
     * them, so they say nothing about whether the email is complete. Without such a recording the
     * question stands: the email may have dropped a closing hymn.
     *
     * @param  list<?string>  $trailing  The groups of the slides' songs after the email's last.
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, match_method: string}>  $groups
     * @param  array<int, string>  $groupOf
     * @param  Collection<int, ChurchServiceSourceRecord>  $witnesses
     */
    private function sungAfterRecordingEnded(ChurchServiceSourceRecord $email, ChurchServiceSourceRecord $slides, array $trailing, array $groups, array $groupOf, Collection $witnesses): bool
    {
        if ($slides->source !== ChurchServiceSource::OpenLp || $trailing === [] || in_array(null, $trailing, true)) {
            return false;
        }

        return $witnesses->contains(function (ChurchServiceSourceRecord $recording) use ($email, $trailing, $groups, $groupOf, $witnesses): bool {
            if ($recording->source !== ChurchServiceSource::Livestream) {
                return false;
            }
            $heard = array_map(fn (ChurchServiceItemAssertion $item): ?string => $groupOf[spl_object_id($item)] ?? null, $this->songAssertions($recording));

            return array_intersect($trailing, $heard) === []
                && ($this->songDimensionValue($recording, 'song_order') === $this->songDimensionValue($email, 'song_order')
                    || $this->songClaims($email, $recording, $groups, $groupOf, $witnesses)['corroborates']);
        });
    }

    /**
     * Whether a planned song the recording lacks was sung while the stream was off.
     *
     * The livestream is paused for communion and starts with the service, so a song the email
     * labels for communion or for before the service is expected to be missing from it. The
     * absence is neutral only when the slides carry the same song: a plan the slides do not
     * confirm still has to be checked.
     *
     * @param  array<string, array{assertions: Collection<int, ChurchServiceItemAssertion>, match_method: string}>  $groups
     */
    private function sungOffStream(string $position, ChurchServiceSourceRecord $witness, ?string $group, array $groups): bool
    {
        return in_array($position, ['communion', 'before_service'], true)
            && $witness->source === ChurchServiceSource::Livestream
            && $group !== null
            && $groups[$group]['assertions']->contains(
                fn (ChurchServiceItemAssertion $assertion): bool => $assertion->sourceRecord->source === ChurchServiceSource::OpenLp,
            );
    }

    /** Show what an email number identified when the supplied words name something else. */
    private function numberedClaimNote(ChurchServiceItemAssertion $claim): ?string
    {
        $line = $claim->source_title ?? $claim->title;
        if (! preg_match('/^\s*(?:(?:communion\s+)?(?:hymn|song)\s*[:–-]?\s*)?#?(\d{1,4}[a-z]?)\s+(.+)$/iu', $line, $parts)) {
            return null;
        }

        [$base, $number] = Song::splitPraiseNumber((string) $claim->song_canonical_key);
        if ($number !== Song::normalisePraiseNumber($parts[1])) {
            return null;
        }

        $words = Song::matchKey(preg_replace('/\([^()]*\)/u', '', $parts[2]) ?? $parts[2]);
        $title = Song::matchKey($base);
        if ($words === '' || $title === ''
            || str_contains(" {$title} ", " {$words} ") || str_contains(" {$words} ", " {$title} ")
            || count(array_intersect($this->significantWords($words), $this->significantWords($title))) >= 2) {
            return null;
        }

        return 'The plan links #'.strtoupper($number)." to ‘{$base}’.";
    }

    /**
     * What position, if any, a planned song's own words give it.
     *
     * @return 'first'|'last'|'communion'|'before_service'|'unverifiable'|'conditional'|'other_service'|'none'
     */
    private function songClaimPosition(ChurchServiceItemAssertion $claim, ChurchServiceSourceRecord $email): string
    {
        $line = $claim->source_title ?? $claim->title;
        if ($this->strongIdentity($claim) === null && $this->delegatedSongChoice($claim)) {
            return preg_match('/^\s*(?:closing|final|last)\b/iu', $line) === 1 ? 'last' : 'none';
        }

        // A credit on an identified song records who chose it. Keep checking
        // the rest of the line for alternatives and positional instructions.
        if ($this->strongIdentity($claim) !== null) {
            $line = preg_replace('/\s+\(\p{Lu}\p{Ll}+[’\x27]s choice\)\s*$/u', '', $line) ?? $line;
        }
        $line = mb_strtolower($line);

        if (preg_match('/\b(?:or|either|choose|choice|depending|maybe|possibly)\b|\bif you\b/u', $line) === 1) {
            return 'conditional';
        }

        if (preg_match('/\bfor\s+(?:sunday\s+)?(morning|evening)\b/u', $line, $match) === 1
            && $match[1] !== ChurchService::query()->whereKey($email->church_service_id)->first(['id', 'service'])?->service->value) {
            return 'other_service';
        }

        return match (true) {
            preg_match('/^\s*(?:>\s*)?(?:the\s+)?(?:final|closing|last|concluding)\s+(?:hymn|song)\b|\bfor\s+the\s+(?:last|final)\s+(?:hymn|song)\b/u', $line) === 1 => 'last',
            preg_match('/^\s*(?:>\s*)?(?:the\s+)?(?:opening|first)\s+(?:hymn|song)\b/u', $line) === 1 => 'first',
            preg_match('/^\s*(?:>\s*)?communion\s+(?:hymn|song)\b/u', $line) === 1,
            preg_match(self::COMMUNION_SONG_LINE, $line) === 1 => 'communion',
            preg_match('/\bbefore\s+(?:the\s+)?service\b/u', $line) === 1 => 'before_service',
            preg_match('/\b(?:after|before|following|to follow|follows?)\s+(?:the\s+)?(?:sermon|talk|reading|prayer|message|communion|notices)\b|\bresponse\b/u', $line) === 1 => 'unverifiable',
            default => 'none',
        };
    }

    /**
     * The reviewer's question for a corroboration mismatch: the claims each witness refutes, by name.
     *
     * @param  list<array{claim: string, verdict: string, witness: string}>  $refuted
     */
    private function refutedClaimsReason(array $refuted): string
    {
        $parts = array_map(function (array $claim): string {
            $witness = $claim['witness'] === ChurchServiceSource::OpenLp->value ? 'OpenLP' : 'the livestream';
            $why = match ($claim['verdict']) {
                'absent' => "{$witness} does not include it",
                'order' => "{$witness} has it in a different order",
                'not_last' => "it is not the last song in {$witness}",
                default => "it is not the first song in {$witness}",
            };

            return "‘{$claim['claim']}’ ({$why})";
        }, $refuted);

        return 'The Email plan names '.implode('; ', $parts).'.';
    }

    private function requiresContentCorroboration(ChurchServiceSourceRecord $record): bool
    {
        if ($record->source !== ChurchServiceSource::Email) {
            return false;
        }

        if (($record->processing_fingerprint['format'] ?? null) !== 'email-plan') {
            return false;
        }

        return ($record->processing_fingerprint['unattended_content_finalization'] ?? false) !== true;
    }

    /**
     * Which sources may corroborate a song dimension, per HIR-D8 (§2.5): a source
     * proves only the dimension it actually witnesses.
     *
     * Livestream was previously restricted to `song_order` alone. That was unsound,
     * and no rationale for it was ever recorded — in the plan or here. All three
     * dimensions are views of one list ({@see self::songDimensionValue()}):
     * `song_order` *is* the list, `song_membership` is that list deduplicated and
     * sorted, and `song_count` is its length. Both are pure functions of the order,
     * so a source trusted to prove the sequence has by construction proved the set
     * and its size; granting authority over the value and withholding it from the
     * derivations cannot be expressed coherently.
     *
     * The maintainer ruled on 2026-08-24 that a livestream corroborates all three.
     * Note this makes the recording the stronger witness of what was *actually*
     * sung: OpenLP is a plan, and a planned song may be dropped on the day.
     *
     * That ruling is about a recording of the *whole service*, which is what an
     * ordinary weekly livestream is. The historic corpus is not uniform in that
     * way — much of 2020 is sermon-only — so a historic recording is trusted here
     * only at grade `full`. See {@see self::livestreamProvesSongDimensions()}.
     */
    private function sourceProvesDimension(ChurchServiceSourceRecord $record, string $dimension): bool
    {
        return match ($record->source) {
            ChurchServiceSource::OpenLp => true,
            ChurchServiceSource::Livestream => $this->livestreamProvesSongDimensions($record),
            default => false,
        };
    }

    /**
     * Whether this Livestream record witnessed enough of the service to corroborate its songs.
     *
     * A weekly livestream records the service as it happens, so it is trusted exactly as before —
     * this qualification changes nothing about ordinary processing. A *historic* recording is only
     * as good as what the drive actually holds: a 22-minute sermon clip carries no song assertions
     * at all, and trusting it would let it "disagree" with a complete Email plan on all three song
     * dimensions and route a correct service to review. Worse, since the three dimensions are views
     * of one list, that single bad witness contradicts membership, count and order together.
     *
     * Only `full` corroborates. `short_partial`, `fragmented` and `unknown` are neutral — they leave
     * the dimension unfinalised rather than contradicting it, which is HIR-D8's rule that source
     * absence is not disagreement. A historic record with no grade is neutral for the same reason:
     * the grade is the evidence that the recording is complete, and its absence is not that evidence.
     */
    private function livestreamProvesSongDimensions(ChurchServiceSourceRecord $record): bool
    {
        $fingerprint = $record->processing_fingerprint;

        if (($fingerprint['historic_import'] ?? null) !== true) {
            return true;
        }

        if (($fingerprint['transcript_unobservable_windows'] ?? []) !== []) {
            return false;
        }

        $grade = HistoricVideoCorroborationGrade::tryFrom(
            is_string($fingerprint['corroboration_grade'] ?? null) ? $fingerprint['corroboration_grade'] : '',
        );

        return $grade?->corroboratesSongMembership() === true;
    }

    /** @return list<string>|int */
    private function songDimensionValue(ChurchServiceSourceRecord $record, string $dimension): array|int
    {
        $songs = $record->assertions
            ->filter(fn (ChurchServiceItemAssertion $assertion): bool => $this->isServiceSong($assertion))
            ->sortBy(fn (ChurchServiceItemAssertion $assertion): int => $assertion->source_position)
            ->map(fn (ChurchServiceItemAssertion $assertion): string => $assertion->song_canonical_key ?? $assertion->normalized_title)
            ->values()
            ->all();
        $songs = array_values($songs);

        return match ($dimension) {
            'song_membership' => $this->sortedUnique($songs),
            'song_count' => count($songs),
            'song_order' => $songs,
            default => throw new RuntimeException("Unknown corroboration dimension {$dimension}."),
        };
    }

    /**
     * @param  Collection<int, ChurchServiceSourceRecord>  $records
     * @return array<string, mixed>
     */
    private function unfinalisedDimension(ChurchServiceSourceRecord $email, string $dimension, Collection $records): array
    {
        $subject = match ($dimension) {
            'song_membership' => 'which songs were planned',
            'song_count' => 'the number of songs',
            'song_order' => 'the song order',
            default => throw new RuntimeException("Unknown corroboration dimension {$dimension}."),
        };
        $limitations = [];
        foreach ($records as $record) {
            if ($record->source !== ChurchServiceSource::Livestream) {
                continue;
            }

            $fingerprint = $record->processing_fingerprint;
            if (($fingerprint['transcript_unobservable_windows'] ?? []) !== []) {
                $limitations[] = 'a transcript gap';
            }
            $grade = $fingerprint['corroboration_grade'] ?? null;
            if ($grade !== HistoricVideoCorroborationGrade::Full->value) {
                $limitations[] = match ($grade) {
                    HistoricVideoCorroborationGrade::ShortPartial->value => 'partial recording coverage',
                    HistoricVideoCorroborationGrade::Fragmented->value => 'fragmented recording coverage',
                    default => 'unknown recording coverage',
                };
            }
        }

        return [
            'kind' => 'uncorroborated_content_dimension',
            'dimension' => $dimension,
            'email_source_key' => $email->source_key,
            'reason' => $limitations === []
                ? "No OpenLP plan or recording is available to check {$subject}."
                : "Cannot verify {$subject} because of ".implode(' and ', array_unique($limitations)).'.',
        ];
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sortedUnique(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values, SORT_STRING);

        return $values;
    }

    /**
     * @param  Collection<int, ChurchServiceSourceRecord>  $activeRecords
     * @return array{summary: mixed, notices: mixed, chapter_markers: mixed}
     */
    private function projectServiceContent(
        Collection $activeRecords,
        ?ChurchServiceSourceRecord $manualRecord,
    ): array {
        $contentRecord = $manualRecord;

        if (! $contentRecord instanceof ChurchServiceSourceRecord) {
            $contentRecord = $activeRecords
                ->filter(fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Livestream
                    && is_array($record->service_content))
                ->sortBy(fn (ChurchServiceSourceRecord $record): string => $this->sourceRecordKey($record))
                ->first();
        }

        $content = $contentRecord instanceof ChurchServiceSourceRecord
            ? ($contentRecord->service_content ?? [])
            : [];

        return [
            'summary' => $content['summary'] ?? null,
            'notices' => $content['notices'] ?? null,
            'chapter_markers' => $content['chapter_markers'] ?? null,
        ];
    }

    /**
     * @param  Collection<int, ChurchServiceSourceRecord>  $activeRecords
     * @return list<array<string, mixed>>
     */
    private function serviceContentConflicts(
        Collection $activeRecords,
        ?ChurchServiceSourceRecord $manualRecord,
    ): array {
        if ($manualRecord instanceof ChurchServiceSourceRecord) {
            return [];
        }

        $records = $activeRecords
            ->filter(fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Livestream
                && is_array($record->service_content))
            ->values();
        $conflicts = [];

        foreach (['summary', 'notices', 'chapter_markers'] as $field) {
            $values = $records
                ->map(fn (ChurchServiceSourceRecord $record): mixed => $record->service_content[$field] ?? null)
                ->filter(fn (mixed $value): bool => $value !== null)
                ->map(fn (mixed $value): string => CanonicalJson::encode($value))
                ->unique()
                ->values();

            if ($values->count() < 2) {
                continue;
            }

            $label = match ($field) {
                'summary' => 'summaries',
                'chapter_markers' => 'chapter markers',
                'notices' => 'notices',
            };
            $conflicts[] = [
                'kind' => 'field_conflict',
                'field' => "service_content.{$field}",
                'reason' => "The livestream sources give different {$label}. Check which recording to use.",
            ];
        }

        return $conflicts;
    }

    /** @param Collection<int, ChurchServiceSourceRecord> $activeRecords */
    private function machineSourceSummary(Collection $activeRecords): string
    {
        $sources = $activeRecords
            ->pluck('source')
            ->filter(fn (ChurchServiceSource $source): bool => $source !== ChurchServiceSource::Manual)
            ->unique(fn (ChurchServiceSource $source): string => $source->value)
            ->sortBy(fn (ChurchServiceSource $source): string => $source->value)
            ->values();

        return $sources->count() === 1 ? $sources->first()->value : 'mixed';
    }
}
