<?php

declare(strict_types=1);

namespace Tests\Feature\MicrosoftGraph;

use App\Services\MicrosoftGraph\GraphMailService;
use App\Services\MicrosoftGraph\GraphTokenService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class GraphMailServiceTest extends TestCase
{
    private const SENDER = 'facilitadores@example.com';

    private const RECIPIENT = 'consultor@example.com';

    private const TOKEN = 'fake-access-token';

    private const ENDPOINT =
        'https://graph.microsoft.com/v1.0/users/'
        . 'facilitadores%40example.com/sendMail';

    private GraphTokenService $tokenService;

    private GraphMailService $mailService;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'services.microsoft_graph.sender' => self::SENDER,
            'services.microsoft_graph.connect_timeout' => 10,
            'services.microsoft_graph.timeout' => 30,
        ]);

        $this->tokenService = Mockery::mock(
            GraphTokenService::class
        );

        $this->mailService = new GraphMailService(
            $this->tokenService
        );
    }

    public function test_envia_mensaje_mime_correctamente(): void
    {
        $this->tokenService
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn(self::TOKEN);

        Http::fake([
            self::ENDPOINT => Http::response('', 202),
        ]);

        $mime = $this->createMimeMessage();

        $this->mailService->sendMime($mime);

        Http::assertSentCount(1);

        Http::assertSent(function (Request $request) use ($mime): bool {
            $this->assertSame(
                self::ENDPOINT,
                $request->url()
            );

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

            $this->assertSame(
                base64_encode($mime),
                $request->body()
            );

            $this->assertSame(
                $mime,
                base64_decode($request->body(), true)
            );

            return true;
        });
    }

    public function test_preserva_html_y_archivos_adjuntos(): void
    {
        $this->tokenService
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn(self::TOKEN);

        Http::fake([
            self::ENDPOINT => Http::response('', 202),
        ]);

        $email = (new Email())
            ->from(self::SENDER)
            ->to(self::RECIPIENT)
            ->subject('Invitación al Sistema de Facilitadores')
            ->text('Bienvenido al sistema.')
            ->html('<h1>Bienvenido al sistema</h1>')
            ->attach(
                'Contenido de prueba',
                'documento.txt',
                'text/plain'
            );

        $mime = $email->toString();

        $this->mailService->sendMime($mime);

        Http::assertSent(function (Request $request) use ($mime): bool {
            $decoded = base64_decode(
                $request->body(),
                true
            );

            $this->assertSame($mime, $decoded);

            $this->assertStringContainsString(
                'multipart/mixed',
                $decoded
            );

            $this->assertStringContainsString(
                'text/html',
                $decoded
            );

            $this->assertStringContainsString(
                'documento.txt',
                $decoded
            );

            return true;
        });

        Http::assertSentCount(1);
    }

    public function test_rechaza_remitente_invalido(): void
    {
        Http::fake();

        config([
            'services.microsoft_graph.sender' => null,
        ]);

        $this->tokenService
            ->shouldNotReceive('getAccessToken');

        try {
            $this->mailService->sendMime(
                $this->createMimeMessage()
            );

            $this->fail(
                'El remitente invalido fue aceptado.'
            );

        } catch (RuntimeException $e) {
            $this->assertStringContainsString(
                'remitente',
                $e->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_rechaza_mensaje_vacio(): void
    {
        Http::fake();

        $this->tokenService
            ->shouldNotReceive('getAccessToken');

        try {
            $this->mailService->sendMime('');

            $this->fail(
                'El mensaje vacio fue aceptado.'
            );

        } catch (RuntimeException $e) {
            $this->assertStringContainsString(
                'mensaje de correo',
                $e->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_invalida_token_ante_respuesta_401(): void
    {
        $this->tokenService
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn(self::TOKEN);

        $this->tokenService
            ->shouldReceive('invalidateToken')
            ->once();

        Http::fake([
            self::ENDPOINT => Http::response([
                'error' => [
                    'code' => 'InvalidAuthenticationToken',
                ],
            ], 401),
        ]);

        try {
            $this->mailService->sendMime(
                $this->createMimeMessage()
            );

            $this->fail(
                'La respuesta HTTP 401 fue aceptada.'
            );

        } catch (RuntimeException $e) {
            $this->assertSame(401, $e->getCode());

            $this->assertStringContainsString(
                'HTTP 401',
                $e->getMessage()
            );
        }

        Http::assertSentCount(1);
    }

    public function test_maneja_acceso_denegado_403(): void
    {
        $this->tokenService
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn(self::TOKEN);

        $this->tokenService
            ->shouldNotReceive('invalidateToken');

        Http::fake([
            self::ENDPOINT => Http::response([
                'error' => [
                    'code' => 'ErrorAccessDenied',
                    'message' => 'sensitive-test-detail',
                ],
            ], 403),
        ]);

        try {
            $this->mailService->sendMime(
                $this->createMimeMessage()
            );

            $this->fail(
                'La respuesta HTTP 403 fue aceptada.'
            );

        } catch (RuntimeException $e) {
            $this->assertSame(403, $e->getCode());

            $this->assertStringContainsString(
                'HTTP 403',
                $e->getMessage()
            );

            $this->assertStringNotContainsString(
                'sensitive-test-detail',
                $e->getMessage()
            );
        }

        Http::assertSentCount(1);
    }

    public function test_no_reintenta_envio_ante_error_429(): void
    {
        $this->tokenService
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn(self::TOKEN);

        Http::fake([
            self::ENDPOINT => Http::response(
                ['error' => 'TooManyRequests'],
                429,
                ['Retry-After' => '30']
            ),
        ]);

        try {
            $this->mailService->sendMime(
                $this->createMimeMessage()
            );

            $this->fail(
                'La respuesta HTTP 429 fue aceptada.'
            );

        } catch (RuntimeException $e) {
            $this->assertSame(429, $e->getCode());
        }

        Http::assertSentCount(1);
    }

    public function test_no_reintenta_envio_ante_error_500(): void
    {
        $this->tokenService
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn(self::TOKEN);

        Http::fake([
            self::ENDPOINT => Http::response(
                ['error' => 'InternalServerError'],
                500
            ),
        ]);

        try {
            $this->mailService->sendMime(
                $this->createMimeMessage()
            );

            $this->fail(
                'La respuesta HTTP 500 fue aceptada.'
            );

        } catch (RuntimeException $e) {
            $this->assertSame(500, $e->getCode());
        }

        Http::assertSentCount(1);
    }

    public function test_maneja_error_de_conexion(): void
    {
        $this->tokenService
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn(self::TOKEN);

        Http::fake([
            self::ENDPOINT => Http::failedConnection(
                'sensitive-connection-detail'
            ),
        ]);

        try {
            $this->mailService->sendMime(
                $this->createMimeMessage()
            );

            $this->fail(
                'El error de conexion no fue detectado.'
            );

        } catch (RuntimeException $e) {
            $this->assertStringContainsString(
                'No fue posible confirmar',
                $e->getMessage()
            );

            $this->assertStringNotContainsString(
                'sensitive-connection-detail',
                $e->getMessage()
            );
        }
    }

    public function test_no_envia_correo_si_falla_autenticacion(): void
    {
        Http::fake();

        $this->tokenService
            ->shouldReceive('getAccessToken')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'Error de autenticacion de prueba.'
                )
            );

        try {
            $this->mailService->sendMime(
                $this->createMimeMessage()
            );

            $this->fail(
                'El error de autenticacion no fue detectado.'
            );

        } catch (RuntimeException $e) {
            $this->assertSame(
                'Error de autenticacion de prueba.',
                $e->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    private function createMimeMessage(): string
    {
        return (new Email())
            ->from(self::SENDER)
            ->to(self::RECIPIENT)
            ->subject('Prueba Microsoft Graph')
            ->text('Correo de prueba.')
            ->html('<p>Correo de prueba.</p>')
            ->toString();
    }
}
