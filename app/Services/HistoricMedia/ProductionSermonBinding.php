<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Actions\SaveSermonDetails;
use App\Data\ServiceStructure;
use App\Enums\PreacherSource;
use App\Enums\SermonReferenceProvenance;
use App\Enums\SermonService;
use App\Enums\SermonSourceType;
use App\Enums\SermonTitleProvenance;
use App\Enums\TalkType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\Import\ProductionCensusExporter;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Services\Scripture\SermonScriptureFilterIndexService;
use App\Services\Sermon\SermonSlugGenerator;
use App\Support\CanonicalJson;
use App\Support\SeedSignature;
use RuntimeException;

/** Transport authority only; never selects, processes or approves a local cut. */
class ProductionSermonBinding
{
    public const HELD_IDS = [718, 720, 726];

    /**
     * Editorial fields a person enters on the admin sermon form. A bound replacement of a
     * hand-entered row never overwrites them: the production value stays, and a differing
     * local value is recorded in the replacement history instead. Scripture filter rows stay
     * with them. A pipeline-made row gives up the {@see PIPELINE_REPLACED_FIELDS} instead.
     */
    public const KEPT_FIELDS = [
        'title', 'date', 'service', 'content_type', 'slug', 'reference', 'scripture_passage_id', 'series',
        'show_summary', 'show_points', 'preacher', 'preacher_id', 'preacher_source',
        'preacher_confidence', 'needs_preacher_review',
    ];

    /** Derived text: production's value stays when non-empty, the local value fills an empty one. */
    public const FILL_IF_EMPTY_FIELDS = ['summary', 'meta_description', 'points'];

    /**
     * Text the earlier pipeline wrote on a pipeline-made production row. The local run's
     * current-pipeline value replaces it (operator decision, 21 December 2026); the passage
     * follows the reference. A `curated` title or reference provenance still keeps production's,
     * a blank local value never replaces a filled one (X18), and a series is only ever filled in
     * (X20).
     */
    public const PIPELINE_REPLACED_FIELDS = ['title', 'reference', 'scripture_passage_id', 'series', 'summary', 'meta_description', 'points'];

    /**
     * The preacher fields a pipeline-made row takes from the local run, unless production's was set
     * by hand (`manual`, X18) or the local preacher is the placeholder.
     */
    public const PIPELINE_PREACHER_FIELDS = ['preacher', 'preacher_id', 'preacher_source', 'preacher_confidence', 'needs_preacher_review'];

    /** The links among those fields that belong to another one, and may go when that one changes. */
    private const LINKS = ['scripture_passage_id' => 'reference', 'preacher_id' => 'preacher'];

    /** Editorial fields a mapping entry may correct by hand, in place of the production value. */
    public const CORRECTABLE_FIELDS = ['title', 'service', 'reference', 'series', 'summary', 'meta_description'];

    /** The keys an operator's partial-recording decision writes ({@see SaveSermonDetails}). */
    public const MANUAL_PARTIAL_KEYS = ['partial_recording_source', 'partial_recording_set_by_user_id', 'partial_recording_set_at'];

    /** Main-publication payload keys that describe the kept editorial facts rather than the media. */
    private const MASKED_PUBLICATION_KEYS = [
        'title', 'reference', 'series', 'summary', 'meta_description', 'points', 'show_summary', 'show_points',
        'preacher_source', 'preacher_confidence', 'needs_preacher_review', 'preacher_display_name', 'preacher',
        'scripture_filters', 'scripture_passage', 'scripture_passage_outcome',
    ];

    /**
     * @param  array<string, mixed>  $bundle
     * @param  list<mixed>  $mapping
     * @return array<string, mixed>
     */
    public function bind(array $bundle, string $censusPath, array $mapping): array
    {
        $bundle = app(HistoricProcessingResultBundle::class)->validate($bundle);
        foreach ($bundle['services'] as $candidate) {
            SeedSignature::assertMediaGraphClean($candidate['media_graph'], 'Production binding');
        }
        if (isset($bundle['production_binding'])) {
            throw new RuntimeException('A production binding already exists. Start with the original approved bundle.');
        }
        $census = $this->readCensus($censusPath);
        $entries = [];
        $runs = [];
        $targets = [];
        $allocated = [];
        foreach ($mapping as $item) {
            if (! is_array($item) || array_diff(array_keys($item), ['processing_key', 'target_sermon_id', 'corrections', 'section_targets', 'absorbed_targets']) !== []
                || ! is_string($item['processing_key'] ?? null)
                || ! array_key_exists('target_sermon_id', $item)
                || ($item['target_sermon_id'] !== null && (! is_int($item['target_sermon_id']) || $item['target_sermon_id'] < 1))
                || isset($runs[$item['processing_key']])) {
                throw new RuntimeException('Invalid or doubly mapped production binding run.');
            }
            $item['corrections'] = $this->normaliseCorrections($item['corrections'] ?? [], $item['target_sermon_id']);
            $runs[$item['processing_key']] = $item;
            $target = $item['target_sermon_id'];
            $this->guardHeld($target);
            if ($target !== null && isset($targets[$target])) {
                throw new RuntimeException('Doubly mapped production sermon id.');
            }
            if ($target !== null) {
                $targets[$target] = true;
            }
            $sectionTargets = $item['section_targets'] ?? [];
            if (! is_array($sectionTargets) || ($sectionTargets !== [] && array_is_list($sectionTargets))) {
                throw new RuntimeException('Production binding section targets must map section keys to sermon ids.');
            }
            foreach ($sectionTargets as $sectionKey => $sectionTarget) {
                if (! is_string($sectionKey) || ! is_int($sectionTarget) || $sectionTarget < 1 || isset($targets[$sectionTarget])) {
                    throw new RuntimeException('Invalid or doubly mapped production section target.');
                }
                $this->guardHeld($sectionTarget);
                $targets[$sectionTarget] = true;
            }
            $absorbedTargets = $item['absorbed_targets'] ?? [];
            if (! is_array($absorbedTargets) || ! array_is_list($absorbedTargets)) {
                throw new RuntimeException('Production binding absorbed targets must list sermon ids.');
            }
            foreach ($absorbedTargets as $absorbedTarget) {
                if (! is_int($absorbedTarget) || $absorbedTarget < 1) {
                    throw new RuntimeException('Invalid production absorbed target.');
                }
                if (isset($targets[$absorbedTarget])) {
                    throw new RuntimeException('Doubly mapped production sermon id.');
                }
                $this->guardHeld($absorbedTarget);
                $targets[$absorbedTarget] = true;
            }
        }
        $sourceHash = $bundle['bundle_hash'];
        foreach ($bundle['services'] as &$service) {
            $key = $service['media_graph']['processing_key'];
            if (! isset($runs[$key])) {
                throw new RuntimeException('Unmapped production binding run: '.$key);
            }
            $target = $runs[$key]['target_sermon_id'];
            $corrections = $runs[$key]['corrections'];
            $sectionTargets = $runs[$key]['section_targets'] ?? [];
            $absorbedTargets = $runs[$key]['absorbed_targets'] ?? [];
            unset($runs[$key]);
            $row = $target === null ? null : ($census['sermons'][$target] ?? null);
            if ($target !== null && ! is_array($row)) {
                throw new RuntimeException('Production binding target is absent from census.');
            }
            $main = $this->mainPublication($service);
            $allocation = null;
            if ($main === null) {
                $this->assertSectionOnlyBinding($service, $target, array_keys($sectionTargets));
            } elseif ($row === null) {
                foreach ($census['sermons'] as $candidate) {
                    if ($this->sameService($candidate, $service) && $candidate['content_type'] === $main['content_type']) {
                        throw new RuntimeException('Explicit create has an unmapped census sermon; enumerate its replacement or exclude the run.');
                    }
                }
                $others = array_column(array_filter(
                    $service['media_graph']['publications'],
                    static fn (array $item): bool => $item['slug'] !== $main['slug'],
                ), 'slug');
                $taken = array_flip(array_merge(array_column($census['sermons'], 'slug'), $allocated, $others));
                if (isset($taken[$main['slug']])) {
                    $occupant = array_search($main['slug'], array_column($census['sermons'], 'slug', 'id'), true);
                    $chosen = app(SermonSlugGenerator::class)->firstFree(
                        $main['slug'],
                        static fn (string $slug): bool => isset($taken[$slug]),
                    );
                    $allocation = [
                        'source_slug' => $main['slug'], 'allocated_slug' => $chosen,
                        'occupant_sermon_id' => $occupant === false ? null : $occupant,
                    ];
                    $this->retarget($service, $main['slug'], $chosen);
                }
                $allocated[] = $allocation['allocated_slug'] ?? $main['slug'];
            } else {
                if (! $this->sameService($row, $service, $corrections) || $row['content_type'] !== $main['content_type']) {
                    throw new RuntimeException('Production binding service/content identity differs from census.');
                }
                $this->validateOldAssets($row);
                $this->retarget($service, $main['slug'], $row['slug'], true);
            }
            $sectionEntries = $this->bindSectionTargets($service, $census['sermons'], $sectionTargets, $this->mainPublication($service)['slug'] ?? null);
            $absorbedEntries = [];
            foreach ($absorbedTargets as $absorbedTarget) {
                $absorbedRow = $census['sermons'][$absorbedTarget] ?? null;
                if (! is_array($absorbedRow)) {
                    throw new RuntimeException('Production absorbed target is absent from census: '.$absorbedTarget);
                }
                $absorbedEntries[] = [
                    'target_sermon_id' => $absorbedTarget,
                    'previous_row' => $absorbedRow, 'previous_row_hash' => CanonicalJson::hash($absorbedRow),
                ];
            }
            $entries[] = [
                'processing_key' => $key, 'target_sermon_id' => $target,
                'corrections' => $corrections, 'slug_allocation' => $allocation,
                'graph_hash' => $service['media_graph']['logical_hash'],
                'previous_row' => $row, 'previous_row_hash' => CanonicalJson::hash($row),
                ...($sectionEntries === [] ? [] : ['section_targets' => $sectionEntries]),
                ...($absorbedEntries === [] ? [] : ['absorbed_targets' => $absorbedEntries]),
            ];
        }
        unset($service);
        if ($runs !== []) {
            throw new RuntimeException('Production binding contains an unknown run.');
        }
        $binding = [
            'version' => 1, 'source_bundle_hash' => $sourceHash,
            'census_sha256' => $census['sha256'], 'census_header' => $census['header'],
            'held_sermon_ids' => self::HELD_IDS, 'entries' => $entries,
        ];
        $binding['binding_hash'] = CanonicalJson::hash($binding);
        $bundle['production_binding'] = $binding;
        $bundle['bundle_hash'] = CanonicalJson::hash(array_diff_key($bundle, ['bundle_hash' => true]));

        return app(HistoricProcessingResultBundle::class)->validate($bundle);
    }

    /** @param array<string, mixed> $bundle */
    public function validate(array $bundle): void
    {
        $binding = $bundle['production_binding'];
        if (! is_array($binding) || ($binding['version'] ?? null) !== 1
            || ($binding['held_sermon_ids'] ?? null) !== self::HELD_IDS
            || ! is_string($binding['binding_hash'] ?? null)
            || ! hash_equals(CanonicalJson::hash(array_diff_key($binding, ['binding_hash' => true])), $binding['binding_hash'])
            || ! is_string($binding['census_sha256'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/', $binding['census_sha256']) !== 1
            || ! is_array($binding['entries'] ?? null)
            || ! array_is_list($binding['entries'])
            || count($binding['entries']) !== count($bundle['services'])) {
            throw new RuntimeException('Invalid production binding hash or membership.');
        }
        $targets = [];
        foreach ($bundle['services'] as $index => $service) {
            $entry = $binding['entries'][$index] ?? null;
            if (! is_array($entry) || ! array_key_exists('target_sermon_id', $entry)
                || ($entry['processing_key'] ?? null) !== $service['media_graph']['processing_key']
                || ($entry['graph_hash'] ?? null) !== $service['media_graph']['logical_hash']
                || $entry['graph_hash'] !== app(HistoricProcessingResultInventory::class)->logicalHash($service['media_graph'])
                || ($entry['previous_row_hash'] ?? null) !== CanonicalJson::hash($entry['previous_row'] ?? null)) {
                throw new RuntimeException('Production binding run, graph or census row mismatch.');
            }
            $target = $entry['target_sermon_id'];
            $this->guardHeld($target);
            if (is_int($target) && isset($targets[$target])) {
                throw new RuntimeException('Invalid, duplicate or mismatched production binding target.');
            }
            $this->validateSectionTargets($entry, $service, $targets);
            $this->validateAbsorbedTargets($entry, $service, $targets);
            $corrections = $this->normaliseCorrections($entry['corrections'] ?? null, $target);
            $main = $this->mainPublication($service);
            if ($main === null) {
                $this->assertSectionOnlyBinding($service, $target, array_column($entry['section_targets'] ?? [], 'section_key'));
                if ($entry['previous_row'] !== null || ($entry['slug_allocation'] ?? null) !== null) {
                    throw new RuntimeException('A section-only binding cannot carry a main replacement or slug allocation.');
                }

                continue;
            }

            if ($target === null) {
                if ($entry['previous_row'] !== null) {
                    throw new RuntimeException('Create binding carries a replacement row.');
                }
                $allocation = $entry['slug_allocation'] ?? null;
                if ($allocation !== null && (! is_array($allocation)
                    || ! is_string($allocation['source_slug'] ?? null) || ! is_string($allocation['allocated_slug'] ?? null)
                    || $allocation['source_slug'] === $allocation['allocated_slug']
                    || $allocation['allocated_slug'] !== $main['slug']
                    || ! str_starts_with($allocation['allocated_slug'], $allocation['source_slug'].'-'))) {
                    throw new RuntimeException('Invalid production binding slug allocation.');
                }

                continue;
            }
            $row = $entry['previous_row'];
            if (! is_int($target) || $target < 1 || isset($targets[$target]) || ! is_array($row)
                || ($row['id'] ?? null) !== $target || ! $this->sameService($row, $service, $corrections)
                || ($row['slug'] ?? null) !== $main['slug']
                || ($row['content_type'] ?? null) !== $main['content_type']) {
                throw new RuntimeException('Invalid, duplicate or mismatched production binding target.');
            }
            $targets[$target] = true;
            $this->validateOldAssets($row);
            $this->guardPlayableIncumbent($row, $main, $service);
        }
    }

    /**
     * R2 at the destination (review blocker 1, 2026-11-23): a run that heard no usable recording
     * brings no audio, and replacing a bound row writes that absence over production's. Where the
     * census shows production holding audio or video with bytes the publication does not replace,
     * nothing judged those bytes unless they are one of the very sources this run heard as silent.
     * Otherwise the binding is refused: a failed or silent decode never withdraws an existing
     * playable sermon. Production media already missing is no recording to protect.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $publication
     * @param  array<string, mixed>  $service
     */
    private function guardPlayableIncumbent(array $row, array $publication, array $service): void
    {
        if (! blank($publication['audio_file_path'] ?? null)) {
            return;
        }

        $judged = array_column((array) data_get($service, 'media_graph.metadata.historic_import.sources', []), 'sha256');

        foreach (['audio' => 'audio_file_path', 'video' => 'video_file_path'] as $medium => $field) {
            $asset = $row['_assets'][$field] ?? null;

            if (! blank($publication[$field] ?? null)
                || ! is_array($asset) || ($asset['status'] ?? null) !== 'hashed' || ! is_int($asset['bytes'] ?? null) || $asset['bytes'] < 1) {
                continue;
            }

            if (! in_array($asset['sha256'] ?? null, $judged, true)) {
                throw new RuntimeException(
                    "Production sermon {$row['id']} holds playable production {$medium} this run never judged, and its publication has no recording; "
                    .'match the recording or leave the run out (R2).',
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>|null
     */
    public function forService(array $bundle, int $index): ?array
    {
        if (! isset($bundle['production_binding'])) {
            return null;
        }

        return [
            ...$bundle['production_binding']['entries'][$index],
            'binding_hash' => $bundle['production_binding']['binding_hash'],
            'census_sha256' => $bundle['production_binding']['census_sha256'],
        ];
    }

    /**
     * Rechecked under apply's transaction before any graph write. A replay must
     * still own the exact target and retained history, then passes live graph/asset verification.
     *
     * @param  array<string, mixed>|null  $entry
     */
    public function verifyTarget(?array $entry, bool $lock = false): ?Sermon
    {
        if ($entry === null || $entry['target_sermon_id'] === null) {
            return null;
        }
        $this->guardHeld($entry['target_sermon_id']);
        $query = Sermon::query()->whereKey($entry['target_sermon_id']);
        $target = ($lock ? $query->lockForUpdate() : $query)->first();
        if (! $target instanceof Sermon) {
            throw new RuntimeException('Production census target is absent.');
        }
        $history = $target->getAttribute('media_replacement_history') ?? [];
        $matching = array_values(array_filter($history, fn (array $item): bool => ($item['binding_hash'] ?? null) === $entry['binding_hash']));
        if ($matching !== []) {
            // Eloquent's JSON cast stores whole-valued floats as integers.
            $expectedStoredRow = json_decode(json_encode($entry['previous_row'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            $storedRowHash = CanonicalJson::hash($matching[0]['previous_row'] ?? null);
            if (count($matching) !== 1 || ($matching[0]['processing_key'] ?? null) !== $entry['processing_key']
                || ($matching[0]['census_sha256'] ?? null) !== $entry['census_sha256']
                || ($storedRowHash !== $entry['previous_row_hash'] && $storedRowHash !== CanonicalJson::hash($expectedStoredRow))
                || $target->livestream_processing_id !== $entry['processing_key']
                || $target->slug !== $entry['previous_row']['slug']
                || ! $this->ownsReplacement($entry, $target)) {
                throw new RuntimeException('Production census replacement history or ownership differs.');
            }
            $row = $entry['previous_row'];
            $this->verifyOldBytes($row);

            return $target;
        }
        $observed = app(ProductionCensusExporter::class)->observeSermon($target->getRawOriginal());
        if (CanonicalJson::hash($observed) !== $entry['previous_row_hash']) {
            throw new RuntimeException('Production sermon or old media differs from the bound census.');
        }

        return $target;
    }

    /**
     * Every section target of a run's binding, rechecked as {@see self::verifyTarget()} checks the main one.
     *
     * @param  array<string, mixed>|null  $entry
     */
    public function verifySectionTargets(?array $entry, bool $lock = false): void
    {
        foreach ($entry['section_targets'] ?? [] as $section) {
            $this->verifyTarget($this->sectionEntry($entry, $section['section_key']), $lock);
        }
    }

    /**
     * The binding of one section's publication, shaped as a run's own entry so the replacement
     * path treats it the same way: a census-verified production row replaced in place.
     *
     * @param  array<string, mixed>|null  $entry
     * @return array<string, mixed>|null
     */
    public function sectionEntry(?array $entry, string $sectionKey): ?array
    {
        foreach ($entry['section_targets'] ?? [] as $section) {
            if (($section['section_key'] ?? null) === $sectionKey) {
                return [
                    'processing_key' => $entry['processing_key'],
                    'section_key' => $sectionKey,
                    'target_sermon_id' => $section['target_sermon_id'],
                    'corrections' => [],
                    'previous_row' => $section['previous_row'],
                    'previous_row_hash' => $section['previous_row_hash'],
                    'binding_hash' => $entry['binding_hash'],
                    'census_sha256' => $entry['census_sha256'],
                ];
            }
        }

        return null;
    }

    /**
     * A replayed replacement is still owned by its run: the run's sermon for the main
     * publication, the run's section for a section's.
     *
     * @param  array<string, mixed>  $entry
     */
    private function ownsReplacement(array $entry, Sermon $target): bool
    {
        if (! isset($entry['section_key'])) {
            return MediaProcessingLog::query()->where('processing_id', $entry['processing_key'])->where('sermon_id', $target->id)->exists();
        }

        return ServiceSection::query()
            ->where('published_sermon_id', $target->id)
            ->whereHas('processingLog', fn ($query) => $query->where('processing_id', $entry['processing_key']))
            ->exists();
    }

    /**
     * Bind each named section publication to its census row, and refuse a section publication
     * whose slug a census sermon already holds without a binding: on import that slug would
     * conflict with the unbound publication (233/235, review finding 4). A section publication that
     * is the main sermon under another key carries the main slug and is bound with it.
     *
     * @param  array<string, mixed>  $service
     * @param  array<int, array<string, mixed>>  $census
     * @param  array<string, int>  $sectionTargets
     * @return list<array{section_key: string, target_sermon_id: int, previous_row: array<string, mixed>, previous_row_hash: string}>
     */
    private function bindSectionTargets(array &$service, array $census, array $sectionTargets, ?string $mainSlug): array
    {
        $entries = [];
        $censusSlugs = array_column($census, 'slug');

        foreach ($service['media_graph']['publications'] as $publication) {
            $sectionKey = $publication['section_key'] ?? null;

            if ($sectionKey === null || $publication['slug'] === $mainSlug || isset($sectionTargets[$sectionKey])) {
                continue;
            }

            if (in_array($publication['slug'], $censusSlugs, true)) {
                throw new RuntimeException('Section publication slug belongs to an unmapped census sermon; enumerate its section target: '.$sectionKey);
            }
        }

        ksort($sectionTargets);

        foreach ($sectionTargets as $sectionKey => $target) {
            $publication = $this->sectionPublication($service, $sectionKey);
            $row = $census[$target] ?? null;

            if ($publication['slug'] === $mainSlug) {
                throw new RuntimeException('A section publication that is the main sermon is bound by the run, not as a section.');
            }

            if (! is_array($row)) {
                throw new RuntimeException('Production section target is absent from census.');
            }

            // The content type may differ: staging retyped the row as the section's talk (233 from
            // sermon to partner update), and the replacement applies that retype as a correction.
            if (! $this->sameService($row, $service)) {
                throw new RuntimeException('Production section target service identity differs from census.');
            }

            $this->validateOldAssets($row);
            $this->retarget($service, $publication['slug'], $row['slug'], true);
            $entries[] = [
                'section_key' => $sectionKey, 'target_sermon_id' => $target,
                'previous_row' => $row, 'previous_row_hash' => CanonicalJson::hash($row),
            ];
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $service
     * @param  array<int, true>  $targets
     */
    private function validateSectionTargets(array $entry, array $service, array &$targets): void
    {
        $sections = $entry['section_targets'] ?? [];

        if (! is_array($sections) || ! array_is_list($sections)) {
            throw new RuntimeException('Invalid production section targets.');
        }

        foreach ($sections as $section) {
            $target = is_array($section) ? ($section['target_sermon_id'] ?? null) : null;
            $row = is_array($section) ? ($section['previous_row'] ?? null) : null;

            if (! is_int($target) || $target < 1 || isset($targets[$target]) || ! is_array($row)
                || ! is_string($section['section_key'] ?? null)
                || ($row['id'] ?? null) !== $target
                || ($section['previous_row_hash'] ?? null) !== CanonicalJson::hash($row)
                || ! $this->sameService($row, $service)) {
                throw new RuntimeException('Invalid, duplicate or mismatched production section target.');
            }

            $this->guardHeld($target);
            $publication = $this->sectionPublication($service, $section['section_key']);

            if (($row['slug'] ?? null) !== $publication['slug']) {
                throw new RuntimeException('Production section target does not match its publication.');
            }

            $targets[$target] = true;
            $this->validateOldAssets($row);
            $this->guardPlayableIncumbent($row, $publication, $service);
        }
    }

    /**
     * The production rows a run absorbs (review blocker 2, 2026-11-23). A run that joined two
     * published parts carries how many it absorbed (`sermon_binding.absorbed_parts`); the mapping
     * must name exactly that many census rows, each of the same occasion and replacing nothing else.
     * Release later reads them from the survivor's replacement history, so a signed redirect can
     * only absorb a row this binding proved.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $service
     * @param  array<int, true>  $targets
     */
    private function validateAbsorbedTargets(array $entry, array $service, array &$targets): void
    {
        $absorbed = $entry['absorbed_targets'] ?? [];
        $expected = data_get($service, 'media_graph.metadata.sermon_binding.absorbed_parts', 0);

        if (! is_array($absorbed) || ! array_is_list($absorbed) || ! is_int($expected)) {
            throw new RuntimeException('Invalid production absorbed targets.');
        }

        if (count($absorbed) !== $expected) {
            throw new RuntimeException("The run absorbed {$expected} published part(s); its binding names ".count($absorbed).' absorbed target(s).');
        }

        if ($absorbed !== [] && ! is_int($entry['target_sermon_id'] ?? null)) {
            throw new RuntimeException('Absorbed parts need a replacement target to be absorbed into.');
        }

        foreach ($absorbed as $item) {
            $target = is_array($item) ? ($item['target_sermon_id'] ?? null) : null;
            $row = is_array($item) ? ($item['previous_row'] ?? null) : null;

            if (! is_int($target) || $target < 1 || ! is_array($row) || ($row['id'] ?? null) !== $target
                || ($item['previous_row_hash'] ?? null) !== CanonicalJson::hash($row)) {
                throw new RuntimeException('Invalid production absorbed target.');
            }

            if (isset($targets[$target]) || $target === $entry['target_sermon_id']) {
                throw new RuntimeException('Doubly mapped production sermon id.');
            }

            if (! $this->sameService($row, $service)) {
                throw new RuntimeException("Production absorbed target {$target} is not a sermon of this occasion.");
            }

            $this->guardHeld($target);
            $targets[$target] = true;
        }
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private function sectionPublication(array $service, string $sectionKey): array
    {
        $matches = array_values(array_filter(
            $service['media_graph']['publications'] ?? [],
            static fn (array $item): bool => ($item['section_key'] ?? null) === $sectionKey,
        ));

        if (count($matches) !== 1) {
            throw new RuntimeException('Production section target names no single publication: '.$sectionKey);
        }

        return $matches[0];
    }

    /** @param array<string, mixed> $row */
    private function verifyOldBytes(array $row): void
    {
        $observed = app(ProductionCensusExporter::class)->observeSermon(array_diff_key($row, ['_assets' => true]));
        if (CanonicalJson::hash($observed['_assets'] ?? []) !== CanonicalJson::hash($row['_assets'] ?? [])) {
            throw new RuntimeException('Retained media differs from the bound census.');
        }
    }

    /** @param array<string, mixed> $row */
    private function validateOldAssets(array $row): void
    {
        foreach ($row['_assets'] ?? [] as $asset) {
            if (! is_array($asset) || ! in_array($asset['status'] ?? null, ['hashed', 'missing'], true)
                || ! is_string($asset['disk'] ?? null) || ! is_string($asset['path'] ?? null)
                || ($asset['status'] === 'hashed' && (! is_string($asset['sha256'] ?? null) || ! is_int($asset['bytes'] ?? null)))) {
                throw new RuntimeException('Production census has unreadable or unhashed old media.');
            }
        }
    }

    /**
     * Hand-ruled fixes only: an enumerated allow-list, string values, nothing automatic.
     * A corrected service must be the run's own service, so identity stays checkable.
     *
     * @return array<string, string>
     */
    private function normaliseCorrections(mixed $corrections, mixed $target): array
    {
        if ($corrections === null || $corrections === []) {
            return [];
        }
        if (! is_array($corrections) || $target === null || array_is_list($corrections)) {
            throw new RuntimeException('Invalid production binding corrections.');
        }
        foreach ($corrections as $field => $value) {
            if (! in_array($field, self::CORRECTABLE_FIELDS, true) || ! is_string($value) || trim($value) === ''
                || ($field === 'service' && SermonService::tryFrom($value) === null)
                || ($field === 'reference' && (mb_strlen($value) > 255
                    || app(ScriptureReferenceResolver::class)->normalizeAll($value) === null
                    || app(SermonScriptureFilterIndexService::class)->entriesForReference($value) === []))) {
                throw new RuntimeException('Production binding correction is not allowed: '.$field);
            }
        }
        ksort($corrections);

        return $corrections;
    }

    /**
     * Point every publication that carried the run's main slug at the destination slug and
     * rehash the graph, so the reviewed graph is what will actually land.
     *
     * @param  array<string, mixed>  $service
     */
    private function retarget(array &$service, string $oldSlug, string $newSlug, bool $guardCollapse = false): void
    {
        if ($oldSlug === $newSlug) {
            return;
        }
        foreach ($service['media_graph']['publications'] as &$publication) {
            if ($guardCollapse && $publication['slug'] === $newSlug) {
                throw new RuntimeException('Production binding slug would collapse different publications.');
            }
            if ($publication['slug'] === $oldSlug) {
                $publication['slug'] = $newSlug;
            }
        }
        unset($publication);
        $outcomes = data_get($service, 'media_graph.metadata.historic_import.scripture_passage_outcomes');
        if (is_array($outcomes) && array_key_exists($oldSlug, $outcomes)) {
            $outcomes[$newSlug] = $outcomes[$oldSlug];
            unset($outcomes[$oldSlug]);
            data_set($service, 'media_graph.metadata.historic_import.scripture_passage_outcomes', $outcomes);
        }
        $service['media_graph']['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($service['media_graph']);
    }

    /**
     * A bound sermon's partial-recording flag and its provenance.
     *
     * Production's flag is kept as a union with the run's, since false is the column default and no richer record. An
     * operator's decision (`manual`, either way) is theirs, though: the flag stays as they set it and their ownership
     * keys stay on the merged metadata, so neither a set flag nor a later complete assessment undoes it (review finding
     * 15, 2026-11-23). The run's own assessment is still recorded beside it.
     *
     * @param  array<string, mixed>|string|null  $productionMetadata  production's `recording_metadata`, as a row or a census cell
     * @param  array<string, mixed>|null  $localMetadata
     * @return array{partial_recording: bool, recording_metadata: array<string, mixed>|null}
     */
    public static function boundRecording(bool $productionPartial, array|string|null $productionMetadata, bool $localPartial, ?array $localMetadata): array
    {
        $production = is_string($productionMetadata) ? json_decode($productionMetadata, true) : $productionMetadata;

        if (is_array($production) && ($production['partial_recording_source'] ?? null) === 'manual') {
            return [
                'partial_recording' => $productionPartial,
                'recording_metadata' => [...($localMetadata ?? []), ...array_intersect_key($production, array_flip(self::MANUAL_PARTIAL_KEYS))],
            ];
        }

        return ['partial_recording' => $productionPartial || $localPartial, 'recording_metadata' => $localMetadata];
    }

    /**
     * Whether the bound census row was first written by the processing pipeline rather than typed in.
     *
     * Decided from the census row, never the live one. A replacement gives the row the local run's
     * source type, so a row replaced before is judged by the row its oldest replacement recorded.
     * The census carries that history as the column's raw JSON. A missing or unreadable history
     * record or source type counts as hand-entered, which keeps the production text.
     *
     * @param  array<string, mixed>|null  $previousRow
     */
    public static function isPipelineMade(?array $previousRow): bool
    {
        $history = $previousRow['media_replacement_history'] ?? [];
        $history = is_string($history) ? json_decode($history, true) : $history;

        if (! is_array($history) || ! array_is_list($history)) {
            return false;
        }

        if ($history !== []) {
            $firstMade = is_array($history[0]) ? ($history[0]['previous_row'] ?? null) : null;

            return is_array($firstMade) && self::isPipelineMade($firstMade);
        }

        $source = $previousRow['source_type'] ?? null;
        $source = is_string($source) ? SermonSourceType::tryFrom($source) : null;

        return $source !== null && $source !== SermonSourceType::Manual;
    }

    /**
     * The fields a pipeline-made row takes from the local run (X16, amended by X18 and X20).
     *
     * A blank local value takes nothing: production's stays. A `curated` title or reference is
     * kept, and so is a preacher set by hand; the placeholder preacher never replaces a name.
     * A series the row already has is always kept: the local run often names the same series
     * differently, and nothing marks one corrected by hand.
     * The passage goes with its reference and the profile, source and confidence with their
     * preacher, so each group is taken whole or not at all. A group whose local reference or
     * preacher says the same as production's but lost its link is not taken either.
     *
     * A bound replacement and the fold into a retired run's sermon both decide by this rule.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    public static function fieldsTakenFromLocal(Sermon $target, array $attributes, bool $localPreacherIsPlaceholder): array
    {
        $fields = array_diff(self::PIPELINE_REPLACED_FIELDS, ['reference', 'scripture_passage_id']);

        if ($target->title_provenance === SermonTitleProvenance::Curated) {
            $fields = array_diff($fields, ['title']);
        }

        if (filled($target->series)) {
            $fields = array_diff($fields, ['series']);
        }

        $fields = array_values(array_filter(
            $fields,
            static fn (string $field): bool => ! self::isBlankField($field, $attributes[$field] ?? null),
        ));

        $reference = $attributes['reference'] ?? null;
        $losesPassage = $target->scripture_passage_id !== null && blank($attributes['scripture_passage_id'] ?? null)
            && self::sameReference($target->reference, $reference);

        if ($target->reference_provenance !== SermonReferenceProvenance::Curated && ! blank($reference) && ! $losesPassage) {
            $fields = [...$fields, 'reference', 'scripture_passage_id'];
        }

        $preacher = $attributes['preacher'] ?? null;
        $losesProfile = $target->preacher_id !== null && blank($attributes['preacher_id'] ?? null) && $target->preacher === $preacher;

        if ($target->preacher_source !== PreacherSource::Manual && ! $localPreacherIsPlaceholder && ! blank($preacher) && ! $losesProfile) {
            $fields = [...$fields, ...self::PIPELINE_PREACHER_FIELDS];
        }

        return $fields;
    }

    /**
     * Whether an editorial field holds nothing a visitor could read: null, an empty or whitespace
     * string, an empty list, or a list of nothing but those. `points` may be the column's raw JSON.
     */
    public static function isBlankField(string $field, mixed $value): bool
    {
        if ($field === 'points' && is_string($value)) {
            $decoded = json_decode($value, true);

            return json_last_error() === JSON_ERROR_NONE ? self::isBlankField($field, $decoded) : blank($value);
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (! self::isBlankField($field, $item)) {
                    return false;
                }
            }

            return true;
        }

        return blank($value);
    }

    /**
     * What this run's replacements emptied: each field a replaced production row held that is blank
     * on the live row now (X18), as audit differences naming the sermon and the field.
     *
     * The graph comparison cannot see this, because it masks a replaced sermon's editorial facts.
     * The evidence is the row the replacement recorded in `media_replacement_history`, which
     * {@see verifyTarget()} ties to the approved census. A passage, its filters or a preacher
     * profile may go with a reference or name that changed. A record that is missing, repeated or
     * incomplete is itself a difference, since nothing then shows the replacement was safe.
     *
     * @param  array<string, mixed>|null  $entry
     * @return list<array{path: string, expected: mixed, actual: mixed}>
     */
    public function blankedFields(?array $entry): array
    {
        if ($entry === null) {
            return [];
        }

        $targets = [$entry['target_sermon_id'], ...array_column($entry['section_targets'] ?? [], 'target_sermon_id')];
        $differences = [];

        foreach (array_filter($targets, is_int(...)) as $id) {
            $sermon = Sermon::query()->find($id);
            $records = array_values(array_filter(
                $sermon?->getAttribute('media_replacement_history') ?? [],
                static fn (array $record): bool => ($record['binding_hash'] ?? null) === $entry['binding_hash'],
            ));

            if (! $sermon instanceof Sermon || count($records) !== 1 || ! is_array($records[0]['previous_row'] ?? null)) {
                $differences[] = [
                    'path' => "production_sermon.{$id}.media_replacement_history",
                    'expected' => 'one record of the replaced row',
                    'actual' => count($records),
                ];

                continue;
            }

            foreach ($this->blankedSince($records[0], $sermon) as $field => $difference) {
                $differences[] = ['path' => "production_sermon.{$id}.{$field}", ...$difference];
            }
        }

        return $differences;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, array{expected: mixed, actual: mixed}>
     */
    private function blankedSince(array $record, Sermon $sermon): array
    {
        $before = $record['previous_row'];
        $after = $sermon->getRawOriginal();
        $blanked = [];

        foreach ([...self::PIPELINE_REPLACED_FIELDS, 'preacher', 'preacher_id'] as $field) {
            if (! array_key_exists($field, $before)) {
                $blanked[$field] = ['expected' => 'recorded before the replacement', 'actual' => 'not recorded'];

                continue;
            }

            $owner = self::LINKS[$field] ?? null;

            if (! self::isBlankField($field, $before[$field]) && self::isBlankField($field, $after[$field])
                && ($owner === null || ! $this->wasReplaced($owner, $before[$owner] ?? null, $after[$owner]))) {
                $blanked[$field] = ['expected' => $before[$field], 'actual' => $after[$field]];
            }
        }

        $filters = $record['previous_scripture_filters'] ?? null;

        if (! is_array($filters)) {
            $blanked['scripture_filters'] = ['expected' => 'recorded before the replacement', 'actual' => 'not recorded'];
        } elseif ($filters !== [] && $sermon->content_type->isSermon() && $sermon->scriptureFilters()->doesntExist()
            && ! $this->wasReplaced('reference', $before['reference'] ?? null, $after['reference'])) {
            $blanked['scripture_filters'] = [
                'expected' => array_map(static fn (array $filter): string => "{$filter['bible_book']} {$filter['bible_chapter']}", $filters),
                'actual' => [],
            ];
        }

        return $blanked;
    }

    /** Whether a reference or preacher now holds a different value, rather than the same one or none. */
    private function wasReplaced(string $field, ?string $before, ?string $after): bool
    {
        if (blank($after)) {
            return false;
        }

        return $field === 'reference' ? ! self::sameReference($before, $after) : $before !== $after;
    }

    /** The same reference, allowing for how it is written ("Romans 8:1-11", "Romans 8:1–11"). */
    public static function sameReference(?string $left, ?string $right): bool
    {
        if ($left === $right) {
            return true;
        }

        $resolver = app(ScriptureReferenceResolver::class);
        $normalised = blank($left) ? null : $resolver->normalizeAll($left);

        return $normalised !== null && ! blank($right) && $normalised === $resolver->normalizeAll($right);
    }

    /**
     * Hash of a graph for comparison with a live one. A replaced production sermon keeps its
     * own editorial facts, so only the media graph around them is compared.
     *
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>|null  $entry
     */
    public function comparableHash(array $graph, ?array $entry, bool $expected = false): string
    {
        return $this->comparableGraph($graph, $entry, $expected)['logical_hash'];
    }

    /**
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>|null  $entry
     * @return array<string, mixed>
     */
    public function comparableGraph(array $graph, ?array $entry, bool $expected = false): array
    {
        $rows = ($entry['target_sermon_id'] ?? null) === null ? [] : [$entry['previous_row']];

        foreach ($entry['section_targets'] ?? [] as $section) {
            $rows[] = $section['previous_row'];
        }

        if ($rows === []) {
            return $graph;
        }

        foreach ($rows as $row) {
            if ($expected) {
                foreach ($graph['publications'] as &$publication) {
                    if ($publication['slug'] === $row['slug']) {
                        $bound = self::boundRecording(
                            (bool) ($row['partial_recording'] ?? false),
                            $row['recording_metadata'] ?? null,
                            (bool) ($publication['partial_recording'] ?? false),
                            is_array($publication['recording_metadata'] ?? null) ? $publication['recording_metadata'] : null,
                        );
                        $publication['partial_recording'] = $bound['partial_recording'];
                        $publication['recording_metadata'] = $bound['recording_metadata'];
                    }
                }
                unset($publication);
            }
            $graph = $this->maskKeptEditorial($graph, $row['slug']);
        }

        $graph['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($graph);

        return $graph;
    }

    /**
     * The reviewed graph with the kept editorial facts blanked on publications at the production
     * slug, so the live graph of a replaced sermon compares with the bundle's on media alone.
     *
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    public function maskKeptEditorial(array $graph, string $slug): array
    {
        foreach ($graph['publications'] ?? [] as $index => $publication) {
            if (($publication['slug'] ?? null) === $slug) {
                foreach (self::MASKED_PUBLICATION_KEYS as $key) {
                    $graph['publications'][$index][$key] = null;
                }
            }
        }

        return $graph;
    }

    private function guardHeld(mixed $target): void
    {
        if (in_array($target, self::HELD_IDS, true)) {
            throw new RuntimeException('Production sermon is explicitly held back: '.$target);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $service
     * @param  array<string, string>  $corrections
     */
    private function sameService(array $row, array $service, array $corrections = []): bool
    {
        return substr((string) ($row['date'] ?? ''), 0, 10) === $service['date']
            && ($corrections['service'] ?? $row['service'] ?? null) === $service['service'];
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>|null
     */
    private function mainPublication(array $service): ?array
    {
        $publications = $service['media_graph']['publications'] ?? [];
        $main = array_values(array_filter($publications, fn (array $item): bool => ($item['section_key'] ?? null) === null));
        if ($main === [] && ($publications !== [] || $this->heldNoSermon($service))) {
            return null;
        }

        if (count($main) !== 1 || ($main[0]['date'] ?? null) !== $service['date'] || ($main[0]['service'] ?? null) !== $service['service']) {
            throw new RuntimeException('Production binding requires one main publication with matching service identity.');
        }

        $this->assertPublicationAssetRoles($service, $main[0], main: true);

        return $main[0];
    }

    /**
     * Whether the run's structure says its service held no sermon, so that songs may be all it brings (#1505).
     * A person has confirmed it by now: the export refuses a run whose absence nobody has.
     *
     * @param  array<string, mixed>  $service
     */
    private function heldNoSermon(array $service): bool
    {
        $structure = $service['media_graph']['metadata']['service_structure'] ?? null;

        return is_array($structure) && ServiceStructure::fromArray($structure)->assertsSermonAbsence();
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  list<int|string>  $sectionKeys
     */
    private function assertSectionOnlyBinding(array $service, mixed $target, array $sectionKeys): void
    {
        $publications = $service['media_graph']['publications'];
        $publishedKeys = array_column($publications, 'section_key');
        sort($publishedKeys, SORT_STRING);
        sort($sectionKeys, SORT_STRING);
        if ($target !== null || $publishedKeys !== $sectionKeys) {
            throw new RuntimeException('A section-only binding must explicitly replace every publication by section and has no main target.');
        }

        foreach ($publications as $publication) {
            $type = TalkType::tryFrom((string) ($publication['content_type'] ?? ''));
            if ($type === null || $type->isSermon() || ($publication['date'] ?? null) !== $service['date']
                || ($publication['service'] ?? null) !== $service['service']
                || (blank($publication['audio_file_path'] ?? null) && blank($publication['video_file_path'] ?? null))) {
                throw new RuntimeException('A section-only binding requires recorded talks with matching service identity.');
            }

            $this->assertPublicationAssetRoles($service, $publication, main: false);
        }
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  array<string, mixed>  $publication
     */
    private function assertPublicationAssetRoles(array $service, array $publication, bool $main): void
    {
        $roles = array_merge([], ...array_column($service['assets'], 'roles'));
        foreach (HistoricProcessingResultAssetRole::PUBLICATION_FIELDS as $field) {
            $path = $publication[$field] ?? null;
            if (! is_string($path) || $path === '') {
                continue;
            }

            $role = HistoricProcessingResultAssetRole::publicationField($publication['publication_key'], $field);
            if (! in_array($role, $roles, true) && (! $main || ! in_array('publication:main:'.$field, $roles, true))) {
                $label = $main ? 'main publication' : 'section publication';
                throw new RuntimeException("Production binding {$label} is missing a replacement asset role: {$field}");
            }
        }

    }

    /** @return array{sermons: array<int, array<string, mixed>>, sha256: string, header: array<string, mixed>} */
    private function readCensus(string $path): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot read production census.');
        }
        $digest = hash_init('sha256');
        $whole = hash_init('sha256');
        $header = null;
        $footer = null;
        $counts = [];
        $sermons = [];
        try {
            while (($line = fgets($handle)) !== false) {
                hash_update($whole, $line);
                $item = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($item) || $footer !== null) {
                    throw new RuntimeException('Invalid production census structure.');
                }
                if ($header === null) {
                    if (($item['tag'] ?? null) !== 'header' || ($item['format'] ?? null) !== 'crockenhill_identity_census'
                        || ($item['version'] ?? null) !== 1 || ($item['media_hashes'] ?? null) !== true
                        || ! is_array($item['counts'] ?? null) || ! isset($item['schema']['sermons'])) {
                        throw new RuntimeException('Production census requires complete identity export with media hashes.');
                    }
                    $header = $item;
                    $counts = array_fill_keys(array_keys($header['counts']), 0);
                } elseif (($item['tag'] ?? null) === 'footer') {
                    $footer = $item;
                    if (($footer['counts'] ?? null) !== $counts || $header['counts'] !== $counts
                        || ($footer['rows'] ?? null) !== array_sum($counts)
                        || ($footer['sha256'] ?? null) !== hash_final($digest)) {
                        throw new RuntimeException('Production census digest or counts mismatch.');
                    }

                    continue;
                } elseif (($item['tag'] ?? null) === 'row' && isset($counts[$item['table'] ?? '']) && is_array($item['row'] ?? null)) {
                    $counts[$item['table']]++;
                    if ($item['table'] === 'sermons') {
                        $id = $item['row']['id'] ?? null;
                        if (! is_int($id) || $id < 1 || isset($sermons[$id])) {
                            throw new RuntimeException('Production census has invalid or duplicate sermon ids.');
                        }
                        $sermons[$id] = $item['row'];
                    }
                } else {
                    throw new RuntimeException('Invalid production census row.');
                }
                hash_update($digest, $line);
            }
            if (! feof($handle) || $header === null || $footer === null) {
                throw new RuntimeException('Incomplete production census.');
            }
        } finally {
            fclose($handle);
        }

        return ['sermons' => $sermons, 'sha256' => hash_final($whole), 'header' => $header];
    }
}
