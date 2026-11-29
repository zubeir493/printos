<?php

namespace App\Filament\Resources\ActivityLogs;

use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Filament\Resources\ActivityLogs\Pages\ViewActivityLog;
use App\Filament\Resources\ActivityLogs\Tables\ActivityLogsTable;
use App\Filament\Support\PermissionResource;
use App\UserRole;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Spatie\Activitylog\Models\Activity;

class ActivityLogResource extends PermissionResource
{
    protected static ?string $model = Activity::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'Activity Log';

    protected static ?int $navigationSort = 920;

    protected static ?string $slug = 'activity-logs';

    protected static function allowsCreate(): bool
    {
        return false;
    }

    protected static function allowsEdit($record): bool
    {
        return false;
    }

    protected static function allowsDelete($record): bool
    {
        return false;
    }

    protected static function allowsViewAny(): bool
    {
        return static::permits('viewAny', Auth::user()?->role === UserRole::Admin);
    }

    protected static function allowsView($record): bool
    {
        return static::permits('view', Auth::user()?->role === UserRole::Admin);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return true;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return ActivityLogsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListActivityLogs::route('/'),
            'view' => ViewActivityLog::route('/{record}'),
        ];
    }
}
