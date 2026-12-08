<?php

declare(strict_types=1);

namespace App\Mail\Transports;

use App\Services\MicrosoftGraph\GraphMailService;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

class MicrosoftGraphTransport extends AbstractTransport
{
    public function __construct(
        private readonly GraphMailService $mailService
    ) {
        parent::__construct();
    }

    /**
     * Identificador del transporte.
     */
    public function __toString(): string
    {
        return 'microsoft_graph';
    }

    /**
     * Procesar y enviar el mensaje mediante Microsoft Graph.
     */
    protected function doSend(SentMessage $message): void
    {
        try {
            $email = $message->getOriginalMessage();

            if (! $email instanceof Email) {
                throw new TransportException(
                    'Microsoft Graph requiere un mensaje de tipo Email.'
                );
            }

            foreach ($email->getHeaders()->all() as $header) {
                if (str_starts_with(
                    strtolower($header->getName()),
                    'resent-'
                )) {
                    throw new TransportException(
                        'El transporte Microsoft Graph no admite encabezados Resent.'
                    );
                }
            }
            
            $this->validateSender($message, $email);

            $this->validateRecipients($message, $email);

            $this->mailService->sendMime(
                $message->toString()
            );

        } catch (TransportException $e) {
            throw $e;

        } catch (Throwable $e) {
            throw new TransportException(
                'No fue posible procesar el envio mediante Microsoft Graph.',
                (int) $e->getCode()
            );
        }
    }

    /**
     * Validar el remitente autorizado.
     */
    private function validateSender(
        SentMessage $message,
        Email $email
    ): void {
        $sender = config('services.microsoft_graph.sender');

        if (
            ! is_string($sender)
            || ! filter_var($sender, FILTER_VALIDATE_EMAIL)
        ) {
            throw new TransportException(
                'El remitente de Microsoft Graph no esta configurado correctamente.'
            );
        }

        $from = $email->getFrom();

        if (count($from) !== 1) {
            throw new TransportException(
                'El mensaje debe contener un unico remitente.'
            );
        }

        if (
            strcasecmp(
                $from[0]->getAddress(),
                $sender
            ) !== 0
        ) {
            throw new TransportException(
                'El remitente del mensaje no corresponde al buzon autorizado.'
            );
        }

        $envelopeSender = $message
            ->getEnvelope()
            ->getSender()
            ->getAddress();

        if (strcasecmp($envelopeSender, $sender) !== 0) {
            throw new TransportException(
                'El remitente del envelope no corresponde al buzon autorizado.'
            );
        }

        $explicitSender = $email->getSender();

        if (
            $explicitSender !== null
            && strcasecmp(
                $explicitSender->getAddress(),
                $sender
            ) !== 0
        ) {
            throw new TransportException(
                'El encabezado Sender no corresponde al buzon autorizado.'
            );
        }
    }

    /**
     * Validar destinatarios del mensaje y del envelope.
     */
    private function validateRecipients(
        SentMessage $message,
        Email $email
    ): void {
        if (
            $email->getBcc() !== []
            || $email->getHeaders()->has('Bcc')
        ) {
            throw new TransportException(
                'El transporte Microsoft Graph no admite BCC en esta version.'
            );
        }

        $messageRecipients = $this->normalizeAddresses(
            array_merge(
                $email->getTo(),
                $email->getCc()
            )
        );

        $envelopeRecipients = $this->normalizeAddresses(
            $message->getEnvelope()->getRecipients()
        );

        if ($messageRecipients === []) {
            throw new TransportException(
                'El mensaje no contiene destinatarios.'
            );
        }

        if ($messageRecipients !== $envelopeRecipients) {
            throw new TransportException(
                'Los destinatarios del mensaje no coinciden con los del envelope.'
            );
        }
    }

    /**
     * Normalizar destinatarios para su comparacion.
     *
     * @param Address[] $addresses
     * @return string[]
     */
    private function normalizeAddresses(
        array $addresses
    ): array {
        $normalized = array_map(
            static function (Address $address): string {
                $value = $address->getAddress();
                $position = strrpos($value, '@');

                if ($position === false) {
                    return $value;
                }

                return substr($value, 0, $position)
                    . '@'
                    . strtolower(substr($value, $position + 1));
            },
            $addresses
        );

        $normalized = array_values(
            array_unique($normalized)
        );

        sort($normalized, SORT_STRING);

        return $normalized;
    }
}
