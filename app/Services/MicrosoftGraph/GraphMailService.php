<?php

declare(strict_types=1);

namespace App\Services\MicrosoftGraph;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class GraphMailService
{
    public function __construct(
        private readonly GraphTokenService $tokenService
    ) {
    }

    /**
     * Enviar un mensaje MIME mediante Microsoft Graph.
     */
    public function sendMime(string $mimeMessage): void
    {
        $sender = config('services.microsoft_graph.sender');

        if (
            ! is_string($sender)
            || ! filter_var($sender, FILTER_VALIDATE_EMAIL)
        ) {
            throw new RuntimeException(
                'El remitente de Microsoft Graph no es válido.'
            );
        }

        if (trim($mimeMessage) === '') {
            throw new RuntimeException(
                'El mensaje de correo está vacío.'
            );
        }

        $endpoint = sprintf(
            'https://graph.microsoft.com/v1.0/users/%s/sendMail',
            rawurlencode($sender)
        );

        $accessToken = $this->tokenService->getAccessToken();

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(
                    (int) config(
                        'services.microsoft_graph.connect_timeout',
                        10
                    )
                )
                ->timeout(
                    (int) config(
                        'services.microsoft_graph.timeout',
                        30
                    )
                )
                ->withBody(
                    base64_encode($mimeMessage),
                    'text/plain'
                )
                ->post($endpoint);

        } catch (Throwable $e) {
            throw new RuntimeException(
                'No fue posible confirmar la solicitud de envío mediante Microsoft Graph.'
            );
        }

        if ($response->status() === 202) {
            return;
        }

        if ($response->status() === 401) {
            $this->tokenService->invalidateToken();
        }

        throw new RuntimeException(
            sprintf(
                'Microsoft Graph rechazó la solicitud de envío. HTTP %d.',
                $response->status()
            ),
            $response->status()
        );
    }
}
