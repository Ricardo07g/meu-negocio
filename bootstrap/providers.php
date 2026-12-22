<?php

declare(strict_types=1);

use App\Providers\{AppServiceProvider, ModuleServiceProvider, SegurancaServiceProvider};

return [
    AppServiceProvider::class,
    ModuleServiceProvider::class,
    SegurancaServiceProvider::class,
];
