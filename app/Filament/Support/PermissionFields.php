<?php

namespace App\Filament\Support;

use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Support\Permissions;
use App\UserRole;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Livewire\Component;

class PermissionFields
{
    /** @return array<string, array{label: string, roles: list<string>, abilities: array<string, string>}> */
    public static function groups(): array
    {
        return collect(config('permissions.groups'))
            ->except(['users', 'user-roles', 'settings', 'profile'])
            ->all();
    }

    /** @param list<Section> $groups */
    private static function panel(array $groups): Section
    {
        return Section::make('Permissions')
            ->compact()
            ->columnSpanFull()
            ->extraAttributes(['class' => '[&>.fi-section-header>.fi-section-header-content]:items-center'])
            ->afterHeader([
                TextInput::make('permission_search')
                    ->label('Search permissions')
                    ->hiddenLabel()
                    ->placeholder('Search permissions')
                    ->prefixIcon(Heroicon::OutlinedMagnifyingGlass, isInline: true)
                    ->type('search')
                    ->live(debounce: 300)
                    ->extraAttributes(['class' => 'w-48 max-w-full'])
                    ->extraInputAttributes(['x-on:keydown.enter.prevent' => ''])
                    ->dehydrated(false),
            ])
            ->schema([
                Text::make('No matching permissions.')
                    ->extraAttributes(['role' => 'status'])
                    ->visible(function (Component $livewire): bool {
                        $search = self::search($livewire);

                        return $search !== '' && collect(self::groups())
                            ->doesntContain(fn (array $group): bool => self::groupMatches($search, $group));
                    }),
                Group::make($groups)
                    ->key(fn (Component $livewire): string => self::search($livewire) === '' ? 'permission-groups' : 'permission-results')
                    ->extraAttributes(['class' => 'permission-groups'])
                    ->gap(false)
                    ->columnSpanFull(),
            ]);
    }

    public static function editor(string $statePath = 'permissions', ?string $inheritLabel = null): Section
    {
        $options = $inheritLabel === null
            ? ['allow' => 'Allow', 'deny' => 'Deny']
            : ['inherit' => $inheritLabel, 'allow' => 'Allow', 'deny' => 'Deny'];

        return self::panel(collect(self::groups())->map(function (array $group, string $key) use ($statePath, $options, $inheritLabel): Section {
            return self::groupSection($group)
                ->columns(['lg' => 2])
                ->schema(collect($group['abilities'])->map(function (string $label, string $ability) use ($statePath, $options, $inheritLabel, $key, $group): Radio {
                    $field = Radio::make("{$statePath}.{$key}.{$ability}")
                        ->label($label)
                        ->options($options)
                        ->in(array_keys($options))
                        ->visible(fn (Component $livewire): bool => self::matches(self::search($livewire), $group['label'].' '.$label))
                        ->dehydratedWhenHidden()
                        ->inline();

                    if ($inheritLabel !== null) {
                        return $field->formatStateUsing(fn (?string $state): string => $state ?? 'inherit');
                    }

                    return $field
                        ->formatStateUsing(fn (?string $state, ?UserRoleRecord $record): string => $state ?? self::roleDefault($record, $key, $ability))
                        ->dehydrateStateUsing(function (?string $state, ?UserRoleRecord $record) use ($key, $ability): ?string {
                            if ($state === self::roleDefault($record, $key, $ability)
                                && (! $record?->base_role || ! isset($record->permissions[$key][$ability]))) {
                                return null;
                            }

                            return $state;
                        });
                })->values()->all());
        })->values()->all());
    }

    /** @param array{label: string, abilities: array<string, string>} $group */
    private static function groupSection(array $group): Section
    {
        return Section::make($group['label'])
            ->compact()
            ->contained(false)
            ->extraAttributes(['class' => 'py-2.5'])
            ->columnSpanFull()
            ->collapsible(fn (Component $livewire): bool => self::search($livewire) === '')
            ->collapsed(fn (Component $livewire): bool => self::search($livewire) === '')
            ->visible(fn (Component $livewire): bool => self::groupMatches(self::search($livewire), $group))
            ->dehydratedWhenHidden();
    }

    /** @param array{label: string, abilities: array<string, string>} $group */
    private static function groupMatches(string $search, array $group): bool
    {
        return $search === '' || collect($group['abilities'])
            ->contains(fn (string $label): bool => self::matches($search, $group['label'].' '.$label));
    }

    private static function search(Component $livewire): string
    {
        $search = $livewire->data['permission_search'] ?? null;

        return is_string($search) ? Str::squish($search) : '';
    }

    private static function matches(string $search, string $label): bool
    {
        return $search === '' || Str::containsAll($label, explode(' ', $search), ignoreCase: true);
    }

    private static function roleDefault(?UserRoleRecord $record, string $group, string $ability): string
    {
        if (! $record?->base_role) {
            return 'deny';
        }

        $role = $record->base_role->value;

        if ($group === 'dashboard') {
            return $role === $ability ? 'allow' : 'deny';
        }

        $definition = config("permissions.groups.{$group}", []);
        $editorDefaults = config("permissions.role_editor_defaults.{$group}", []);
        $roles = $editorDefaults[$ability]
            ?? $definition['default_roles'][$ability]
            ?? $editorDefaults['*']
            ?? $definition['roles']
            ?? [];

        return in_array($role, $roles, true) ? 'allow' : 'deny';
    }

    public static function clean(?array $state): array
    {
        $permissions = [];

        foreach (self::groups() as $group => $definition) {
            foreach ($definition['abilities'] as $ability => $label) {
                $value = $state[$group][$ability] ?? null;

                if (in_array($value, ['allow', 'deny'], true)) {
                    $permissions[$group][$ability] = $value;
                }
            }
        }

        return $permissions;
    }

    public static function summary(User $user): array
    {
        $role = $user->loadMissing('userRole')->userRole;
        $roleName = $role?->name ?? ($user->role === UserRole::Admin ? 'Administrator' : $user->role?->name);
        $roleEntry = TextEntry::make('role_name')->label('Role')->state($roleName);

        if ($user->role === UserRole::Admin) {
            return [$roleEntry];
        }

        return [
            $roleEntry,
            self::panel(collect(self::groups())->map(fn (array $group, string $key): Section => self::groupSection($group)
                ->columns(['lg' => 3])
                ->schema(self::summaryEntries($user, $key, $group['label'], $group['abilities'])))->values()->all()),
        ];
    }

    private static function summaryEntries(User $user, string $group, string $groupLabel, array $abilities): array
    {
        return collect($abilities)->map(function (string $label, string $ability) use ($user, $group, $groupLabel): TextEntry {
            return TextEntry::make("access.{$group}.{$ability}")
                ->label($label)
                ->visible(fn (Component $livewire): bool => self::matches(self::search($livewire), $groupLabel.' '.$label))
                ->badge()
                ->state(function () use ($user, $group, $ability): string {
                    $override = $user->permission_overrides[$group][$ability] ?? null;

                    return match (Permissions::configured($user, $group, $ability)) {
                        true => $override ? 'Allowed by override' : 'Allowed by role',
                        false => $override ? 'Denied by override' : 'Denied by role',
                        default => self::inheritedLabel($user, $group, $ability),
                    };
                })
                ->color(fn (string $state): string => match (true) {
                    str_starts_with($state, 'Allowed') => 'success',
                    str_starts_with($state, 'Denied') => 'gray',
                    default => 'info',
                });
        })->values()->all();
    }

    private static function inheritedLabel(User $user, string $group, string $ability): string
    {
        if ($group === 'job-orders' || isset(config("permissions.groups.{$group}.default_roles")[$ability])) {
            return Permissions::legacyAccess($user, $group, $ability) ? 'Allowed by role default' : 'Denied by role default';
        }

        return Permissions::legacyAccess($user, $group) || in_array($group, ['data-visibility', 'dashboard'], true)
            ? 'Existing role rules'
            : 'Denied by role default';
    }
}
