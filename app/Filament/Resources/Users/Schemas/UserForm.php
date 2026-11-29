<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Warehouse;
use App\UserRole as RoleType;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('email')->label('Email address')->email()->required()->unique(ignoreRecord: true)->maxLength(255),
            Select::make('user_role_id')
                ->label('Role')
                ->options(fn (): array => UserRole::query()->orderBy('name')->pluck('name', 'id')->all())
                ->exists(UserRole::class, 'id')
                ->default(fn (): ?int => UserRole::query()->where('base_role', RoleType::Staff->value)->value('id'))
                ->required()
                ->disabled(fn (?User $record): bool => $record?->is(auth()->user()) ?? false)
                ->searchable()
                ->live(),
            TextInput::make('password')
                ->password()
                ->dehydrated(fn ($state): bool => filled($state))
                ->required(fn (string $operation): bool => $operation === 'create')
                ->helperText('Leave blank to keep the existing password.'),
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
        ]);
    }
}
