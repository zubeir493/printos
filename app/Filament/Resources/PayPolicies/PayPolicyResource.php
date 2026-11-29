<?php

namespace App\Filament\Resources\PayPolicies;

use App\Filament\Resources\PayPolicies\Pages\ManagePayPolicies;
use App\Filament\Support\PermissionResource;
use App\Models\PayPolicy;

class PayPolicyResource extends PermissionResource
{
    protected static ?string $model = PayPolicy::class;

    protected static bool $shouldRegisterNavigation = false;

    public static function getPages(): array
    {
        return ['index' => ManagePayPolicies::route('/')];
    }
}
