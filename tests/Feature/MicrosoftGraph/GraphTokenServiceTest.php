<?php

declare(strict_types=1);

namespace Tests\Feature\MicrosoftGraph;

use App\Services\MicrosoftGraph\GraphTokenService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use RuntimeException;
use Tests\TestCase;

class GraphTokenServiceTest extends TestCase
{
    private string $directory;

    private string $certificatePath;

    private string $privateKeyPath;

    private string $tenantId =
        '11111111-1111-4111-8111-111111111111';

    private string $clientId =
        '22222222-2222-4222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->directory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'fepade-graph-test-'
            . bin2hex(random_bytes(8));

        mkdir($this->directory, 0700, true);

        $this->certificatePath = $this->directory
            . DIRECTORY_SEPARATOR
            . 'certificate.crt';

        $this->privateKeyPath = $this->directory
            . DIRECTORY_SEPARATOR
            . 'private.key';

        $options = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'digest_alg' => 'sha256',
        ];

        $privateKey = openssl_pkey_new($options);

        $this->assertNotFalse($privateKey);

        $csr = openssl_csr_new(
            ['commonName' => 'FEPADE Graph Test'],
            $privateKey,
            $options
        );

        $this->assertNotFalse($csr);

        $certificate = openssl_csr_sign(
            $csr,
            null,
            $privateKey,
            1,
            $options
        );

        $this->assertNotFalse($certificate);

        $this->assertTrue(
            openssl_pkey_export_to_file(
                $privateKey,
                $this->privateKeyPath
            )
        );

        $this->assertTrue(
            openssl_x509_export_to_file(
                $certificate,
                $this->certificatePath
            )
        );

        config([
            'services.microsoft_graph.tenant_id' =>
                $this->tenantId,

            'services.microsoft_graph.client_id' =>
                $this->clientId,

            'services.microsoft_graph.certificate_path' =>
                $this->certificatePath,

            'services.microsoft_graph.private_key_path' =>
                $this->privateKeyPath,

            'services.microsoft_graph.connect_timeout' => 10,

            'services.microsoft_graph.timeout' => 30,

            'services.microsoft_graph.token_refresh_buffer' => 300,
        ]);
    }

    protected function tearDown(): void
    {
        if (
            isset($this->directory)
            && is_dir($this->directory)
        ) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function test_obtiene_token_y_firma_jwt_correctamente(): void
    {
        Http::fake([
            $this->tokenUrl() => Http::response([
                'access_token' => 'fake-access-token',
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ], 200),
        ]);

        $service = new GraphTokenService();

        $this->assertSame(
            'fake-access-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(1);

        Http::assertSent(function (Request $request): bool {
            $this->assertSame(
                $this->tokenUrl(),
                $request->url()
            );

            $this->assertSame('POST', $request->method());

            $this->assertSame(
                $this->clientId,
                $request['client_id']
            );

            $this->assertSame(
                'client_credentials',
                $request['grant_type']
            );

            $this->assertSame(
                'https://graph.microsoft.com/.default',
                $request['scope']
            );

            $this->assertSame(
                'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
                $request['client_assertion_type']
            );

            $parts = explode(
                '.',
                $request['client_assertion']
            );

            $this->assertCount(3, $parts);

            [$header, $payload, $signature] = $parts;

            $decodedHeader = json_decode(
                $this->decodeBase64Url($header),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $decodedPayload = json_decode(
                $this->decodeBase64Url($payload),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $this->assertSame(
                'PS256',
                $decodedHeader['alg']
            );

            $this->assertSame(
                'JWT',
                $decodedHeader['typ']
            );

            $certificate = file_get_contents(
                $this->certificatePath
            );

            $fingerprint = openssl_x509_fingerprint(
                $certificate,
                'sha256',
                true
            );

            $this->assertNotFalse($fingerprint);

            $this->assertSame(
                $fingerprint,
                $this->decodeBase64Url(
                    $decodedHeader['x5t#S256']
                )
            );

            $this->assertSame(
                $this->tokenUrl(),
                $decodedPayload['aud']
            );

            $this->assertSame(
                $this->clientId,
                $decodedPayload['iss']
            );

            $this->assertSame(
                $this->clientId,
                $decodedPayload['sub']
            );

            $this->assertNotEmpty(
                $decodedPayload['jti']
            );

            $this->assertSame(
                $decodedPayload['iat'],
                $decodedPayload['nbf']
            );

            $this->assertSame(
                300,
                $decodedPayload['exp']
                    - $decodedPayload['iat']
            );

            $publicKey = PublicKeyLoader::loadPublicKey(
                $certificate
            )
                ->withPadding(RSA::SIGNATURE_PSS)
                ->withHash('sha256')
                ->withMGFHash('sha256')
                ->withSaltLength(32);

            $this->assertTrue(
                $publicKey->verify(
                    $header . '.' . $payload,
                    $this->decodeBase64Url($signature)
                )
            );

            return true;
        });
    }

    public function test_reutiliza_token_valido_en_memoria(): void
    {
        Http::fake([
            $this->tokenUrl() => Http::response([
                'access_token' => 'cached-token',
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ], 200),
        ]);

        $service = new GraphTokenService();

        $this->assertSame(
            'cached-token',
            $service->getAccessToken()
        );

        $this->assertSame(
            'cached-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(1);
    }

    public function test_renueva_token_dentro_del_margen(): void
    {
        Http::fake([
            $this->tokenUrl() => Http::sequence()
                ->push([
                    'access_token' => 'first-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 120,
                ], 200)
                ->push([
                    'access_token' => 'renewed-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                ], 200),
        ]);

        $service = new GraphTokenService();

        $this->assertSame(
            'first-token',
            $service->getAccessToken()
        );

        $this->assertSame(
            'renewed-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(2);
    }

    public function test_permite_invalidar_token_manualmente(): void
    {
        Http::fake([
            $this->tokenUrl() => Http::sequence()
                ->push([
                    'access_token' => 'first-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                ], 200)
                ->push([
                    'access_token' => 'second-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                ], 200),
        ]);

        $service = new GraphTokenService();

        $this->assertSame(
            'first-token',
            $service->getAccessToken()
        );

        $service->invalidateToken();

        $this->assertSame(
            'second-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(2);
    }

    public function test_rechaza_configuracion_incompleta(): void
    {
        Http::fake();

        config([
            'services.microsoft_graph.tenant_id' => null,
        ]);

        try {
            (new GraphTokenService())->getAccessToken();

            $this->fail(
                'La configuracion incompleta fue aceptada.'
            );

        } catch (RuntimeException $e) {
            $this->assertStringContainsString(
                'tenant_id',
                $e->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_rechaza_clave_privada_incorrecta(): void
    {
        Http::fake();

        $differentKey = RSA::createKey(2048);

        file_put_contents(
            $this->privateKeyPath,
            $differentKey->toString('PKCS8')
        );

        try {
            (new GraphTokenService())->getAccessToken();

            $this->fail(
                'La clave privada incorrecta fue aceptada.'
            );

        } catch (RuntimeException $e) {
            $this->assertStringContainsString(
                'no corresponde',
                $e->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_maneja_autenticacion_rechazada(): void
    {
        Http::fake([
            $this->tokenUrl() => Http::response([
                'error' => 'invalid_client',
                'error_description' => 'sensitive-test-detail',
            ], 401),
        ]);

        try {
            (new GraphTokenService())->getAccessToken();

            $this->fail(
                'La respuesta HTTP 401 fue aceptada.'
            );

        } catch (RuntimeException $e) {
            $this->assertSame(401, $e->getCode());

            $this->assertStringContainsString(
                'HTTP 401',
                $e->getMessage()
            );

            $this->assertStringNotContainsString(
                'sensitive-test-detail',
                $e->getMessage()
            );
        }

        Http::assertSentCount(1);
    }

    public function test_rechaza_respuesta_sin_access_token(): void
    {
        Http::fake([
            $this->tokenUrl() => Http::response([
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ], 200),
        ]);

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'respuesta de autenticación inválida'
        );

        (new GraphTokenService())->getAccessToken();
    }

    private function tokenUrl(): string
    {
        return sprintf(
            'https://login.microsoftonline.com/%s/oauth2/v2.0/token',
            $this->tenantId
        );
    }

    private function decodeBase64Url(string $value): string
    {
        $decoded = base64_decode(
            strtr($value, '-_', '+/'),
            true
        );

        $this->assertNotFalse($decoded);

        return $decoded;
    }

    public function test_rechaza_certificado_vencido(): void
    {
        Http::fake();

        $certificatePath = config(
            'services.microsoft_graph.certificate_path'
        );

        $privateKeyPath = config(
            'services.microsoft_graph.private_key_path'
        );

        $privateKey = \phpseclib3\Crypt\PublicKeyLoader::loadPrivateKey(
            file_get_contents($privateKeyPath)
        );

        $issuer = new \phpseclib3\File\X509();

        $issuer->setPrivateKey($privateKey);

        $issuer->setDN([
            'id-at-commonName' => 'FEPADE Expired Test',
        ]);

        $subject = new \phpseclib3\File\X509();

        $subject->setPublicKey(
            $privateKey->getPublicKey()
        );

        $subject->setDN([
            'id-at-commonName' => 'FEPADE Expired Test',
        ]);

        $x509 = new \phpseclib3\File\X509();

        $x509->setStartDate('-10 days');

        $x509->setEndDate('-1 day');

        $signed = $x509->sign($issuer, $subject);

        $this->assertNotFalse($signed);

        $certificate = $x509->saveX509($signed);

        $this->assertNotFalse($certificate);

        $this->assertNotFalse(
            file_put_contents(
                $certificatePath,
                $certificate
            )
        );

        $parsed = openssl_x509_parse($certificate);

        $this->assertNotFalse($parsed);

        $this->assertLessThan(
            time(),
            $parsed['validTo_time_t']
        );

        try {
            (new GraphTokenService())->getAccessToken();

            $this->fail(
                'El certificado vencido fue aceptado.'
            );

        } catch (\RuntimeException $e) {
            $this->assertSame(
                'El certificado de Microsoft Graph no se encuentra vigente.',
                $e->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_rechaza_certificado_inexistente(): void
    {
        Http::fake();

        config([
            'services.microsoft_graph.certificate_path' =>
                config('services.microsoft_graph.certificate_path')
                . '.missing',
        ]);

        try {
            (new GraphTokenService())->getAccessToken();

            $this->fail(
                'El certificado inexistente fue aceptado.'
            );

        } catch (\RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_rechaza_clave_privada_inexistente(): void
    {
        Http::fake();

        config([
            'services.microsoft_graph.private_key_path' =>
                config('services.microsoft_graph.private_key_path')
                . '.missing',
        ]);

        try {
            (new GraphTokenService())->getAccessToken();

            $this->fail(
                'La clave privada inexistente fue aceptada.'
            );

        } catch (\RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_maneja_error_de_conexion_en_autenticacion(): void
    {
        Http::fake([
            'https://login.microsoftonline.com/*' =>
                Http::failedConnection(),
        ]);

        try {
            (new GraphTokenService())->getAccessToken();

            $this->fail(
                'El error de conexion no fue detectado.'
            );

        } catch (\RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());

            $this->assertStringNotContainsString(
                'BEGIN PRIVATE KEY',
                $e->getMessage()
            );

            $this->assertStringNotContainsString(
                'client_assertion',
                $e->getMessage()
            );

            $this->assertNull($e->getPrevious());
        }
    }

    public function test_rechaza_tipo_de_token_invalido(): void
    {
        Http::fake([
            'https://login.microsoftonline.com/*' =>
                Http::response([
                    'access_token' => 'fake-access-token',
                    'token_type' => 'Invalid',
                    'expires_in' => 3600,
                ], 200),
        ]);

        try {
            (new GraphTokenService())->getAccessToken();

            $this->fail(
                'El tipo de token invalido fue aceptado.'
            );

        } catch (\RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());

            $this->assertStringNotContainsString(
                'fake-access-token',
                $e->getMessage()
            );
        }

        Http::assertSentCount(1);
    }
}
