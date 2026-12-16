<?php

namespace App\Models;

use App\Support\Permissions;
use App\UserRole as RoleType;
use Database\Factories\UserRoleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class UserRole extends Model
{
    /** @use HasFactory<UserRoleFactory> */
    use HasFactory;

    use LogsActivity;

    protected $fillable = [
        'name',
        'description',
        'permissions',
        'operational_role',
        'source_role_id',
    ];

    protected $attributes = [
        'permissions' => '{}',
        'base_role' => null,
        'operational_role' => null,
        'description' => null,
        'source_role_id' => null,
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'description', 'operational_role', 'permissions', 'source_role_id'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('user_role');
    }

    protected function casts(): array
    {
        return [
            'base_role' => RoleType::class,
            'operational_role' => RoleType::class,
            'permissions' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (UserRole $role): void {
            Permissions::forgetRoleCache($role);
        });

        static::deleted(function (UserRole $role): void {
            Permissions::forgetRoleCache($role);
        });
    }

    public function operationalType(): RoleType
    {
        return $this->base_role ?? match ($this->operational_role) {
            null, RoleType::Admin => RoleType::Staff,
            default => $this->operational_role,
        };
    }

    public function isAdministrator(): bool
    {
        return $this->base_role === RoleType::Admin;
    }

    public function isSystem(): bool
    {
        return $this->base_role !== null;
    }

    public function canBeDeleted(): bool
    {
        return ! $this->isSystem() && ! $this->users()->exists();
    }

    /**
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public function resolvedPermissions(): array
    {
        return Permissions::resolveRolePermissions($this);
    }

    public function allowedPermissionsCount(): int
    {
        if ($this->isAdministrator()) {
            return Permissions::totalEditableAbilitiesCount();
        }

        $count = 0;

        foreach ($this->resolvedPermissions() as $abilities) {
            foreach ($abilities as $decision) {
                if ($decision === 'allow') {
                    $count++;
                }
            }
        }

        return $count;
    }

    public function operationalScopeSummary(): string
    {
        return match ($this->operationalType()) {
            RoleType::Admin => 'Full unrestricted access across all records, warehouses, and system settings.',
            RoleType::Design => 'Design scope: job orders are filtered to jobs where this user is the assigned designer.',
            RoleType::Typist => 'Typist scope: job orders are filtered to jobs where this user is the assigned typist.',
            RoleType::Production => 'Production floor scope: job orders are filtered to active production jobs awaiting completion.',
            RoleType::Warehouse => 'Warehouse scope: inventory, receipts, transfers, and dispatches are limited to assigned warehouses.',
            default => 'Standard scope: sees all records permitted by their blueprint without department ownership filters.',
        };
    }

    public function sourceRole(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_role_id');
    }

    public function derivedRoles(): HasMany
    {
        return $this->hasMany(self::class, 'source_role_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
