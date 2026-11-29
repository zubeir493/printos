<?php

namespace App\Filament\Resources\UserRoles;

use App\Filament\Pages\Settings;
use App\Filament\Resources\UserRoles\Pages\CreateUserRole;
use App\Filament\Resources\UserRoles\Pages\EditUserRole;
use App\Filament\Resources\UserRoles\Pages\ListUserRoles;
use App\Filament\Support\PermissionFields;
use App\Models\UserRole;
use App\UserRole as RoleType;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class UserRoleResource extends Resource
{
    protected static ?string $model = UserRole::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        if (! Gate::allows('manageUserRoles')) {
            return Response::deny();
        }

        return match ($action) {
            'viewAny', 'create' => Response::allow(),
            'update' => $record instanceof UserRole && ! $record->isAdministrator() ? Response::allow() : Response::deny(),
            default => Response::deny(),
        };
    }

    public static function settingsUrl(): string
    {
        return Settings::getUrl(parameters: ['section' => 'user-roles']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Group::make([
                TextInput::make('name')
                    ->label('Role name')
                    ->required()
                    ->maxLength(255)
                    ->unique(),
                Radio::make('operational_role')
                    ->label('Operational responsibilities')
                    ->helperText('Controls eligibility for job assignments, warehouse restrictions, and operational notifications.')
                    ->options(collect(RoleType::cases())
                        ->reject(fn (RoleType $role): bool => $role === RoleType::Admin)
                        ->mapWithKeys(fn (RoleType $role): array => [$role->value => $role->name])
                        ->all())
                    ->default(RoleType::Staff->value)
                    ->formatStateUsing(fn (?string $state): string => $state ?? RoleType::Staff->value)
                    ->required()
                    ->columns(['sm' => 3, 'lg' => 5])
                    ->columnSpanFull()
                    ->visible(fn (?UserRole $record): bool => ! $record?->base_role),
            ])->columns(['lg' => 2])->columnSpanFull(),
            PermissionFields::editor(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('name')
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('No user roles')
            ->columns([
                TextColumn::make('name')->label('Role')->searchable()->sortable(),
                TextColumn::make('users_count')->label('Users')->counts('users')->sortable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('New role')
                    ->authorize(fn (): bool => static::canCreate())
                    ->url(fn (): string => static::getUrl('create')),
            ])
            ->recordActions([
                EditAction::make()
                    ->authorize(fn (UserRole $record): bool => static::canEdit($record))
                    ->url(fn (UserRole $record): string => static::getUrl('edit', ['record' => $record])),
            ])
            ->recordUrl(fn (UserRole $record): ?string => static::canEdit($record)
                ? static::getUrl('edit', ['record' => $record])
                : null);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUserRoles::route('/'),
            'create' => CreateUserRole::route('/create'),
            'edit' => EditUserRole::route('/{record}/edit'),
        ];
    }
}
