<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\MailtrapServiceProvider;

return [
    AppServiceProvider::class,
    MailtrapServiceProvider::class,
    AdminPanelProvider::class,
];
