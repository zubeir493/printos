<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('userRole'))
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label('Email address')
                    ->searchable(),
                TextColumn::make('userRole.name')
                    ->label('Role')
                    ->placeholder(fn (User $record): string => $record->role?->name ?? 'Unassigned')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): ?string => $state)
                    ->color(fn (User $record): string => Permissions::isAdmin($record) ? 'primary' : 'info')
                    ->description(function (User $record): ?string {
                        $summary = $record->overrideSummary();

                        if ($summary['total'] === 0) {
                            return null;
                        }

                        return "{$summary['total']} override".($summary['total'] === 1 ? '' : 's')
                            ." (+{$summary['allowed']} / -{$summary['denied']})";
                    })
                    ->searchable(),
                TextColumn::make('is_active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): ?string => $state)
                    ->state(fn (User $record): string => $record->is_active ? 'Active' : 'Suspended')
                    ->color(fn (string $state): string => $state === 'Active' ? 'success' : 'danger'),
            ])
            ->filters([
                SelectFilter::make('user_role_id')
                    ->relationship('userRole', 'name')
                    ->label('Blueprint'),
                TernaryFilter::make('is_active')
                    ->label('Account status')
                    ->trueLabel('Active users')
                    ->falseLabel('Suspended users'),
                TernaryFilter::make('has_overrides')
                    ->label('Personal overrides')
                    ->trueLabel('Has overrides')
                    ->falseLabel('Pure blueprint')
                    ->queries(
                        true: fn (Builder $query): Builder => $query
                            ->whereNotNull('permission_overrides')
                            ->where('permission_overrides', '!=', '[]')
                            ->where('permission_overrides', '!=', '{}'),
                        false: fn (Builder $query): Builder => $query
                            ->where(fn (Builder $sub): Builder => $sub
                                ->whereNull('permission_overrides')
                                ->orWhere('permission_overrides', '[]')
                                ->orWhere('permission_overrides', '{}')),
                    ),
            ])
            ->recordActions([
                UserResource::editPermissionsAction(),
                ActionGroup::make([
                    EditAction::make(),
                    UserResource::saveAsBlueprintAction()
                        ->visible(fn (User $record): bool => UserResource::canManageBlueprints()
                            && ! Permissions::isAdmin($record)
                            && $record->overrideSummary()['total'] > 0),
                    Action::make('toggle_active')
                        ->label(fn (User $record): string => $record->is_active ? 'Suspend user' : 'Reactivate user')
                        ->icon(fn (User $record): Heroicon => $record->is_active ? Heroicon::OutlinedNoSymbol : Heroicon::OutlinedCheckCircle)
                        ->color('gray')
                        ->requiresConfirmation()
                        ->authorize(fn (User $record): bool => UserResource::canEdit($record) && ! $record->is(Auth::user()))
                        ->action(function (User $record): void {
                            $next = ! $record->is_active;
                            $record->update(['is_active' => $next]);

                            Notification::make()
                                ->title($next ? 'User reactivated' : 'User suspended')
                                ->success()
                                ->send();
                        }),
                    Action::make('changePassword')
                        ->label('Change Password')
                        ->icon('heroicon-o-key')
                        ->color('gray')
                        ->authorize(fn (User $record): bool => UserResource::canEdit($record)
                            && (Permissions::isAdmin() || Permissions::allows('users', 'changePassword', false)))
                        ->form([
                            TextInput::make('password')
                                ->password()
                                ->required()
                                ->revealable(),
                        ])
                        ->action(function (User $record, array $data): void {
                            $record->update([
                                'password' => $data['password'],
                            ]);
                            Notification::make()
                                ->title('Password updated successfully')
                                ->success()
                                ->send();
                        }),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->authorizeIndividualRecords(),
                ]),
            ]);
    }
}
