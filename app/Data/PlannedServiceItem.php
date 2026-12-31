<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaRole;
use App\Enums\ServiceSectionType;
use App\Models\RotaServicePlan;

/**
 * One item in a planned order of service.
 *
 * An item with a role is filled in by the rota: it holds no words of its own, so it always says what
 * the rota says now. Every other item holds what was typed or chosen.
 */
final readonly class PlannedServiceItem
{
    /** The parts of a service the rota fills in, in their usual order. */
    public const array ROTA_ROLES = [
        RotaRole::ChildrensTalk,
        RotaRole::Mission,
        RotaRole::Reader,
        RotaRole::Preacher,
        RotaRole::CommunionLeader,
    ];

    /**
     * @param  string|null  $title  As typed, or the chosen song's title. Always null for an item with a role
     */
    private function __construct(
        public ServiceSectionType $type,
        public ?RotaRole $role,
        public ?string $title = null,
        public ?int $songId = null,
    ) {}

    public static function typed(ServiceSectionType $type, ?string $title = null, ?int $songId = null): self
    {
        return new self($type, null, $title, $type === ServiceSectionType::Song ? $songId : null);
    }

    /** Null for a role that is not a part of the service, such as the leader. */
    public static function fromRota(RotaRole $role): ?self
    {
        $type = match ($role) {
            RotaRole::ChildrensTalk, RotaRole::Mission => ServiceSectionType::ShortTalk,
            RotaRole::Reader => ServiceSectionType::BibleReading,
            RotaRole::Preacher => ServiceSectionType::Sermon,
            RotaRole::CommunionLeader => ServiceSectionType::Other,
            default => null,
        };

        return $type === null ? null : new self($type, $role);
    }

    /** Reads one back from storage or the page, or null when it is not an item. */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }

        if (is_string($data['role'] ?? null) && $data['role'] !== '') {
            $role = RotaRole::tryFrom($data['role']);

            return $role === null ? null : self::fromRota($role);
        }

        $type = is_string($data['section_type'] ?? null) ? ServiceSectionType::tryFrom($data['section_type']) : null;
        $title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
        $songId = is_numeric($data['song_id'] ?? null) ? (int) $data['song_id'] : null;

        return $type === null ? null : self::typed($type, $title === '' ? null : $title, $songId);
    }

    /** @return array{section_type: string, role: string|null, title: string|null, song_id: int|null} */
    public function toArray(): array
    {
        return [
            'section_type' => $this->type->value,
            'role' => $this->role?->value,
            'title' => $this->title,
            'song_id' => $this->songId,
        ];
    }

    public function label(): string
    {
        return match ($this->role) {
            null => $this->type === ServiceSectionType::BibleReading ? 'Bible reading' : $this->type->label(),
            RotaRole::Reader => 'Bible reading',
            RotaRole::Preacher => 'Sermon',
            RotaRole::Mission => 'Mission',
            RotaRole::CommunionLeader => 'Communion',
            default => $this->role->label(),
        };
    }

    /** Whether this says too little without words of its own. A song can wait to be chosen. */
    public function needsTitle(): bool
    {
        return $this->role === null && in_array($this->type, [
            ServiceSectionType::BibleReading,
            ServiceSectionType::ShortTalk,
            ServiceSectionType::Sermon,
            ServiceSectionType::Other,
        ], true);
    }

    public function isSongToChoose(): bool
    {
        return $this->type === ServiceSectionType::Song && $this->title === null;
    }

    /** Whether it is still part of the service. The rota may since have dropped the communion, talk or mission slot. */
    public function isOn(RotaServicePlan $plan): bool
    {
        return $this->role === null || $plan->hasRole($this->role);
    }
}
