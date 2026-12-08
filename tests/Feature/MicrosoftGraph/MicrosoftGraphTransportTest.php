<?php

declare(strict_types=1);

namespace Tests\Feature\MicrosoftGraph;

use App\Mail\Transports\MicrosoftGraphTransport;
use App\Services\MicrosoftGraph\GraphMailService;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class MicrosoftGraphTransportTest extends TestCase
{
    private const SENDER = 'facilitadores@example.com';

    private const RECIPIENT = 'consultor@example.com';

    private const CC = 'gestor@example.com';

    private GraphMailService $mailService;

    private MicrosoftGraphTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'services.microsoft_graph.sender' => self::SENDER,
        ]);

        $this->mailService = Mockery::mock(
            GraphMailService::class
        );

        $this->transport = new MicrosoftGraphTransport(
            $this->mailService
        );
    }

    public function test_identificador_del_transporte(): void
    {
        $this->assertSame(
            'microsoft_graph',
            (string) $this->transport
        );
    }

    public function test_envia_mensaje_mime_correctamente(): void
    {
        $this->mailService
            ->shouldReceive('sendMime')
            ->once()
            ->with(Mockery::on(function (string $mime): bool {
                $this->assertStringContainsString(
                    'From: ' . self::SENDER,
                    $mime
                );

                $this->assertStringContainsString(
                    'To: ' . self::RECIPIENT,
                    $mime
                );

                $this->assertStringContainsString(
                    'Subject: Prueba Microsoft Graph',
                    $mime
                );

                $this->assertStringContainsString(
                    'Message-ID:',
                    $mime
                );

                return true;
            }));

        $sentMessage = $this->transport->send(
            $this->createEmail()
        );

        $this->assertInstanceOf(
            SentMessage::class,
            $sentMessage
        );
    }

    public function test_preserva_html_y_archivos_adjuntos(): void
    {
        $email = $this->createEmail()
            ->attach(
                'Contenido de prueba',
                'documento.txt',
                'text/plain'
            );

        $this->mailService
            ->shouldReceive('sendMime')
            ->once()
            ->with(Mockery::on(function (string $mime): bool {
                $this->assertStringContainsString(
                    'multipart/mixed',
                    $mime
                );

                $this->assertStringContainsString(
                    'text/html',
                    $mime
                );

                $this->assertStringContainsString(
                    'documento.txt',
                    $mime
                );

                return true;
            }));

        $this->assertInstanceOf(
            SentMessage::class,
            $this->transport->send($email)
        );
    }

    public function test_permite_destinatarios_to_y_cc(): void
    {
        $email = $this->createEmail()
            ->cc(self::CC);

        $this->mailService
            ->shouldReceive('sendMime')
            ->once()
            ->with(Mockery::on(function (string $mime): bool {
                $this->assertStringContainsString(
                    'To: ' . self::RECIPIENT,
                    $mime
                );

                $this->assertStringContainsString(
                    'Cc: ' . self::CC,
                    $mime
                );

                return true;
            }));

        $this->assertInstanceOf(
            SentMessage::class,
            $this->transport->send($email)
        );
    }

    public function test_rechaza_remitente_no_configurado(): void
    {
        config([
            'services.microsoft_graph.sender' => null,
        ]);

        $this->mailService
            ->shouldNotReceive('sendMime');

        $this->expectException(
            TransportException::class
        );

        $this->expectExceptionMessage(
            'no esta configurado correctamente'
        );

        $this->transport->send(
            $this->createEmail()
        );
    }

    public function test_rechaza_remitente_no_autorizado(): void
    {
        $email = $this->createEmail()
            ->from('otro@example.com');

        $this->mailService
            ->shouldNotReceive('sendMime');

        $this->expectException(
            TransportException::class
        );

        $this->expectExceptionMessage(
            'El remitente del mensaje no corresponde'
        );

        $this->transport->send($email);
    }

    public function test_rechaza_envelope_sender_no_autorizado(): void
    {
        $envelope = new Envelope(
            new Address('otro@example.com'),
            [new Address(self::RECIPIENT)]
        );

        $this->mailService
            ->shouldNotReceive('sendMime');

        $this->expectException(
            TransportException::class
        );

        $this->expectExceptionMessage(
            'El remitente del envelope no corresponde'
        );

        $this->transport->send(
            $this->createEmail(),
            $envelope
        );
    }

    public function test_rechaza_encabezado_sender_no_autorizado(): void
    {
        $email = $this->createEmail()
            ->sender('otro@example.com');

        $envelope = new Envelope(
            new Address(self::SENDER),
            [new Address(self::RECIPIENT)]
        );

        $this->mailService
            ->shouldNotReceive('sendMime');

        $this->expectException(
            TransportException::class
        );

        $this->expectExceptionMessage(
            'El encabezado Sender no corresponde'
        );

        $this->transport->send(
            $email,
            $envelope
        );
    }

    public function test_rechaza_destinatarios_bcc(): void
    {
        $email = $this->createEmail()
            ->bcc('oculto@example.com');

        $this->mailService
            ->shouldNotReceive('sendMime');

        $this->expectException(
            TransportException::class
        );

        $this->expectExceptionMessage(
            'no admite BCC'
        );

        $this->transport->send($email);
    }

    public function test_rechaza_destinatarios_envelope_diferentes(): void
    {
        $envelope = new Envelope(
            new Address(self::SENDER),
            [new Address('otro@example.com')]
        );

        $this->mailService
            ->shouldNotReceive('sendMime');

        $this->expectException(
            TransportException::class
        );

        $this->expectExceptionMessage(
            'Los destinatarios del mensaje no coinciden'
        );

        $this->transport->send(
            $this->createEmail(),
            $envelope
        );
    }

    public function test_rechaza_destinatarios_adicionales_en_envelope(): void
    {
        $envelope = new Envelope(
            new Address(self::SENDER),
            [
                new Address(self::RECIPIENT),
                new Address('adicional@example.com'),
            ]
        );

        $this->mailService
            ->shouldNotReceive('sendMime');

        $this->expectException(
            TransportException::class
        );

        $this->expectExceptionMessage(
            'Los destinatarios del mensaje no coinciden'
        );

        $this->transport->send(
            $this->createEmail(),
            $envelope
        );
    }

    public function test_permite_destinatarios_en_diferente_orden(): void
    {
        $email = $this->createEmail()
            ->cc(self::CC);

        $envelope = new Envelope(
            new Address(self::SENDER),
            [
                new Address(self::CC),
                new Address(self::RECIPIENT),
            ]
        );

        $this->mailService
            ->shouldReceive('sendMime')
            ->once();

        $this->assertInstanceOf(
            SentMessage::class,
            $this->transport->send(
                $email,
                $envelope
            )
        );
    }

    public function test_convierte_error_del_servicio_en_transport_exception(): void
    {
        $this->mailService
            ->shouldReceive('sendMime')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'sensitive-test-detail',
                    403
                )
            );

        try {
            $this->transport->send(
                $this->createEmail()
            );

            $this->fail(
                'El error del servicio no fue detectado.'
            );

        } catch (TransportException $e) {
            $this->assertSame(
                403,
                $e->getCode()
            );

            $this->assertStringContainsString(
                'No fue posible procesar',
                $e->getMessage()
            );

            $this->assertStringNotContainsString(
                'sensitive-test-detail',
                $e->getMessage()
            );

            $this->assertNull(
                $e->getPrevious()
            );
        }
    }

    private function createEmail(): Email
    {
        return (new Email())
            ->from(self::SENDER)
            ->to(self::RECIPIENT)
            ->subject('Prueba Microsoft Graph')
            ->text('Correo de prueba.')
            ->html('<p>Correo de prueba.</p>');
    }
}
