<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\UserRoles\UserRoleResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\EditUserPermissions;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Support\PermissionFields;
use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Services\Auth\BlueprintService;
use App\Support\Permissions;
use App\UserRole;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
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
            Section::make('Account Overview')
                ->compact()
                ->columnSpanFull()
                ->schema([
                    Grid::make(['sm' => 2, 'lg' => 4])->schema([
                        TextEntry::make('name'),
                        TextEntry::make('email')->label('Email address'),
                        TextEntry::make('blueprint_name')
                            ->label('Blueprint')
                            ->badge()
                            ->color('primary')
                            ->state(function () use ($schema): string {
                                /** @var User $record */
                                $record = $schema->getRecord();
                                $record->loadMissing('userRole');

                                return $record->userRole?->name
                                    ?? (Permissions::isAdmin($record) ? 'Administrator' : ($record->role?->name ?? 'Unassigned'));
                            }),
                        TextEntry::make('account_status')
                            ->label('Status')
                            ->badge()
                            ->state(fn (): string => $schema->getRecord()->is_active ? 'Active' : 'Suspended')
                            ->color(fn (string $state): string => $state === 'Active' ? 'success' : 'danger'),
                    ]),
                ]),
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
            ->color('gray')
            ->authorize(fn (User $record): bool => self::canEditUserPermissions($record))
            ->url(fn (User $record): string => static::getUrl('permissions', ['record' => $record]));
    }

    public static function saveAsBlueprintAction(?Closure $liveOverridesResolver = null, ?Closure $afterSaved = null): Action
    {
        return Action::make('save_as_blueprint')
            ->label('Save as blueprint')
            ->icon(Heroicon::OutlinedBookmarkSquare)
            ->color('gray')
            ->authorize(fn (User $record): bool => self::canManageBlueprints() && ! Permissions::isAdmin($record))
            ->modalHeading(fn (User $record): string => "Save {$record->name}'s permissions as blueprint")
            ->modalDescription('Capture this user\'s effective permissions into a reusable preset so future users can adopt it in one click.')
            ->modalWidth('lg')
            ->fillForm(fn (User $record): array => [
                'name' => self::suggestedBlueprintName($record->name),
                'description' => null,
                'operational_role' => ($record->role === UserRole::Admin ? UserRole::Staff : ($record->role ?? UserRole::Staff))->value,
                'assign_to_user' => true,
            ])
            ->schema([
                TextInput::make('name')
                    ->label('Blueprint name')
                    ->placeholder('e.g., Print Coordinator + Estimates')
                    ->required()
                    ->maxLength(255)
                    ->unique(UserRoleRecord::class, 'name', ignoreRecord: false),
                TextInput::make('description')
                    ->label('Description')
                    ->placeholder('Optional note describing what this preset covers')
                    ->maxLength(500),
                Select::make('operational_role')
                    ->label('Operational scope')
                    ->options(UserRoleResource::operationalRoleOptions())
                    ->helperText('Controls record visibility rules such as designer job assignments or assigned warehouses.')
                    ->required(),
                Toggle::make('assign_to_user')
                    ->label('Assign this user to the new blueprint')
                    ->helperText('Replaces their personal overrides with a clean link to this reusable blueprint.')
                    ->default(true),
            ])
            ->action(function (User $record, array $data) use ($liveOverridesResolver, $afterSaved): void {
                $liveOverrides = $liveOverridesResolver ? $liveOverridesResolver() : null;

                $blueprint = app(BlueprintService::class)->saveUserAsBlueprint(
                    user: $record,
                    name: $data['name'],
                    description: $data['description'] ?? null,
                    operationalRole: UserRole::from($data['operational_role']),
                    assignToUser: (bool) ($data['assign_to_user'] ?? true),
                    liveOverrides: $liveOverrides,
                );

                Notification::make()
                    ->title('Blueprint saved')
                    ->body("Created \"{$blueprint->name}\". You can now assign or clone it for other users.")
                    ->success()
                    ->actions([
                        Action::make('open_blueprint')
                            ->label('Open blueprint')
                            ->url(UserRoleResource::getUrl('edit', ['record' => $blueprint])),
                    ])
                    ->send();

                if ($afterSaved) {
                    $afterSaved($blueprint);
                }
            });
    }

    public static function canManageBlueprints(): bool
    {
        return Gate::allows('manageUserRoles') || Permissions::allows('user-roles', 'create', false);
    }

    public static function canEditUserPermissions(User $record): bool
    {
        if (Permissions::isAdmin($record)) {
            return false;
        }

        if (! Permissions::isAdmin() && $record->is(auth()->user())) {
            return false;
        }

        return Gate::allows('manageUserRoles') || Permissions::allows('users', 'update', false);
    }

    private static function suggestedBlueprintName(string $userName): string
    {
        $base = trim($userName).' Blueprint';
        $candidate = $base;
        $counter = 2;

        while (UserRoleRecord::query()->where('name', $candidate)->exists()) {
            $candidate = "{$base} {$counter}";
            $counter++;
        }

        return $candidate;
    }

    public static function table(Table $table): Table
    {
        return UsersTable::configure($table)
            ->recordUrl(fn ($record) => static::canView($record) ? static::getUrl('view', ['record' => $record]) : null);
    }

    public static function getRelations(): array
    {
        return [];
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
