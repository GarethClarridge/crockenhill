<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\RotaEntry;
use App\Enums\RotaRole;
use App\Enums\SermonService;
use Database\Factories\RotaServicePlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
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
 * @property int|null $preacher_id
 * @property string|null $preacher_name As typed for a visitor, or the chosen preacher's name when saved
 * @property string|null $passage
 * @property string|null $reader
 * @property string|null $childrens_talk_speaker
 * @property string|null $childrens_talk_subject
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
 * @property-read RotaChange|null $latestChange
 */
class RotaServicePlan extends Model implements RotaEntry
{
    /** @use HasFactory<RotaServicePlanFactory> */
    use HasFactory;

    /** The services a Sunday has. `other` is never planned here. */
    public const array SERVICES = [SermonService::Morning, SermonService::Evening];

    /** @var array<string, mixed> */
    protected $attributes = [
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
        'preacher_id',
        'preacher_name',
        'passage',
        'reader',
        'childrens_talk_speaker',
        'childrens_talk_subject',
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
            'preacher_id' => 'integer',
            'communion' => 'boolean',
            'needs_cover' => 'array',
            'not_held_here' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** The plan for a service, matched by date and by morning or evening. An `other` service has none. */
    public static function forService(string $date, ?SermonService $service): ?self
    {
        if (! in_array($service, self::SERVICES, true)) {
            return null;
        }

        return self::query()
            ->with(['preacher', 'sunday'])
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

    /** @return HasOne<RotaChange, $this> */
    public function latestChange(): HasOne
    {
        return $this->hasOne(RotaChange::class)->latestOfMany('id');
    }

    public function plannedPreacher(): ?string
    {
        return $this->preacher->name ?? $this->preacher_name;
    }

    /** The children's talk speaker and subject on one line. */
    public function childrensTalk(): ?string
    {
        return implode(' · ', array_filter([$this->childrens_talk_speaker, $this->childrens_talk_subject])) ?: null;
    }

    /** The mission speaker and partner on one line. */
    public function mission(): ?string
    {
        return implode(' · ', array_filter([$this->mission_speaker, $this->mission_partner])) ?: null;
    }

    public function isMorning(): bool
    {
        return $this->service === SermonService::Morning;
    }

    /** Who is down for a role, with the subject of a talk. */
    public function planned(RotaRole $role): ?string
    {
        return match ($role) {
            RotaRole::Leader => $this->leader,
            RotaRole::Preacher => $this->plannedPreacher(),
            RotaRole::Reader => $this->reader,
            RotaRole::ChildrensTalk => $this->childrensTalk(),
            RotaRole::Mission => $this->mission(),
            RotaRole::CommunionLeader => $this->communion_leader,
            RotaRole::CommunionPrayer => $this->communion_prayer,
            RotaRole::CommunionDistribution => $this->communion_distribution,
        };
    }

    public function notHeldLabel(): ?string
    {
        return $this->not_held_here ? implode(' · ', array_filter(['Not held here', $this->not_held_reason])) : null;
    }

    public function needsCover(RotaRole $role): bool
    {
        return in_array($role->value, $this->needs_cover, true);
    }

    /** Whether somebody still has to be found: a role marked as needing cover, or no leader or preacher. */
    public function hasGap(): bool
    {
        return ! $this->not_held_here
            && ($this->needs_cover !== [] || blank($this->leader) || blank($this->plannedPreacher()));
    }

    /** Adding a year makes an empty plan for every service, which says nothing about any of them. */
    public function isEmpty(): bool
    {
        return array_filter($this->summary(), static fn (?string $value): bool => $value !== null) === [];
    }

    public function summary(): array
    {
        $cover = array_map(static fn (string $role): string => RotaRole::from($role)->label(), $this->needs_cover);

        return [
            'Leader' => $this->leader,
            'Preacher' => $this->preacher_id === null && $this->preacher_name !== null
                ? $this->preacher_name.' (visitor)'
                : $this->plannedPreacher(),
            'Passage' => $this->passage,
            'Bible reader' => $this->reader,
            'Children’s talk' => $this->childrens_talk_speaker,
            'Children’s talk subject' => $this->childrens_talk_subject,
            'Mission' => $this->mission_speaker,
            'Mission partner' => $this->mission_partner,
            'Prayer topics' => $this->prayer_topics,
            'Communion' => $this->communion ? 'Yes' : null,
            RotaRole::CommunionLeader->label() => $this->communion_leader,
            RotaRole::CommunionPrayer->label() => $this->communion_prayer,
            RotaRole::CommunionDistribution->label() => $this->communion_distribution,
            'Needs cover' => $cover === [] ? null : implode(', ', $cover),
            'Status' => $this->notHeldLabel(),
        ];
    }

    public function changeKeys(): array
    {
        return ['rota_sunday_id' => $this->rota_sunday_id, 'rota_service_plan_id' => $this->id];
    }
}
