<?php

namespace App\Filament\Resources\UserRoles;

use App\Filament\Forms\Components\PermissionStudioField;
use App\Filament\Pages\Settings;
use App\Filament\Resources\UserRoles\Pages\CreateUserRole;
use App\Filament\Resources\UserRoles\Pages\EditUserRole;
use App\Filament\Resources\UserRoles\Pages\ListUserRoles;
use App\Filament\Resources\Users\UserResource;
use App\Models\UserRole;
use App\Services\Auth\BlueprintService;
use App\Support\Permissions;
use App\UserRole as RoleType;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use UnitEnum;

class UserRoleResource extends Resource
{
    protected static ?string $model = UserRole::class;

    protected static ?string $modelLabel = 'Role blueprint';

    protected static ?string $pluralModelLabel = 'Role blueprints';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $ability = $action instanceof \BackedEnum ? $action->value : ($action instanceof UnitEnum ? $action->name : $action);

        if (! Gate::allows('manageUserRoles') && ! Permissions::allows('user-roles', $ability, false)) {
            return Response::deny();
        }

        if (! Permissions::isAdmin() && ! Permissions::allows('user-roles', $ability, false)) {
            return Response::deny();
        }

        return match ($ability) {
            'viewAny', 'create', 'deleteAny' => Response::allow(),
            'update' => $record instanceof UserRole
                && ! $record->isAdministrator()
                && (Permissions::isAdmin() || auth()->user()?->user_role_id !== $record->id)
                ? Response::allow()
                : Response::deny(),
            'delete' => $record instanceof UserRole && $record->canBeDeleted() ? Response::allow() : Response::deny(),
            default => Response::deny(),
        };
    }

    public static function settingsUrl(): string
    {
        return Settings::getUrl(parameters: ['section' => 'user-roles']);
    }

    /**
     * @return array<string, string>
     */
    public static function operationalRoleOptions(): array
    {
        return collect(RoleType::cases())
            ->reject(fn (RoleType $role): bool => $role === RoleType::Admin)
            ->mapWithKeys(fn (RoleType $role): array => [$role->value => $role->name])
            ->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Blueprint Identity & Scope')
                ->description('Name this reusable permission blueprint and choose its operational record scope.')
                ->compact()
                ->columnSpanFull()
                ->schema([
                    Group::make([
                        Select::make('template_role_id')
                            ->label('Start from existing blueprint')
                            ->placeholder('Blank blueprint (all permissions denied)')
                            ->options(fn (): array => UserRole::query()
                                ->orderByRaw('base_role is null asc')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->live()
                            ->dehydrated(false)
                            ->visible(fn (string $operation): bool => $operation === 'create')
                            ->helperText('Preload another role or blueprint, then customize only the differences.')
                            ->afterStateUpdated(function (Set $set, mixed $state): void {
                                if (! is_scalar($state) || blank($state)) {
                                    $set('permissions', []);

                                    return;
                                }

                                $template = UserRole::find($state);

                                if (! $template) {
                                    return;
                                }

                                $resolved = $template->isAdministrator()
                                    ? collect(Permissions::editableGroups())
                                        ->mapWithKeys(fn (array $group, string $key): array => [
                                            $key => array_fill_keys(array_keys($group['abilities']), 'allow'),
                                        ])
                                        ->all()
                                    : Permissions::resolveRolePermissions($template);

                                $set('operational_role', $template->isAdministrator() ? RoleType::Staff->value : $template->operationalType()->value);
                                $set('permissions', Permissions::cleanForRole($resolved));
                            }),
                        TextInput::make('name')
                            ->label('Role name')
                            ->placeholder('e.g., Senior Job Coordinator')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        TextInput::make('description')
                            ->label('Description')
                            ->placeholder('Short summary of who uses this blueprint')
                            ->maxLength(500),
                    ])->columns(['lg' => 2])->columnSpanFull(),
                    Radio::make('operational_role')
                        ->label('Operational responsibilities')
                        ->helperText('Controls eligibility for job assignments, warehouse restrictions, and operational notifications.')
                        ->options(self::operationalRoleOptions())
                        ->default(RoleType::Staff->value)
                        ->formatStateUsing(fn (?string $state): string => $state ?? RoleType::Staff->value)
                        ->required()
                        ->live()
                        ->columns(['sm' => 3, 'lg' => 5])
                        ->columnSpanFull()
                        ->visible(fn (?UserRole $record): bool => ! $record?->base_role),
                ]),
            PermissionStudioField::make('permissions')
                ->mode('role')
                ->roleName(fn (Get $get, ?UserRole $record): string => (string) ($get('name') ?: $record?->name ?: 'New blueprint'))
                ->scopeSummary(fn (Get $get, ?UserRole $record): string => $record?->base_role
                    ? $record->operationalScopeSummary()
                    : (new UserRole(['operational_role' => $get('operational_role') ?: RoleType::Staff->value]))->operationalScopeSummary())
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn ($query) => $query->with('sourceRole'))
            ->defaultSort('name')
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('No role blueprints')
            ->columns([
                TextColumn::make('name')
                    ->label('Blueprint')
                    ->description(fn (UserRole $record): ?string => $record->description ?? ($record->sourceRole ? "Based on {$record->sourceRole->name}" : null))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('kind')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): ?string => $state)
                    ->state(fn (UserRole $record): string => $record->isSystem() ? 'Built-in' : 'Custom')
                    ->color(fn (string $state): string => $state === 'Built-in' ? 'gray' : 'primary'),
                TextColumn::make('operational_scope')
                    ->label('Operational scope')
                    ->state(fn (UserRole $record): string => $record->operationalType()->name)
                    ->badge()
                    ->formatStateUsing(fn (?string $state): ?string => $state)
                    ->color('info'),
                TextColumn::make('capabilities')
                    ->label('Capabilities')
                    ->state(fn (UserRole $record): string => $record->isAdministrator()
                        ? 'Full access'
                        : $record->allowedPermissionsCount().' allowed')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): ?string => $state)
                    ->color('success'),
                TextColumn::make('users_count')
                    ->label('Users')
                    ->counts('users')
                    ->sortable(),
            ])
            ->headerActions([
                Action::make('manage_users')
                    ->label('Users')
                    ->icon(Heroicon::OutlinedUsers)
                    ->color('gray')
                    ->visible(fn (): bool => UserResource::canViewAny())
                    ->url(fn (): string => UserResource::getUrl('index')),
                CreateAction::make()
                    ->label('New role')
                    ->authorize(fn (): bool => static::canCreate())
                    ->url(fn (): string => static::getUrl('create')),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()
                        ->authorize(fn (UserRole $record): bool => static::canEdit($record))
                        ->url(fn (UserRole $record): string => static::getUrl('edit', ['record' => $record])),
                    self::cloneBlueprintAction(),
                    DeleteAction::make()
                        ->authorize(fn (UserRole $record): bool => static::canDelete($record))
                        ->action(fn (UserRole $record) => app(BlueprintService::class)->deleteBlueprint($record)),
                ]),
            ])
            ->recordUrl(fn (UserRole $record): ?string => static::canEdit($record)
                ? static::getUrl('edit', ['record' => $record])
                : null);
    }

    public static function cloneBlueprintAction(): Action
    {
        return Action::make('clone')
            ->label('Clone as blueprint')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->authorize(fn (): bool => static::canCreate())
            ->modalHeading(fn (UserRole $record): string => "Clone \"{$record->name}\"")
            ->modalDescription('Create a new custom blueprint prefilled with all permissions from this role.')
            ->modalWidth('lg')
            ->fillForm(fn (UserRole $record): array => [
                'name' => self::uniqueCloneName($record->name),
                'description' => $record->description,
                'operational_role' => ($record->isAdministrator() ? RoleType::Staff : $record->operationalType())->value,
            ])
            ->schema([
                TextInput::make('name')
                    ->label('New blueprint name')
                    ->required()
                    ->maxLength(255)
                    ->unique(UserRole::class, 'name', ignoreRecord: false),
                TextInput::make('description')
                    ->label('Description')
                    ->maxLength(500),
                Select::make('operational_role')
                    ->label('Operational responsibilities')
                    ->options(self::operationalRoleOptions())
                    ->required(),
            ])
            ->action(function (UserRole $record, array $data, Component $livewire): void {
                $cloned = app(BlueprintService::class)->cloneBlueprint(
                    source: $record,
                    name: $data['name'],
                    description: $data['description'] ?? null,
                    operationalRole: RoleType::from($data['operational_role']),
                );

                Notification::make()
                    ->title('Blueprint cloned')
                    ->body("\"{$cloned->name}\" is ready to customize.")
                    ->success()
                    ->send();

                $livewire->redirect(static::getUrl('edit', ['record' => $cloned]), navigate: true);
            });
    }

    private static function uniqueCloneName(string $baseName): string
    {
        $candidate = "{$baseName} (Copy)";
        $counter = 2;

        while (UserRole::query()->where('name', $candidate)->exists()) {
            $candidate = "{$baseName} (Copy {$counter})";
            $counter++;
        }

        return $candidate;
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
