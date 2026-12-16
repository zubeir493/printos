<?php

namespace App\Filament\Forms\Components;

use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Support\Permissions;
use Closure;
use Filament\Forms\Components\Field;

class PermissionStudioField extends Field
{
    protected string $view = 'filament.forms.components.permission-studio';

    protected string|Closure $studioMode = 'role';

    protected string|Closure|null $roleName = null;

    protected string|Closure|null $scopeSummary = null;

    /** @var array<string, array<string, 'allow'|'deny'>>|Closure|null */
    protected array|Closure|null $baselinePermissions = null;

    protected bool|Closure $showSummaryBar = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rule(static function (PermissionStudioField $component): Closure {
            return static function (string $attribute, mixed $value, Closure $fail) use ($component): void {
                if (Permissions::isAdmin()) {
                    return;
                }

                $state = is_array($value) ? $value : [];

                if ($component->getStudioMode() === 'user') {
                    $record = $component->getRecord();

                    if (! $record instanceof User) {
                        return;
                    }

                    $resolved = Permissions::resolveUserPermissions($record, Permissions::cleanOverrides($state));
                } else {
                    $record = $component->getRecord();
                    $roleRecord = $record instanceof UserRoleRecord ? $record : null;
                    $resolved = Permissions::resolveRolePermissions($roleRecord, Permissions::cleanForRole($state, $roleRecord));
                }

                $violations = Permissions::exceedsCeiling($resolved);

                if ($violations !== []) {
                    $preview = implode(', ', array_slice($violations, 0, 3));
                    $more = count($violations) > 3 ? ' (+'.(count($violations) - 3).' more)' : '';
                    $fail("You cannot grant permissions you do not hold: {$preview}{$more}.");
                }
            };
        });
    }

    public function mode(string|Closure $mode): static
    {
        $this->studioMode = $mode;

        return $this;
    }

    public function roleName(string|Closure|null $name): static
    {
        $this->roleName = $name;

        return $this;
    }

    public function scopeSummary(string|Closure|null $summary): static
    {
        $this->scopeSummary = $summary;

        return $this;
    }

    /**
     * @param  array<string, array<string, 'allow'|'deny'>>|Closure|null  $baseline
     */
    public function baselinePermissions(array|Closure|null $baseline): static
    {
        $this->baselinePermissions = $baseline;

        return $this;
    }

    public function showSummaryBar(bool|Closure $show = true): static
    {
        $this->showSummaryBar = $show;

        return $this;
    }

    public function getStudioMode(): string
    {
        return (string) $this->evaluate($this->studioMode);
    }

    public function getRoleName(): ?string
    {
        $name = $this->evaluate($this->roleName);

        if ($name !== null) {
            return (string) $name;
        }

        $record = $this->getRecord();

        if ($record instanceof User) {
            return $record->loadMissing('userRole')->userRole?->name
                ?? $record->role?->name
                ?? 'Staff';
        }

        if ($record instanceof UserRoleRecord) {
            return $record->name ?: 'New blueprint';
        }

        return null;
    }

    public function getScopeSummary(): ?string
    {
        $summary = $this->evaluate($this->scopeSummary);

        if ($summary !== null) {
            return (string) $summary;
        }

        $record = $this->getRecord();

        if ($record instanceof User) {
            if ($role = $record->loadMissing('userRole')->userRole) {
                return $role->operationalScopeSummary();
            }

            return (new UserRoleRecord(['base_role' => $record->role]))->operationalScopeSummary();
        }

        if ($record instanceof UserRoleRecord) {
            return $record->operationalScopeSummary();
        }

        return null;
    }

    /**
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public function getBaselinePermissions(): array
    {
        $evaluated = $this->evaluate($this->baselinePermissions);

        if (is_array($evaluated)) {
            return $evaluated;
        }

        $record = $this->getRecord();

        if ($record instanceof User) {
            $record->loadMissing('userRole');

            if ($record->userRole) {
                return Permissions::resolveRolePermissions($record->userRole);
            }

            return Permissions::resolveDefaultsForBaseRole($record->role);
        }

        if ($record instanceof UserRoleRecord && $record->base_role) {
            return Permissions::resolveDefaultsForBaseRole($record->base_role);
        }

        return Permissions::resolveRolePermissions();
    }

    public function shouldShowSummaryBar(): bool
    {
        return (bool) $this->evaluate($this->showSummaryBar);
    }

    /**
     * @return array<string, mixed>
     */
    public function getStudioCatalog(): array
    {
        return Permissions::studioCatalog();
    }

    /**
     * @return list<string>
     */
    public function getLockedAbilities(): array
    {
        return Permissions::lockedAbilitiesFor();
    }
}
