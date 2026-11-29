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

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasDatabaseNotifications, HasFactory, HasPushSubscriptions, Notifiable;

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
    ];

    protected $attributes = [
        'user_role_id' => null,
        'permission_overrides' => null,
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
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin' && $this->role instanceof UserRole;
    }

    public function userRole(): BelongsTo
    {
        return $this->belongsTo(UserRoleRecord::class);
    }

    public function hasOperationalRole(UserRole $role): bool
    {
        return $this->role === $role || Permissions::legacyRole($this) === $role;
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
