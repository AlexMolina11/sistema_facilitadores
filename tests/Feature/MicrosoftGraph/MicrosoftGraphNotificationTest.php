<?php

declare(strict_types=1);

namespace Tests\Feature\MicrosoftGraph;

use App\Modules\Fac\Models\Consultor;
use App\Modules\Seg\Models\Invitacion;
use App\Modules\Seg\Models\Usuario;
use App\Modules\Seg\Notifications\ConsultorInvitationNotification;
use App\Services\MicrosoftGraph\GraphTokenService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Tests\TestCase;

class MicrosoftGraphNotificationTest extends TestCase
{
    private const SENDER = 'facilitadores@example.com';

    private const RECIPIENT = 'consultor@example.com';

    private const TOKEN = 'notification-test-access-token';

    private const INVITATION_TOKEN =
        'invitacion-token-ficticio-123456789';

    private const RESET_TOKEN =
        'recuperacion-token-ficticio-123456789';

    private const QR_PATH =
        'invitaciones/prueba-notificacion.svg';

    private GraphTokenService $tokenService;
    private int $graphResponseStatus = 202;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        Storage::fake('public');

        config([
            'mail.default' => 'microsoft_graph',

            'mail.from.address' => self::SENDER,

            'mail.from.name' => 'Facilitadores FEPADE',

            'services.microsoft_graph.sender'
                => self::SENDER,

            'services.microsoft_graph.connect_timeout'
                => 10,

            'services.microsoft_graph.timeout'
                => 30,
        ]);

        $this->tokenService = Mockery::mock(
            GraphTokenService::class
        );

        $this->tokenService
            ->shouldReceive('getAccessToken')
            ->andReturn(self::TOKEN);

        $this->app->instance(
            GraphTokenService::class,
            $this->tokenService
        );

        $this->app->forgetInstance(
            \App\Services\MicrosoftGraph\GraphMailService::class
        );

        app('mail.manager')->purge('microsoft_graph');

        Http::fake([
            $this->mailUrl() => function (Request $request) {
                if ($this->graphResponseStatus === 202) {
                    return Http::response('', 202);
                }

                return Http::response([
                    'error' => [
                        'code' => 'ErrorAccessDenied',
                        'message' => 'sensitive-test-detail',
                    ],
                ], $this->graphResponseStatus);
            },
        ]);
    }

    public function test_envia_invitacion_con_qr(): void
    {
        Storage::disk('public')->put(
            self::QR_PATH,
            '<svg xmlns="http://www.w3.org/2000/svg"></svg>'
        );

        $invitacion = $this->createInvitation();

        $this->sendInvitation($invitacion);

        $mime = $this->getSentMime();

        $html = $this->getDecodedHtml($mime);

        $this->assertSubject(
            'Invitación al Sistema de Facilitadores FEPADE',
            $mime
        );

        $this->assertStringContainsString(
            'Carlos Alberto Martínez López',
            $html
        );

        $this->assertStringContainsString(
            'Crear mi acceso',
            $html
        );

        $this->assertStringContainsString(
            'Código QR de acceso',
            $html
        );

        $this->assertStringContainsString(
            url(Storage::disk('public')->url(self::QR_PATH)),
            $html
        );

        $this->assertStringContainsString(
            $invitacion->url_invitacion,
            $html
        );
    }

    public function test_envia_invitacion_sin_qr(): void
    {
        $invitacion = $this->createInvitation([
            'ruta_qr' => null,
        ]);

        $this->sendInvitation($invitacion);

        $html = $this->getDecodedHtml(
            $this->getSentMime()
        );

        $this->assertStringContainsString(
            'Crear mi acceso',
            $html
        );

        $this->assertStringNotContainsString(
            'Código QR de acceso',
            $html
        );

        $this->assertStringContainsString(
            $invitacion->url_invitacion,
            $html
        );
    }

    public function test_envia_invitacion_si_archivo_qr_no_existe(): void
    {
        $invitacion = $this->createInvitation();

        Storage::disk('public')->assertMissing(
            self::QR_PATH
        );

        $this->sendInvitation($invitacion);

        $html = $this->getDecodedHtml(
            $this->getSentMime()
        );

        $this->assertStringContainsString(
            'Crear mi acceso',
            $html
        );

        $this->assertStringNotContainsString(
            'Código QR de acceso',
            $html
        );
    }

    public function test_plantilla_utiliza_alias_si_no_hay_consultor(): void
    {
        $invitacion = $this->createInvitation([
            'id_consultor' => null,
            'alias' => 'Consultor invitado de prueba',
            'ruta_qr' => null,
        ]);

        $invitacion->setRelation('consultor', null);

        $this->sendInvitation($invitacion);

        $html = $this->getDecodedHtml(
            $this->getSentMime()
        );

        $this->assertStringContainsString(
            'Consultor invitado de prueba',
            $html
        );

        $this->assertStringNotContainsString(
            'Carlos Alberto Martínez López',
            $html
        );
    }

    public function test_invitacion_sin_fecha_de_expiracion(): void
    {
        $invitacion = $this->createInvitation([
            'fecha_expiracion' => null,
            'max_usos' => null,
        ]);

        $this->sendInvitation($invitacion);

        $html = $this->getDecodedHtml(
            $this->getSentMime()
        );

        $this->assertStringContainsString(
            'esta invitación no tiene una fecha de expiración configurada',
            $html
        );

        $this->assertStringNotContainsString(
            'El enlace permite un máximo de',
            $html
        );
    }

    public function test_preserva_vigencia_usos_y_enlaces(): void
    {
        $invitacion = $this->createInvitation();

        $this->sendInvitation($invitacion);

        $html = $this->getDecodedHtml(
            $this->getSentMime()
        );

        $this->assertStringContainsString(
            $invitacion->fecha_expiracion->format('d/m/Y h:i A'),
            $html
        );

        $this->assertStringContainsString(
            '1 uso',
            $html
        );

        $this->assertStringContainsString(
            self::INVITATION_TOKEN,
            $html
        );

        $this->assertGreaterThanOrEqual(
            3,
            substr_count(
                $html,
                $invitacion->url_invitacion
            )
        );

        $this->assertStringContainsString(
            '<v:roundrect',
            $html
        );

        $this->assertStringContainsString(
            'logo-fepade-horizontal-negro.png',
            $html
        );
    }

    public function test_envia_recuperacion_desde_modelo_usuario(): void
    {
        $usuario = $this->createUser();

        $usuario->sendPasswordResetNotification(
            self::RESET_TOKEN
        );

        $mime = $this->getSentMime();

        $html = $this->getDecodedHtml($mime);

        $this->assertSubject(
            'Restablecimiento de contraseña · Facilitadores FEPADE',
            $mime
        );

        $this->assertStringContainsString(
            'Restablecer contraseña',
            $html
        );

        $this->assertStringContainsString(
            '60 minutos',
            $html
        );

        $this->assertStringContainsString(
            'logo-fepade-horizontal-negro.png',
            $html
        );
    }

    public function test_preserva_token_y_correo_de_recuperacion(): void
    {
        $usuario = $this->createUser();

        $usuario->sendPasswordResetNotification(
            self::RESET_TOKEN
        );

        $html = $this->getDecodedHtml(
            $this->getSentMime()
        );

        $expectedUrl = url(
            route('password.reset', [
                'token' => self::RESET_TOKEN,
                'email' => self::RECIPIENT,
            ], false)
        );

        $this->assertStringContainsString(
            self::RESET_TOKEN,
            $html
        );

        $this->assertGreaterThanOrEqual(
            2,
            substr_count($html, $expectedUrl)
        );

        $query = parse_url(
            $expectedUrl,
            PHP_URL_QUERY
        );

        parse_str((string) $query, $parameters);

        $this->assertSame(
            self::RECIPIENT,
            $parameters['email'] ?? null
        );
    }

    public function test_maneja_error_graph_en_invitacion(): void
    {
        $this->fakeRejectedResponse();

        try {
            $this->sendInvitation(
                $this->createInvitation()
            );

            $this->fail(
                'El error de envio no fue detectado.'
            );

        } catch (TransportExceptionInterface $e) {
            $this->assertSame(403, $e->getCode());

            $this->assertStringNotContainsString(
                'sensitive-test-detail',
                $e->getMessage()
            );
        }

        Http::assertSentCount(1);
    }

    public function test_maneja_error_graph_en_recuperacion(): void
    {
        $this->fakeRejectedResponse();

        try {
            $this->createUser()
                ->sendPasswordResetNotification(
                    self::RESET_TOKEN
                );

            $this->fail(
                'El error de envio no fue detectado.'
            );

        } catch (TransportExceptionInterface $e) {
            $this->assertSame(403, $e->getCode());

            $this->assertStringNotContainsString(
                'sensitive-test-detail',
                $e->getMessage()
            );
        }

        Http::assertSentCount(1);
    }

    private function createInvitation(
        array $attributes = []
    ): Invitacion {
        $consultor = new Consultor([
            'nombres' => 'Carlos Alberto',
            'apellidos' => 'Martínez López',
            'activo' => true,
        ]);

        $invitacion = new Invitacion(
            array_replace([
                'id_consultor' => 999999,

                'id_rol' => 1,

                'alias' => 'Invitacion de prueba',

                'token' => self::INVITATION_TOKEN,

                'url_invitacion' => route(
                    'registro.invitacion.show',
                    ['token' => self::INVITATION_TOKEN]
                ),

                'ruta_qr' => self::QR_PATH,

                'duracion_horas' => 48,

                'max_usos' => 1,

                'usos_actuales' => 0,

                'fecha_expiracion' => now()->addHours(48),

                'activa' => true,

                'revocada' => false,
            ], $attributes)
        );

        $invitacion->setRelation(
            'consultor',
            $consultor
        );

        return $invitacion;
    }

    private function createUser(): Usuario
    {
        return new Usuario([
            'nombres' => 'Carlos Alberto',
            'apellidos' => 'Martínez López',
            'email' => self::RECIPIENT,
            'activo' => true,
        ]);
    }

    private function sendInvitation(
        Invitacion $invitacion
    ): void {
        Notification::route(
            'mail',
            self::RECIPIENT
        )->notify(
            new ConsultorInvitationNotification(
                $invitacion
            )
        );
    }

    private function mailUrl(): string
    {
        return sprintf(
            'https://graph.microsoft.com/v1.0/users/%s/sendMail',
            rawurlencode(self::SENDER)
        );
    }

    private function getSentMime(): string
    {
        Http::assertSentCount(1);

        $requests = Http::recorded(
            fn (Request $request): bool =>
                $request->url() === $this->mailUrl()
        );

        $this->assertCount(1, $requests);

        $request = $requests->first()[0];

        $this->assertSame('POST', $request->method());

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

        return $mime;
    }

    private function getDecodedHtml(
        string $mime
    ): string {
        $parts = preg_split(
            "/\r?\n\r?\n/",
            $mime,
            2
        );

        $this->assertCount(2, $parts);

        [$headers, $body] = $parts;

        $this->assertStringContainsString(
            'text/html',
            strtolower($headers)
        );

        if (
            stripos(
                $headers,
                'Content-Transfer-Encoding: quoted-printable'
            ) !== false
        ) {
            $body = quoted_printable_decode($body);

        } elseif (
            stripos(
                $headers,
                'Content-Transfer-Encoding: base64'
            ) !== false
        ) {
            $decoded = base64_decode($body, true);

            $this->assertNotFalse($decoded);

            $body = $decoded;
        }

        return html_entity_decode(
            $body,
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
    }

    private function assertSubject(
        string $expected,
        string $mime
    ): void {
        $headers = preg_split(
            "/\r?\n\r?\n/",
            $mime,
            2
        )[0];

        $headers = preg_replace(
            "/\r?\n[ \t]+/",
            ' ',
            $headers
        );

        $found = preg_match(
            '/^Subject:[ \t]*(.+)$/mi',
            $headers,
            $matches
        );

        $this->assertSame(1, $found);

        $subject = iconv_mime_decode(
            trim($matches[1]),
            ICONV_MIME_DECODE_CONTINUE_ON_ERROR,
            'UTF-8'
        );

        $this->assertNotFalse($subject);

        $this->assertSame(
            $expected,
            $subject
        );
    }

    private function fakeRejectedResponse(): void
    {
        $this->graphResponseStatus = 403;
    }
}
