<?php

namespace App\Filament\Support;

use App\Filament\Resources\JobOrders\JobOrderResource;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

enum JobQueue: string implements HasLabel
{
    case ACTIVE = 'active';
    case DUE_TODAY = 'due_today';
    case OVERDUE = 'overdue';
    case ARTWORK_REVIEW = 'artwork_review';
    case DESIGN = 'design';
    case PROOFS_TODAY = 'proofs_today';
    case PROOFS_LATE = 'proofs_late';
    case TEXT_REVIEW = 'text_review';

    public function getLabel(): string
    {
        return match ($this) {
            self::ACTIVE => 'Active jobs',
            self::DUE_TODAY => 'Due today',
            self::OVERDUE => 'Overdue jobs',
            self::ARTWORK_REVIEW => 'Artwork approvals',
            self::DESIGN => 'In design',
            self::PROOFS_TODAY => 'Proofs due today',
            self::PROOFS_LATE => 'Overdue proofs',
            self::TEXT_REVIEW => 'Text approvals',
        };
    }

    public function apply(Builder $query): Builder
    {
        $query->inProgress()->whereNull('production_completed_at');

        if (in_array($this, [self::DESIGN, self::PROOFS_TODAY, self::PROOFS_LATE, self::ARTWORK_REVIEW, self::TEXT_REVIEW], true)) {
            $query->where('status', 'design')->whereNull('design_completed_at');
        }

        return match ($this) {
            self::ACTIVE, self::DESIGN => $query,
            self::DUE_TODAY => $query->where(function (Builder $jobs): void {
                $jobs->whereDate('production_due_date', today())
                    ->orWhere(fn (Builder $legacy): Builder => $legacy->whereNull('production_due_date')
                        ->where('uses_production_ticket', false)->whereDate('submission_date', today()));
            }),
            self::OVERDUE => $query->late(),
            self::PROOFS_TODAY => $query->whereDate('proof_due_date', today()),
            self::PROOFS_LATE => $query->whereDate('proof_due_date', '<', today()),
            self::ARTWORK_REVIEW, self::TEXT_REVIEW => $query->whereHas(
                $this === self::ARTWORK_REVIEW ? 'artworks' : 'textFiles',
                fn (Builder $files): Builder => $files->where('is_approved', false),
            ),
        };
    }

    public function url(): string
    {
        return JobOrderResource::getUrl(parameters: ['filters' => ['work_queue' => ['value' => $this->value]]]);
    }

    public function stat(): Stat
    {
        $count = $this->apply(JobOrderResource::getEloquentQuery())->count();
        [$icon, $description, $color] = match ($this) {
            self::ACTIVE => [Heroicon::OutlinedPrinter, 'In design or production', 'primary'],
            self::DUE_TODAY => [Heroicon::OutlinedCalendarDays, 'Production due today', 'warning'],
            self::OVERDUE => [Heroicon::OutlinedClock, 'Past production deadline', 'danger'],
            self::DESIGN => [Heroicon::OutlinedPencilSquare, 'Open design jobs', 'primary'],
            self::PROOFS_TODAY => [Heroicon::OutlinedCalendarDays, 'Open jobs due for proof', 'warning'],
            self::PROOFS_LATE => [Heroicon::OutlinedClock, 'Past proof deadline', 'danger'],
            self::ARTWORK_REVIEW => [Heroicon::OutlinedPhoto, 'Jobs awaiting review', 'primary'],
            self::TEXT_REVIEW => [Heroicon::OutlinedDocumentText, 'Jobs awaiting review', 'primary'],
        };

        return Stat::make($this->getLabel(), $count)
            ->icon($icon)
            ->description($description)
            ->descriptionIcon(Heroicon::ArrowUpRight)
            ->color($count ? $color : 'gray')
            ->extraAttributes(['class' => 'queue-stat', 'data-tone' => $count ? $color : 'gray'])
            ->url($this->url());
    }
}
