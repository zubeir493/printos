<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\UserRole as UserRoleRecord;
use App\Support\Permissions;
use App\UserRole;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\HasDatabaseNotifications;
use Illuminate\Notifications\Notifiable;
use NotificationChannels\WebPush\HasPushSubscriptions;
use NotificationChannels\WebPush\PushSubscription;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasDatabaseNotifications, HasFactory, HasPushSubscriptions, LogsActivity, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'user_role_id',
        'permission_overrides',
        'is_active',
    ];

    protected $attributes = [
        'user_role_id' => null,
        'permission_overrides' => null,
        'is_active' => true,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'role', 'user_role_id', 'permission_overrides', 'is_active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('user');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'permission_overrides' => 'array',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if (! $user->isDirty('user_role_id') || ! $user->user_role_id) {
                return;
            }

            $role = $user->userRole()->lockForUpdate()->firstOrFail();
            $user->role = $role->operationalType();
            $user->setRelation('userRole', $role);

            if ($role->isAdministrator()) {
                $user->permission_overrides = null;
            }
        });

        static::saved(function (User $user): void {
            Permissions::forgetUserCache($user);
        });

        static::deleted(function (User $user): void {
            Permissions::forgetUserCache($user);
        });
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin'
            && ($this->is_active ?? true)
            && $this->role instanceof UserRole;
    }

    public function userRole(): BelongsTo
    {
        return $this->belongsTo(UserRoleRecord::class);
    }

    public function hasOperationalRole(UserRole $role): bool
    {
        return $this->role === $role || Permissions::legacyRole($this) === $role;
    }

    /**
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public function effectivePermissions(?array $overrideOverrides = null): array
    {
        return Permissions::resolveUserPermissions($this, $overrideOverrides);
    }

    /**
     * @return array{allowed: int, denied: int, total: int}
     */
    public function overrideSummary(): array
    {
        if (Permissions::isAdmin($this)) {
            return ['allowed' => 0, 'denied' => 0, 'total' => 0];
        }

        $allowed = 0;
        $denied = 0;
        $editable = Permissions::editableGroups();

        foreach ($this->permission_overrides ?? [] as $group => $abilities) {
            if (! isset($editable[$group]) || ! is_array($abilities)) {
                continue;
            }

            foreach ($abilities as $ability => $decision) {
                if (! isset($editable[$group]['abilities'][$ability])) {
                    continue;
                }

                if ($decision === 'allow') {
                    $allowed++;
                } elseif ($decision === 'deny') {
                    $denied++;
                }
            }
        }

        return [
            'allowed' => $allowed,
            'denied' => $denied,
            'total' => $allowed + $denied,
        ];
    }

    public function assignedDesignJobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class, 'designer_id');
    }

    public function assignedTypistJobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class, 'typist_id');
    }

    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class)->withTimestamps();
    }

    /**
     * @return Collection<int, PushSubscription>
     */
    public function routeNotificationForWebPush(): Collection
    {
        return $this->pushSubscriptions()->get();
    }
}
