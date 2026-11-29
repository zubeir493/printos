<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\EditUserPermissions;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Support\PermissionFields;
use App\Models\User;
use App\UserRole;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserCircle;

    protected static ?int $navigationSort = 900;

    public static function infolist(Schema $schema): Schema
    {
        return $schema->statePath('data')->components(fn (): array => [
            TextEntry::make('name'),
            TextEntry::make('email')->label('Email address'),
            ...PermissionFields::summary($schema->getRecord()),
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        return UserForm::configure($schema);
    }

    public static function editPermissionsAction(): Action
    {
        return Action::make('permissions')
            ->label('Edit permissions')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->authorize(fn (User $record): bool => Gate::allows('manageUserRoles') && $record->role !== UserRole::Admin)
            ->url(fn (User $record): string => static::getUrl('permissions', ['record' => $record]));
    }

    public static function table(Table $table): Table
    {
        return UsersTable::configure($table)
            ->recordUrl(fn ($record) => static::getUrl('view', ['record' => $record]));
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'view' => ViewUser::route('/{record}'),
            'edit' => EditUser::route('/{record}/edit'),
            'permissions' => EditUserPermissions::route('/{record}/permissions'),
        ];
    }
}
