<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Warehouse;
use App\Support\Permissions;
use App\UserRole as RoleType;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Account Details')
                ->compact()
                ->columnSpanFull()
                ->schema([
                    Grid::make(['lg' => 2])->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->label('Email address')
                            ->email()
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->maxLength(255),
                        TextInput::make('password')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn ($state): bool => filled($state))
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->helperText('Leave blank to keep the existing password.'),
                        Toggle::make('is_active')
                            ->label('Active account')
                            ->default(true)
                            ->helperText('Suspended users cannot sign in while keeping all historical records intact.')
                            ->disabled(fn (?User $record): bool => $record?->is(auth()->user()) ?? false)
                            ->visibleOn('edit'),
                    ]),
                ]),
            Section::make('Blueprint & Access Scope')
                ->description('Pick a reusable permission blueprint. You can fine-tune individual permissions right after saving.')
                ->compact()
                ->columnSpanFull()
                ->schema([
                    Select::make('user_role_id')
                        ->label('Role')
                        ->options(fn (): array => UserRole::query()
                            ->orderBy('name')
                            ->get()
                            ->reject(fn (UserRole $role): bool => ! Permissions::isAdmin()
                                && ($role->isAdministrator() || Permissions::exceedsCeiling($role->resolvedPermissions()) !== []))
                            ->pluck('name', 'id')
                            ->all())
                        ->rules([
                            Rule::exists('user_roles', 'id'),
                            function (): \Closure {
                                return function (string $attribute, mixed $value, \Closure $fail): void {
                                    if (! Permissions::isAdmin() && is_scalar($value)) {
                                        $role = UserRole::find($value);

                                        if ($role && ($role->isAdministrator() || Permissions::exceedsCeiling($role->resolvedPermissions()) !== [])) {
                                            $fail('You cannot assign a blueprint with permissions you do not hold.');
                                        }
                                    }
                                };
                            },
                        ])
                        ->default(fn (): ?int => UserRole::query()->where('base_role', RoleType::Staff->value)->value('id'))
                        ->required()
                        ->disabled(fn (?User $record): bool => $record?->is(auth()->user()) ?? false)
                        ->searchable()
                        ->live(),
                    Placeholder::make('blueprint_preview')
                        ->label('Blueprint overview')
                        ->content(function (Get $get, ?User $record): HtmlString {
                            $roleId = $get('user_role_id');
                            $role = is_scalar($roleId) ? UserRole::find($roleId) : $record?->userRole;

                            if (! $role) {
                                return new HtmlString('<span class="text-xs text-gray-500">Select a blueprint to preview its capabilities and data scope.</span>');
                            }

                            $capabilities = $role->isAdministrator()
                                ? 'Full unrestricted access'
                                : $role->allowedPermissionsCount().' capabilities enabled';
                            $scope = e($role->operationalScopeSummary());
                            $desc = $role->description ? '<div class="text-xs text-gray-700 mb-1">'.e($role->description).'</div>' : '';

                            return new HtmlString(
                                '<div class="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 space-y-1">'
                                .$desc
                                .'<div class="flex flex-wrap items-center gap-2 text-xs">'
                                ."<span class=\"inline-flex items-center rounded-full bg-indigo-50 px-2 py-0.5 font-semibold text-indigo-700\">{$capabilities}</span>"
                                ."<span class=\"text-gray-600\">{$scope}</span>"
                                .'</div></div>'
                            );
                        }),
                    Radio::make('override_transition')
                        ->label('Personal permission overrides')
                        ->options([
                            'clear' => 'Reset to the new blueprint (clear existing personal overrides)',
                            'keep' => 'Keep existing personal overrides on top of the new blueprint',
                        ])
                        ->default('clear')
                        ->dehydrated(false)
                        ->visible(function (Get $get, ?User $record, string $operation): bool {
                            if ($operation !== 'edit' || ! $record) {
                                return false;
                            }

                            $summary = $record->overrideSummary();

                            return $summary['total'] > 0 && (string) $get('user_role_id') !== (string) $record->user_role_id;
                        }),
                    Select::make('warehouse_ids')
                        ->label('Assigned warehouses')
                        ->options(fn (): array => Warehouse::orderBy('name')->pluck('name', 'id')->all())
                        ->multiple()
                        ->searchable()
                        ->exists(Warehouse::class, 'id')
                        ->visible(function (Get $get, ?User $record): bool {
                            $roleId = $get('user_role_id');

                            if ($record && (string) $record->user_role_id === (string) $roleId) {
                                return $record->hasOperationalRole(RoleType::Warehouse);
                            }

                            return is_scalar($roleId) && UserRole::find($roleId)?->operationalType() === RoleType::Warehouse;
                        })
                        ->dehydrated(false),
                ]),
        ]);
    }
}
