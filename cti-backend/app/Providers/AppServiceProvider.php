<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Mibe\MictiClient;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MictiClient::class, static fn (): MictiClient => MictiClient::fromConfig());
    }

    public function boot(): void
    {
        //
    }
}
