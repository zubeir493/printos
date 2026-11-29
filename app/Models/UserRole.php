<?php

namespace App\Models;

use App\UserRole as RoleType;
use Database\Factories\UserRoleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UserRole extends Model
{
    /** @use HasFactory<UserRoleFactory> */
    use HasFactory;

    protected $fillable = ['name', 'permissions', 'operational_role'];

    protected $attributes = ['permissions' => '{}', 'base_role' => null, 'operational_role' => null];

    protected function casts(): array
    {
        return [
            'base_role' => RoleType::class,
            'operational_role' => RoleType::class,
            'permissions' => 'array',
        ];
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

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
