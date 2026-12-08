<?php

declare(strict_types=1);

namespace Tests\Feature\MicrosoftGraph;

use App\Mail\Transports\MicrosoftGraphTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Tests\TestCase;

class MicrosoftGraphIntegrationTest extends TestCase
{
    private const TENANT_ID =
        '11111111-1111-4111-8111-111111111111';

    private const CLIENT_ID =
        '22222222-2222-4222-8222-222222222222';

    private const SENDER =
        'facilitadores@example.com';

    private const RECIPIENT =
        'consultor@example.com';

    private const TOKEN =
        'integration-test-access-token';

    private string $directory;

    private string $certificatePath;

    private string $privateKeyPath;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->directory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'fepade-graph-integration-'
            . bin2hex(random_bytes(8));

        $this->assertTrue(
            mkdir($this->directory, 0700)
        );

        $this->certificatePath = $this->directory
            . DIRECTORY_SEPARATOR
            . 'certificate.crt';

        $this->privateKeyPath = $this->directory
            . DIRECTORY_SEPARATOR
            . 'private.key';

        $this->generateCertificate();

        config([
            'mail.default' => 'microsoft_graph',

            'mail.from.address' => self::SENDER,

            'mail.from.name' => 'Facilitadores FEPADE',

            'services.microsoft_graph.tenant_id'
                => self::TENANT_ID,

            'services.microsoft_graph.client_id'
                => self::CLIENT_ID,

            'services.microsoft_graph.sender'
                => self::SENDER,

            'services.microsoft_graph.certificate_path'
                => $this->certificatePath,

            'services.microsoft_graph.private_key_path'
                => $this->privateKeyPath,

            'services.microsoft_graph.connect_timeout'
                => 10,

            'services.microsoft_graph.timeout'
                => 30,

            'services.microsoft_graph.token_refresh_buffer'
                => 300,
        ]);

        app('mail.manager')->purge('microsoft_graph');
    }

    protected function tearDown(): void
    {
        if (
            isset($this->certificatePath)
            && is_file($this->certificatePath)
        ) {
            unlink($this->certificatePath);
        }

        if (
            isset($this->privateKeyPath)
            && is_file($this->privateKeyPath)
        ) {
            unlink($this->privateKeyPath);
        }

        if (
            isset($this->directory)
            && is_dir($this->directory)
        ) {
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function test_laravel_resuelve_transporte_registrado(): void
    {
        Http::fake();

        $transport = Mail::mailer('microsoft_graph')
            ->getSymfonyTransport();

        $this->assertInstanceOf(
            MicrosoftGraphTransport::class,
            $transport
        );

        $this->assertSame(
            'microsoft_graph',
            (string) $transport
        );

        Http::assertNothingSent();
    }

    public function test_envia_correo_desde_laravel_mail(): void
    {
        $this->fakeSuccessfulResponses();

        Mail::raw(
            'Correo de integracion Microsoft Graph.',
            function (Message $message): void {
                $message
                    ->to(self::RECIPIENT)
                    ->subject('Prueba de integracion');
            }
        );

        Http::assertSentCount(2);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== $this->tokenUrl()) {
                return false;
            }

            $this->assertSame(
                'client_credentials',
                $request['grant_type']
            );

            $this->assertSame(
                self::CLIENT_ID,
                $request['client_id']
            );

            $this->assertSame(
                'https://graph.microsoft.com/.default',
                $request['scope']
            );

            $this->assertCount(
                3,
                explode('.', $request['client_assertion'])
            );

            return true;
        });

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== $this->mailUrl()) {
                return false;
            }

            $this->assertSame(
                'POST',
                $request->method()
            );

            $this->assertTrue(
                $request->hasHeader(
                    'Authorization',
                    'Bearer ' . self::TOKEN
                )
            );

            $this->assertTrue(
                $request->hasHeader(
                    'Content-Type',
                    'text/plain'
                )
            );

            $mime = base64_decode(
                $request->body(),
                true
            );

            $this->assertNotFalse($mime);

            $this->assertStringContainsString(
                self::SENDER,
                $mime
            );

            $this->assertStringContainsString(
                'To: ' . self::RECIPIENT,
                $mime
            );

            $this->assertStringContainsString(
                'Subject: Prueba de integracion',
                $mime
            );

            $this->assertStringContainsString(
                'Correo de integracion Microsoft Graph.',
                $mime
            );

            return true;
        });
    }

    public function test_envia_correo_html_desde_laravel(): void
    {
        $this->fakeSuccessfulResponses();

        Mail::html(
            '<h1>Bienvenido al Sistema de Facilitadores</h1>',
            function (Message $message): void {
                $message
                    ->to(self::RECIPIENT)
                    ->subject('Prueba HTML');
            }
        );

        Http::assertSentCount(2);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== $this->mailUrl()) {
                return false;
            }

            $mime = base64_decode(
                $request->body(),
                true
            );

            $this->assertNotFalse($mime);

            $this->assertStringContainsString(
                'text/html',
                $mime
            );

            $this->assertStringContainsString(
                'Bienvenido al Sistema de Facilitadores',
                $mime
            );

            return true;
        });
    }

    public function test_reutiliza_token_en_dos_envios(): void
    {
        $this->fakeSuccessfulResponses();

        $this->sendTestMail('Primer correo');

        $this->sendTestMail('Segundo correo');

        Http::assertSentCount(3);

        $tokenRequests = Http::recorded(
            fn (Request $request): bool =>
                $request->url() === $this->tokenUrl()
        );

        $mailRequests = Http::recorded(
            fn (Request $request): bool =>
                $request->url() === $this->mailUrl()
        );

        $this->assertCount(1, $tokenRequests);

        $this->assertCount(2, $mailRequests);
    }

    public function test_maneja_error_de_autenticacion(): void
    {
        Http::fake([
            $this->tokenUrl() => Http::response([
                'error' => 'invalid_client',
                'error_description' => 'sensitive-test-detail',
            ], 401),
        ]);

        try {
            $this->sendTestMail();

            $this->fail(
                'El error de autenticacion no fue detectado.'
            );

        } catch (TransportExceptionInterface $e) {
            $this->assertSame(
                401,
                $e->getCode()
            );

            $this->assertStringNotContainsString(
                'sensitive-test-detail',
                $e->getMessage()
            );
        }

        Http::assertSentCount(1);

        Http::assertNotSent(
            fn (Request $request): bool =>
                $request->url() === $this->mailUrl()
        );
    }

    public function test_maneja_error_de_envio(): void
    {
        Http::fake([
            $this->tokenUrl() => Http::response(
                $this->tokenResponse(),
                200
            ),

            $this->mailUrl() => Http::response([
                'error' => [
                    'code' => 'ErrorAccessDenied',
                    'message' => 'sensitive-test-detail',
                ],
            ], 403),
        ]);

        try {
            $this->sendTestMail();

            $this->fail(
                'El error de envio no fue detectado.'
            );

        } catch (TransportExceptionInterface $e) {
            $this->assertSame(
                403,
                $e->getCode()
            );

            $this->assertStringNotContainsString(
                'sensitive-test-detail',
                $e->getMessage()
            );
        }

        Http::assertSentCount(2);
    }

    public function test_rechaza_remitente_no_autorizado(): void
    {
        Http::fake();

        try {
            Mail::raw(
                'Correo de prueba.',
                function (Message $message): void {
                    $message
                        ->from('otro@example.com')
                        ->to(self::RECIPIENT)
                        ->subject('Remitente no autorizado');
                }
            );

            $this->fail(
                'El remitente no autorizado fue aceptado.'
            );

        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString(
                'no corresponde al buzon autorizado',
                $e->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_rechaza_bcc_desde_laravel_mail(): void
    {
        Http::fake();

        try {
            Mail::raw(
                'Correo de prueba.',
                function (Message $message): void {
                    $message
                        ->to(self::RECIPIENT)
                        ->bcc('oculto@example.com')
                        ->subject('Prueba BCC');
                }
            );

            $this->fail(
                'El destinatario BCC fue aceptado.'
            );

        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString(
                'no admite BCC',
                $e->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    private function generateCertificate(): void
    {
        $options = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'digest_alg' => 'sha256',
        ];

        $privateKey = openssl_pkey_new($options);

        $this->assertNotFalse($privateKey);

        $csr = openssl_csr_new(
            ['commonName' => 'FEPADE Graph Integration Test'],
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
                $this->privateKeyPath,
                null,
                $options
            )
        );

        $this->assertTrue(
            openssl_x509_export_to_file(
                $certificate,
                $this->certificatePath
            )
        );
    }

    private function tokenUrl(): string
    {
        return sprintf(
            'https://login.microsoftonline.com/%s/oauth2/v2.0/token',
            self::TENANT_ID
        );
    }

    private function mailUrl(): string
    {
        return sprintf(
            'https://graph.microsoft.com/v1.0/users/%s/sendMail',
            rawurlencode(self::SENDER)
        );
    }

    private function tokenResponse(): array
    {
        return [
            'access_token' => self::TOKEN,
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ];
    }

    private function fakeSuccessfulResponses(): void
    {
        Http::fake([
            $this->tokenUrl() => Http::response(
                $this->tokenResponse(),
                200
            ),

            $this->mailUrl() => Http::response(
                '',
                202
            ),
        ]);
    }

    private function sendTestMail(
        string $subject = 'Prueba de integracion'
    ): void {
        Mail::raw(
            'Correo de prueba.',
            function (Message $message) use ($subject): void {
                $message
                    ->to(self::RECIPIENT)
                    ->subject($subject);
            }
        );
    }
}
