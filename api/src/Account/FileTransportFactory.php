<?php

namespace App\Account;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Transport de test pour le développement local : « fichier://defaut » écrit chaque e-mail dans var/mails/*.eml
 * au lieu de l'envoyer. Jamais utilisé en production.
 */
final class FileTransportFactory extends AbstractTransportFactory
{
    public function __construct(#[Autowire('%kernel.project_dir%/var/mails')] private readonly string $dir)
    {
        parent::__construct();
    }

    protected function getSupportedSchemes(): array
    {
        return ['fichier'];
    }

    public function create(Dsn $dsn): TransportInterface
    {
        $dir = $this->dir;

        return new class($dir) extends AbstractTransport {
            public function __construct(private readonly string $dir)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                is_dir($this->dir) || mkdir($this->dir, 0700, true);
                file_put_contents($this->dir.'/'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.eml', $message->toString());
            }

            public function __toString(): string
            {
                return 'fichier://defaut';
            }
        };
    }
}
