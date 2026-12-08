<?php

declare(strict_types=1);

namespace App\Providers;

use App\Mail\Transports\MicrosoftGraphTransport;
use App\Services\MicrosoftGraph\GraphMailService;
use App\Services\MicrosoftGraph\GraphTokenService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

class MicrosoftGraphServiceProvider extends ServiceProvider
{
    /**
     * Registrar los servicios de Microsoft Graph.
     */
    public function register(): void
    {
        $this->app->singleton(
            GraphTokenService::class
        );

        $this->app->singleton(
            GraphMailService::class
        );
    }

    /**
     * Registrar el transporte personalizado de correo.
     */
    public function boot(): void
    {
        Mail::extend(
            'microsoft_graph',
            function (array $config): MicrosoftGraphTransport {
                return new MicrosoftGraphTransport(
                    $this->app->make(
                        GraphMailService::class
                    )
                );
            }
        );
    }
}
