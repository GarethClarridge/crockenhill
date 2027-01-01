<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\RotaEntry;
use App\Data\RotaDuty;
use App\Enums\RotaMaterial;
use App\Enums\RotaRole;
use App\Enums\SermonService;
use Carbon\CarbonInterface;
use Database\Factories\RotaServicePlanFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Who is due to do what at one Sunday service.
 *
 * It says what was planned, not what happened, so it never overrules a recording or anything a
 * person has confirmed. The names are for admins only and never reach a public or members' page.
 *
 * @property int $id
 * @property int $rota_sunday_id
 * @property SermonService $service
 * @property string|null $leader
 * @property int|null $leader_preacher_id
 * @property int|null $preacher_id
 * @property string|null $preacher_name As typed, or the chosen preacher's name when saved, as for the leader and children's talk
 * @property string|null $sermon_series
 * @property string|null $sermon_title
 * @property string|null $passage
 * @property string|null $reader
 * @property bool $has_childrens_talk Mornings only. Off keeps the details below out of use until it is on again, so ask {@see hasRole()}
 * @property string|null $childrens_talk_speaker
 * @property int|null $childrens_talk_preacher_id
 * @property string|null $childrens_talk_series
 * @property string|null $childrens_talk_subject Its title
 * @property bool $has_mission_slot Mornings only, and off works the same way
 * @property string|null $mission_speaker
 * @property string|null $mission_partner The organisation or person the slot is about
 * @property string|null $prayer_topics Evenings only; mornings have the children's talk and mission instead
 * @property bool $communion
 * @property string|null $communion_leader
 * @property string|null $communion_prayer
 * @property string|null $communion_distribution
 * @property list<string> $needs_cover {@see RotaRole} values
 * @property bool $not_held_here
 * @property string|null $not_held_reason
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read RotaSunday $sunday
 * @property-read Preacher|null $preacher
 * @property-read Preacher|null $leaderProfile
 * @property-read Preacher|null $childrensTalkProfile
 * @property-read RotaChange|null $latestChange
 * @property-read Collection<int, RotaSeriesItem> $seriesItems The children's talk or sermon as part of a series, at most one of each
 */
class RotaServicePlan extends Model implements RotaEntry
{
    /** @use HasFactory<RotaServicePlanFactory> */
    use HasFactory;

    /** The services a Sunday has. `other` is never planned here. */
    public const array SERVICES = [SermonService::Morning, SermonService::Evening];

    /** @var array<string, mixed> */
    protected $attributes = [
        'has_childrens_talk' => true,
        'has_mission_slot' => true,
        'communion' => false,
        'needs_cover' => '[]',
        'not_held_here' => false,
        'version' => 1,
    ];

    /** @var list<string> */
    protected $fillable = [
        'rota_sunday_id',
        'service',
        'leader',
        'leader_preacher_id',
        'preacher_id',
        'preacher_name',
        'sermon_series',
        'sermon_title',
        'passage',
        'reader',
        'has_childrens_talk',
        'childrens_talk_speaker',
        'childrens_talk_preacher_id',
        'childrens_talk_series',
        'childrens_talk_subject',
        'has_mission_slot',
        'mission_speaker',
        'mission_partner',
        'prayer_topics',
        'communion',
        'communion_leader',
        'communion_prayer',
        'communion_distribution',
        'needs_cover',
        'not_held_here',
        'not_held_reason',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rota_sunday_id' => 'integer',
            'service' => SermonService::class,
            'leader_preacher_id' => 'integer',
            'preacher_id' => 'integer',
            'has_childrens_talk' => 'boolean',
            'childrens_talk_preacher_id' => 'integer',
            'has_mission_slot' => 'boolean',
            'communion' => 'boolean',
            'needs_cover' => 'array',
            'not_held_here' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** Communion is usually on the first Sunday evening and the third Sunday morning of the month. */
    public static function usuallyHasCommunion(CarbonInterface $sunday, SermonService $service): bool
    {
        return match ($service) {
            SermonService::Evening => $sunday->day <= 7,
            SermonService::Morning => $sunday->day >= 15 && $sunday->day <= 21,
            SermonService::Other => false,
        };
    }

    /** The plan for a service, matched by date and by morning or evening. An `other` service has none. */
    public static function forService(string $date, ?SermonService $service): ?self
    {
        if (! in_array($service, self::SERVICES, true)) {
            return null;
        }

        return self::query()
            ->with(['preacher', 'leaderProfile', 'childrensTalkProfile', 'sunday'])
            ->where('service', $service)
            ->whereHas('sunday', fn ($query) => $query->whereDate('date', $date))
            ->first();
    }

    /** @return BelongsTo<RotaSunday, $this> */
    public function sunday(): BelongsTo
    {
        return $this->belongsTo(RotaSunday::class, 'rota_sunday_id');
    }

    /** @return BelongsTo<Preacher, $this> */
    public function preacher(): BelongsTo
    {
        return $this->belongsTo(Preacher::class);
    }

    /** @return BelongsTo<Preacher, $this> */
    public function leaderProfile(): BelongsTo
    {
        return $this->belongsTo(Preacher::class, 'leader_preacher_id');
    }

    /** @return BelongsTo<Preacher, $this> */
    public function childrensTalkProfile(): BelongsTo
    {
        return $this->belongsTo(Preacher::class, 'childrens_talk_preacher_id');
    }

    /** @return HasOne<RotaChange, $this> */
    public function latestChange(): HasOne
    {
        return $this->hasOne(RotaChange::class)->latestOfMany('id');
    }

    /** @return HasMany<RotaSeriesItem, $this> */
    public function seriesItems(): HasMany
    {
        return $this->hasMany(RotaSeriesItem::class);
    }

    public function seriesItem(RotaMaterial $material): ?RotaSeriesItem
    {
        return $this->seriesItems->firstWhere('material', $material);
    }

    /** @return array{series: string|null, title: string|null, passage: string|null} What the children's talk or sermon is about, without who gives it */
    public function material(RotaMaterial $material): array
    {
        return match ($material) {
            RotaMaterial::ChildrensTalk => ['series' => $this->childrens_talk_series, 'title' => $this->childrens_talk_subject, 'passage' => null],
            RotaMaterial::Sermon => ['series' => $this->sermon_series, 'title' => $this->sermon_title, 'passage' => $this->passage],
        };
    }

    /** Why this service has no children's talk or sermon at Crockenhill, or null when it has. */
    public function whyWithout(RotaMaterial $material): ?string
    {
        return match (true) {
            $this->not_held_here => $this->notHeldLabel(),
            ! $this->hasRole($material->role()) => 'No '.lcfirst($material->role()->label()).' this '.$this->service->value,
            default => null,
        };
    }

    public function plannedPreacher(): ?string
    {
        return $this->preacher->name ?? $this->preacher_name;
    }

    public function plannedLeader(): ?string
    {
        return $this->leaderProfile->name ?? $this->leader;
    }

    private function plannedChildrensTalkSpeaker(): ?string
    {
        return $this->childrensTalkProfile->name ?? $this->childrens_talk_speaker;
    }

    /** Whoever is down to give the children's talk or sermon, whether or not there is one. */
    public function speaker(RotaMaterial $material): ?string
    {
        return match ($material) {
            RotaMaterial::ChildrensTalk => $this->plannedChildrensTalkSpeaker(),
            RotaMaterial::Sermon => $this->plannedPreacher(),
        };
    }

    /** The sermon's series and title on one line. */
    public function sermon(): ?string
    {
        return implode(' · ', array_filter([$this->sermon_series, $this->sermon_title])) ?: null;
    }

    /** The children's talk speaker, series and title on one line. */
    private function childrensTalk(): ?string
    {
        return implode(' · ', array_filter([$this->plannedChildrensTalkSpeaker(), $this->childrens_talk_series, $this->childrens_talk_subject])) ?: null;
    }

    /** The mission speaker and partner organisation on one line. */
    private function mission(): ?string
    {
        return implode(' · ', array_filter([$this->mission_speaker, $this->mission_partner])) ?: null;
    }

    public function isMorning(): bool
    {
        return $this->service === SermonService::Morning;
    }

    /**
     * Whether this service has a role at all, filled or not. This is the one answer to whether a
     * children's talk or mission slot is on: nothing kept for one that is off may be used.
     */
    public function hasRole(RotaRole $role): bool
    {
        return in_array($role, $this->roles(), true);
    }

    /** Whether a children's talk or mission slot this service could have was switched off on purpose. */
    public function omits(RotaRole $role): bool
    {
        return $this->isMorning() && match ($role) {
            RotaRole::ChildrensTalk => ! $this->has_childrens_talk,
            RotaRole::Mission => ! $this->has_mission_slot,
            default => false,
        };
    }

    /** Who was named for a role, with what a talk is about. {@see duty()} adds who does it when nobody was. */
    public function planned(RotaRole $role): ?string
    {
        return ! $this->hasRole($role) ? null : match ($role) {
            RotaRole::Leader => $this->plannedLeader(),
            RotaRole::Preacher => $this->plannedPreacher(),
            RotaRole::Reader => $this->reader,
            RotaRole::ChildrensTalk => $this->childrensTalk(),
            RotaRole::Mission => $this->mission(),
            RotaRole::CommunionLeader => $this->communion_leader,
            RotaRole::CommunionPrayer => $this->communion_prayer,
            RotaRole::CommunionDistribution => $this->communion_distribution,
        };
    }

    /** What a talk or the sermon is about, without who gives it. */
    public function subject(RotaRole $role): ?string
    {
        return ! $this->hasRole($role) ? null : (implode(' · ', array_filter(match ($role) {
            RotaRole::ChildrensTalk => [$this->childrens_talk_series, $this->childrens_talk_subject],
            RotaRole::Mission => [$this->mission_partner],
            RotaRole::Preacher => [$this->sermon()],
            default => [],
        })) ?: null);
    }

    public function notHeldLabel(): ?string
    {
        return $this->not_held_here ? implode(' · ', array_filter(['No service at Crockenhill', $this->not_held_reason])) : null;
    }

    /** Who was named for a role, without what a talk is about. They may still need cover. */
    public function namedPerson(RotaRole $role): ?string
    {
        return ! $this->hasRole($role) ? null : match ($role) {
            RotaRole::ChildrensTalk => $this->plannedChildrensTalkSpeaker(),
            RotaRole::Mission => $this->mission_speaker,
            default => $this->planned($role),
        };
    }

    /**
     * Who is down for a role, and whether they were named for it or do it as usual (#1600).
     *
     * Worked out each time and never saved, so it follows a change of leader. A role that needs cover
     * has only the person named for it, as the usual one can't do it.
     */
    public function duty(RotaRole $role): RotaDuty
    {
        $named = $this->namedPerson($role);
        $usual = filled($named) || $this->needsCover($role) ? null : $this->usualPerson($role);

        return $usual === null ? new RotaDuty($named) : new RotaDuty($usual, $role->usuallyDoneBy($this->service));
    }

    /**
     * Who does a role unless somebody else is named for it, such as the leader reading the Bible.
     * Nobody while the person they follow is not settled.
     */
    public function usualPerson(RotaRole $role): ?string
    {
        $source = $role->usuallyDoneBy($this->service);

        return $source === null || ! $this->hasRole($role) ? null : $this->settledPerson($source);
    }

    /** Whether somebody else is needed for a role this service has. */
    public function needsCover(RotaRole $role): bool
    {
        return in_array($role->value, $this->needs_cover, true) && $this->hasRole($role);
    }

    /**
     * Who can be relied on to do a role, named for it or as usual: nobody when it needs cover, or when
     * the service is not held here. Compare with a recording, or name a speaker, only by this.
     */
    public function settledPerson(RotaRole $role): ?string
    {
        return $this->not_held_here || $this->needsCover($role) ? null : $this->duty($role)->person;
    }

    /**
     * What still needs arranging: each role marked as needing cover, and the leader and preacher when
     * nobody is named. Any other blank role is optional.
     *
     * @return list<RotaRole>
     */
    public function rolesToFill(): array
    {
        if ($this->not_held_here) {
            return [];
        }

        return array_values(array_filter($this->roles(), fn (RotaRole $role): bool => $this->needsCover($role)
            || (in_array($role, RotaRole::required(), true) && blank($this->namedPerson($role)))));
    }

    /** Whether somebody still has to be found. */
    public function hasGap(): bool
    {
        return $this->rolesToFill() !== [];
    }

    /** @return list<RotaRole> */
    private function roles(): array
    {
        return RotaRole::at($this->service, $this->communion, $this->has_childrens_talk, $this->has_mission_slot);
    }

    /** Adding a year makes an empty plan for every service, which says nothing about any of them. */
    public function isEmpty(): bool
    {
        return array_filter($this->summary(), static fn (?string $value): bool => $value !== null) === [];
    }

    /** Whether anybody has filled in anything. Communion alone doesn't count, as a new year plans it by itself. */
    public function hasDetails(): bool
    {
        return array_filter(Arr::except($this->summary(), 'Communion'), static fn (?string $value): bool => $value !== null) !== [];
    }

    /**
     * Details kept for a slot that is switched off stay in, so the history shows the switch and never
     * says they were removed. To show a plan, use {@see planned()}.
     */
    public function summary(): array
    {
        $cover = array_map(static fn (string $role): string => RotaRole::from($role)->label(), $this->needs_cover);

        return [
            'Leader' => $this->listedOrTyped($this->leader_preacher_id, $this->plannedLeader()),
            'Children’s talk slot' => $this->omits(RotaRole::ChildrensTalk) ? 'off' : null,
            'Children’s talk speaker' => $this->listedOrTyped($this->childrens_talk_preacher_id, $this->plannedChildrensTalkSpeaker()),
            'Children’s talk series' => $this->childrens_talk_series,
            'Children’s talk title' => $this->childrens_talk_subject,
            'Mission slot' => $this->omits(RotaRole::Mission) ? 'off' : null,
            'Mission slot speaker' => $this->mission_speaker,
            'Partner organisation' => $this->mission_partner,
            'Prayer topics' => $this->prayer_topics,
            'Bible reader' => $this->reader,
            'Preacher' => $this->listedOrTyped($this->preacher_id, $this->plannedPreacher()),
            'Sermon series' => $this->sermon_series,
            'Sermon title' => $this->sermon_title,
            'Passage' => $this->passage,
            'Communion' => $this->communion ? 'Yes' : null,
            RotaRole::CommunionLeader->label() => $this->communion_leader,
            RotaRole::CommunionPrayer->label() => $this->communion_prayer,
            RotaRole::CommunionDistribution->label() => $this->communion_distribution,
            'Needs cover' => $cover === [] ? null : implode(', ', $cover),
            'Status' => $this->notHeldLabel(),
        ];
    }

    public function meaningsOfBlank(): array
    {
        $meanings = $this->isMorning() ? ['Children’s talk slot' => 'on', 'Mission slot' => 'on'] : [];

        foreach ($this->roles() as $role) {
            if ($source = $role->usuallyDoneBy($this->service)) {
                $meanings[$role->label()] = "whoever is {$source->doing()}";
            }
        }

        return $meanings;
    }

    /** So the history shows when a name that was typed in is later chosen from the list. */
    private function listedOrTyped(?int $preacherId, ?string $name): ?string
    {
        return $preacherId === null && $name !== null ? $name.' (typed in)' : $name;
    }

    public function changeKeys(): array
    {
        return ['rota_sunday_id' => $this->rota_sunday_id, 'rota_service_plan_id' => $this->id];
    }
}
