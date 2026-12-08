<?php

declare(strict_types=1);

namespace App\Services\MicrosoftGraph;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PrivateKey;
use RuntimeException;
use Throwable;

class GraphTokenService
{
    /**
     * Access Token conservado temporalmente en memoria.
     */
    private ?string $accessToken = null;

    private int $expiresAt = 0;

    /**
     * Obtener un Access Token válido.
     */
    public function getAccessToken(): string
    {
        $buffer = max(
            0,
            (int) config(
                'services.microsoft_graph.token_refresh_buffer',
                300
            )
        );

        if (
            $this->accessToken !== null
            && time() < ($this->expiresAt - $buffer)
        ) {
            return $this->accessToken;
        }

        return $this->requestAccessToken();
    }

    /**
     * Invalidar el token almacenado en memoria.
     */
    public function invalidateToken(): void
    {
        $this->accessToken = null;
        $this->expiresAt = 0;
    }

    /**
     * Solicitar un nuevo token a Microsoft Entra ID.
     */
    private function requestAccessToken(): string
    {
        $tenantId = $this->requiredConfig('tenant_id');
        $clientId = $this->requiredConfig('client_id');

        if (! Str::isUuid($tenantId) || ! Str::isUuid($clientId)) {
            throw new RuntimeException(
                'Los identificadores de Microsoft Graph no son válidos.'
            );
        }

        $tokenUrl = sprintf(
            'https://login.microsoftonline.com/%s/oauth2/v2.0/token',
            $tenantId
        );

        $assertion = $this->buildClientAssertion(
            $clientId,
            $tokenUrl
        );

        $requestedAt = time();

        try {
            $response = Http::asForm()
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
                ->post($tokenUrl, [
                    'client_id' => $clientId,
                    'scope' => 'https://graph.microsoft.com/.default',
                    'grant_type' => 'client_credentials',
                    'client_assertion_type' =>
                        'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
                    'client_assertion' => $assertion,
                ]);

        } catch (Throwable $e) {
            throw new RuntimeException(
                'No fue posible establecer comunicación con Microsoft Entra ID.'
            );
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                sprintf(
                    'Microsoft Entra ID rechazó la autenticación. HTTP %d.',
                    $response->status()
                ),
                $response->status()
            );
        }

        $token = $response->json('access_token');
        $tokenType = $response->json('token_type');
        $expiresIn = $response->json('expires_in');

        if (
            ! is_string($token)
            || trim($token) === ''
            || ! is_string($tokenType)
            || strcasecmp($tokenType, 'Bearer') !== 0
            || filter_var(
                $expiresIn,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            ) === false
        ) {
            throw new RuntimeException(
                'Microsoft Entra ID devolvió una respuesta de autenticación inválida.'
            );
        }

        $expiresAt = $requestedAt + (int) $expiresIn;

        if ($expiresAt <= time()) {
            throw new RuntimeException(
                'Microsoft Entra ID devolvió un token vencido.'
            );
        }

        $this->accessToken = $token;
        $this->expiresAt = $expiresAt;

        return $this->accessToken;
    }

    /**
     * Construir y firmar el JWT mediante PS256.
     */
    private function buildClientAssertion(
        string $clientId,
        string $audience
    ): string {
        $certificatePem = $this->readCredential(
            'certificate_path'
        );

        $privateKeyPem = $this->readCredential(
            'private_key_path'
        );

        $certificate = @openssl_x509_read($certificatePem);

        if ($certificate === false) {
            throw new RuntimeException(
                'El certificado de Microsoft Graph no es válido.'
            );
        }

        $certificateInfo = openssl_x509_parse($certificate);

        $now = time();

        if (
            $certificateInfo === false
            || ! isset(
                $certificateInfo['validFrom_time_t'],
                $certificateInfo['validTo_time_t']
            )
            || $now < $certificateInfo['validFrom_time_t']
            || $now >= $certificateInfo['validTo_time_t']
        ) {
            throw new RuntimeException(
                'El certificado de Microsoft Graph no se encuentra vigente.'
            );
        }

        $opensslPrivateKey = @openssl_pkey_get_private(
            $privateKeyPem
        );

        if (
            $opensslPrivateKey === false
            || ! openssl_x509_check_private_key(
                $certificate,
                $opensslPrivateKey
            )
        ) {
            throw new RuntimeException(
                'La clave privada no corresponde al certificado configurado.'
            );
        }

        $thumbprint = openssl_x509_fingerprint(
            $certificate,
            'sha256',
            true
        );

        if ($thumbprint === false) {
            throw new RuntimeException(
                'No fue posible calcular la huella del certificado.'
            );
        }

        $header = [
            'alg' => 'PS256',
            'typ' => 'JWT',
            'x5t#S256' => $this->base64UrlEncode($thumbprint),
        ];

        $payload = [
            'aud' => $audience,
            'iss' => $clientId,
            'sub' => $clientId,
            'jti' => (string) Str::uuid(),
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + 300,
        ];

        $encodedHeader = $this->base64UrlEncode(
            json_encode($header, JSON_THROW_ON_ERROR)
        );

        $encodedPayload = $this->base64UrlEncode(
            json_encode($payload, JSON_THROW_ON_ERROR)
        );

        $signingInput = $encodedHeader . '.' . $encodedPayload;

        try {
            $privateKey = PublicKeyLoader::loadPrivateKey(
                $privateKeyPem
            );

            if (
                ! $privateKey instanceof PrivateKey
                || $privateKey->getLength() < 2048
            ) {
                throw new RuntimeException(
                    'La clave privada RSA no cumple los requisitos.'
                );
            }

            $privateKey = $privateKey
                ->withPadding(RSA::SIGNATURE_PSS)
                ->withHash('sha256')
                ->withMGFHash('sha256')
                ->withSaltLength(32);

            $signature = $privateKey->sign($signingInput);

        } catch (Throwable $e) {
            throw new RuntimeException(
                'No fue posible firmar la solicitud de autenticación.'
            );
        }

        return $signingInput
            . '.'
            . $this->base64UrlEncode($signature);
    }

    /**
     * Obtener una propiedad obligatoria de configuración.
     */
    private function requiredConfig(string $key): string
    {
        $value = config('services.microsoft_graph.' . $key);

        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException(
                sprintf(
                    'Falta configurar la propiedad Microsoft Graph: %s.',
                    $key
                )
            );
        }

        return trim($value);
    }

    /**
     * Leer un certificado o clave privada.
     */
    private function readCredential(string $key): string
    {
        $path = $this->requiredConfig($key);

        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException(
                sprintf(
                    'No se puede acceder al archivo configurado en: %s.',
                    $key
                )
            );
        }

        $content = @file_get_contents($path);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException(
                sprintf(
                    'No se pudo leer la credencial configurada en: %s.',
                    $key
                )
            );
        }

        return $content;
    }

    /**
     * Codificación Base64 URL Safe sin padding.
     */
    private function base64UrlEncode(string $value): string
    {
        return rtrim(
            strtr(base64_encode($value), '+/', '-_'),
            '='
        );
    }
}
