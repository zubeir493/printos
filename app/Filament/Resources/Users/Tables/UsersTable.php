<?php

namespace App\Filament\Resources\Users\Tables;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('email')
                    ->label('Email address')
                    ->searchable(),
                TextColumn::make('userRole.name')
                    ->label('Role')
                    ->placeholder(fn (User $record): string => $record->role?->name ?? 'Unassigned')
                    ->badge()
                    ->searchable(),
            ])
            ->filters([
                SelectFilter::make('user_role_id')->relationship('userRole', 'name')->label('Role'),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('changePassword')
                        ->label('Change Password')
                        ->icon('heroicon-o-key')
                        ->color('gray')
                        ->form([
                            TextInput::make('password')
                                ->password()
                                ->required()
                                ->revealable(),
                        ])
                        ->action(function ($record, array $data) {
                            $record->update([
                                'password' => $data['password'], // Casts to hashed in model
                            ]);
                            Notification::make()
                                ->title('Password updated successfully')
                                ->success()
                                ->send();
                        }),
                    EditAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->authorizeIndividualRecords(),
                ]),
            ]);
    }
}
