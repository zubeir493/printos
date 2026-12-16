<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Forms\Components\PermissionStudioField;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Services\Auth\BlueprintService;
use App\Support\Permissions;
use App\UserRole;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

class EditUserPermissions extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected static ?string $title = 'Edit user permissions';

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        abort_unless(
            Gate::allows('manageUserRoles') || Permissions::allows('users', 'update', false),
            403,
        );
        abort_if(Permissions::isAdmin($this->getRecord()), 403);
        abort_if(! Permissions::isAdmin() && $this->getRecord()->is(auth()->user()), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->applyPresetAction(),
            UserResource::saveAsBlueprintAction(
                liveOverridesResolver: fn (): array => Permissions::cleanOverrides($this->data['permission_overrides'] ?? []),
                afterSaved: fn () => $this->redirect(UserResource::getUrl('view', ['record' => $this->getRecord()]), navigate: true),
            ),
            Action::make('reset_overrides')
                ->label('Reset overrides')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn (): bool => $this->hasAnyOverrides())
                ->requiresConfirmation()
                ->modalHeading('Reset all personal overrides?')
                ->modalDescription('This user will revert cleanly to their assigned blueprint defaults.')
                ->action(function (): void {
                    $this->getRecord()->update(['permission_overrides' => null]);
                    $this->data['permission_overrides'] = [];

                    Notification::make()
                        ->title('Personal overrides reset')
                        ->success()
                        ->send();
                }),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            PermissionStudioField::make('permission_overrides')
                ->mode('user')
                ->columnSpanFull(),
        ]);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $overrides = Permissions::cleanOverrides($data['permission_overrides'] ?? []);

        if (! Permissions::isAdmin()) {
            $resolved = Permissions::resolveUserPermissions($this->getRecord(), $overrides);
            Permissions::assertWithinCeiling($resolved, auth()->user(), 'data.permission_overrides');
        }

        return [
            'permission_overrides' => $overrides,
        ];
    }

    protected function getCancelFormAction(): Action
    {
        return parent::getCancelFormAction()->url($this->getRedirectUrl());
    }

    protected function getRedirectUrl(): string
    {
        return UserResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    private function hasAnyOverrides(): bool
    {
        if (Permissions::cleanOverrides($this->data['permission_overrides'] ?? []) !== []) {
            return true;
        }

        return $this->getRecord()->overrideSummary()['total'] > 0;
    }

    private function applyPresetAction(): Action
    {
        return Action::make('apply_preset')
            ->label('Apply blueprint / Copy user')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->modalHeading('Apply preset or copy permissions')
            ->modalDescription('Copy a teammate\'s exact permission set or apply a blueprint, then tweak individual items as needed.')
            ->modalWidth('lg')
            ->fillForm([
                'source_type' => 'blueprint',
                'apply_mode' => 'overrides',
            ])
            ->schema([
                Radio::make('source_type')
                    ->label('Source')
                    ->options([
                        'blueprint' => 'Load from a blueprint',
                        'user' => 'Copy from another user',
                    ])
                    ->inline()
                    ->required()
                    ->live(),
                Select::make('source_role_id')
                    ->label('Select blueprint')
                    ->options(fn (): array => UserRoleRecord::query()
                        ->where(fn ($q) => $q->whereNull('base_role')->orWhere('base_role', '!=', UserRole::Admin->value))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->required(fn (Get $get): bool => $get('source_type') === 'blueprint')
                    ->visible(fn (Get $get): bool => $get('source_type') === 'blueprint')
                    ->live(),
                Select::make('source_user_id')
                    ->label('Copy permissions from user')
                    ->options(fn (): array => User::query()
                        ->with('userRole')
                        ->whereKeyNot($this->getRecord()->getKey())
                        ->where('role', '!=', UserRole::Admin->value)
                        ->orderBy('name')
                        ->get()
                        ->reject(fn (User $candidate): bool => Permissions::isAdmin($candidate))
                        ->mapWithKeys(fn (User $candidate): array => [
                            $candidate->id => $candidate->name.' ('.($candidate->userRole?->name ?? $candidate->role?->name ?? 'Staff').')',
                        ])
                        ->all())
                    ->searchable()
                    ->required(fn (Get $get): bool => $get('source_type') === 'user')
                    ->visible(fn (Get $get): bool => $get('source_type') === 'user')
                    ->live(),
                Radio::make('apply_mode')
                    ->label('How should this be applied?')
                    ->options([
                        'overrides' => 'Load into editor as personal overrides (tweak before saving)',
                        'switch' => 'Switch user to this blueprint immediately (clears personal overrides)',
                    ])
                    ->visible(fn (Get $get): bool => $get('source_type') === 'blueprint')
                    ->required(fn (Get $get): bool => $get('source_type') === 'blueprint')
                    ->live(),
                Placeholder::make('diff_preview')
                    ->label('Permission changes preview')
                    ->content(function (Get $get): HtmlString {
                        $currentOverrides = Permissions::cleanOverrides($this->data['permission_overrides'] ?? []);
                        $currentResolved = Permissions::resolveUserPermissions($this->getRecord(), $currentOverrides);
                        $targetResolved = $this->resolvePresetTarget($get);

                        if ($targetResolved === null) {
                            return new HtmlString('<span class="text-xs text-gray-500">Choose a blueprint or user above to preview exact permission differences.</span>');
                        }

                        $diff = Permissions::diffPermissions($currentResolved, $targetResolved);

                        if ($diff['totalChanges'] === 0) {
                            return new HtmlString('<div class="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-600">No changes — this user already has the exact same effective permissions.</div>');
                        }

                        $gainedCount = count($diff['gained']);
                        $lostCount = count($diff['lost']);
                        $lines = [];

                        foreach (array_slice($diff['gained'], 0, 6) as $item) {
                            $lines[] = '<li class="text-emerald-700">+ '.e($item['groupLabel']).' → '.e($item['label']).'</li>';
                        }

                        foreach (array_slice($diff['lost'], 0, 6) as $item) {
                            $lines[] = '<li class="text-rose-700">− '.e($item['groupLabel']).' → '.e($item['label']).'</li>';
                        }

                        $remaining = $diff['totalChanges'] - count($lines);
                        $more = $remaining > 0 ? "<li class=\"text-gray-500\">…and {$remaining} more change".($remaining === 1 ? '' : 's').'.</li>' : '';

                        return new HtmlString(
                            '<div class="rounded-lg border border-gray-200 bg-gray-50 p-3 space-y-2">'
                            .'<div class="flex flex-wrap gap-2 text-xs font-semibold">'
                            ."<span class=\"text-emerald-700\">+{$gainedCount} gained</span>"
                            .'<span class="text-gray-300">·</span>'
                            ."<span class=\"text-rose-700\">−{$lostCount} removed</span>"
                            .'</div>'
                            .'<ul class="space-y-0.5 text-xs">'.implode('', $lines).$more.'</ul>'
                            .'</div>'
                        );
                    }),
            ])
            ->action(function (array $data): void {
                $service = app(BlueprintService::class);
                /** @var User $record */
                $record = $this->getRecord();

                if ($data['source_type'] === 'blueprint') {
                    $blueprint = UserRoleRecord::findOrFail($data['source_role_id']);
                    Permissions::assertWithinCeiling($blueprint->resolvedPermissions(), auth()->user(), 'source_role_id');

                    if (($data['apply_mode'] ?? 'overrides') === 'switch') {
                        $service->assignBlueprint($record, $blueprint, clearOverrides: true);

                        Notification::make()
                            ->title("Switched to \"{$blueprint->name}\"")
                            ->success()
                            ->send();

                        $this->redirect(UserResource::getUrl('permissions', ['record' => $record]), navigate: true);

                        return;
                    }

                    $this->data['permission_overrides'] = $service->overridesFromBlueprint($record, $blueprint);

                    Notification::make()
                        ->title("Loaded \"{$blueprint->name}\" into editor")
                        ->body('Review or tweak any permissions below, then click Save changes.')
                        ->info()
                        ->send();

                    return;
                }

                $sourceUser = User::query()->with('userRole')->findOrFail($data['source_user_id']);
                $overrides = $service->overridesFromUser($record, $sourceUser);
                Permissions::assertWithinCeiling(Permissions::resolveUserPermissions($record, $overrides), auth()->user(), 'source_user_id');
                $this->data['permission_overrides'] = $overrides;

                Notification::make()
                    ->title("Copied permissions from {$sourceUser->name}")
                    ->body('Adjust 1–2 permissions if needed, then click Save changes.')
                    ->info()
                    ->send();
            });
    }

    /**
     * @return array<string, array<string, 'allow'|'deny'>>|null
     */
    private function resolvePresetTarget(Get $get): ?array
    {
        if ($get('source_type') === 'blueprint') {
            $roleId = $get('source_role_id');

            if (! is_scalar($roleId) || blank($roleId)) {
                return null;
            }

            $role = UserRoleRecord::find($roleId);

            return $role ? Permissions::resolveRolePermissions($role) : null;
        }

        $userId = $get('source_user_id');

        if (! is_scalar($userId) || blank($userId)) {
            return null;
        }

        $sourceUser = User::query()->with('userRole')->find($userId);

        return $sourceUser ? Permissions::resolveUserPermissions($sourceUser) : null;
    }
}
