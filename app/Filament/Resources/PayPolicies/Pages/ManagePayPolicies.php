<?php

namespace App\Filament\Resources\PayPolicies\Pages;

use App\Filament\Pages\Settings;
use App\Filament\Resources\AttendanceSegments\AttendanceSegmentResource;
use App\Filament\Resources\Pages\ManageRecords;
use App\Filament\Resources\PayPolicies\PayPolicyResource;

class ManagePayPolicies extends ManageRecords
{
    public function mount(): void
    {
        parent::mount();
        $this->redirect(Settings::canAccess()
            ? Settings::getUrl(parameters: ['section' => 'payroll'])
            : AttendanceSegmentResource::getUrl());
    }

    protected static string $resource = PayPolicyResource::class;
}
