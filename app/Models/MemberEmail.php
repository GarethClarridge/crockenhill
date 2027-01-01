<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MemberEmailSource;
use App\Services\Members\MemberAccess;
use Database\Factories\MemberEmailFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An email address that belongs to a church member. Only the address is kept: no name or phone number.
 *
 * @property int $id
 * @property string $email
 * @property MemberEmailSource $source
 * @property bool $make_admin Whether the account that confirms this address becomes an administrator.
 * @property ?int $added_by_user_id
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class MemberEmail extends Model
{
    /** @use HasFactory<MemberEmailFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['email', 'source', 'make_admin', 'added_by_user_id'];

    protected static function booted(): void
    {
        static::saved(static fn () => app(MemberAccess::class)->forget());
        static::deleted(static fn () => app(MemberAccess::class)->forget());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['source' => MemberEmailSource::class, 'make_admin' => 'boolean', 'added_by_user_id' => 'integer'];
    }

    /**
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => self::normalise($value));
    }

    /**
     * The form in which User stores an address, so that the two can be compared exactly.
     */
    public static function normalise(string $email): string
    {
        return strtolower(trim($email));
    }
}
