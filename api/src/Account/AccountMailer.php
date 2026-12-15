<?php

namespace App\Account;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * E-mails liés au compte (vérification d'adresse, mot de passe oublié). Désactivés par défaut (ACCOUNT_EMAILS=0) :
 * c'est le cas en production pour l'instant, décision du 15/12/2026. Ils passent par un transport à part,
 * ACCOUNT_MAILER_DSN (null://null par défaut ; en local fichier://defaut écrit les messages dans var/mails/).
 * Les rappels de fin de contrat gardent MAILER_DSN. Les liens portent le jeton après « # » : il n'est jamais envoyé au serveur ni écrit dans ses journaux.
 */
final readonly class AccountMailer
{
    public function __construct(
        private MailerInterface $mailer,
        #[Autowire('%env(default::MAILER_FROM)%')] private ?string $from,
        #[Autowire('%env(DEFAULT_URI)%')] private string $baseUri,
        #[Autowire('%env(bool:ACCOUNT_EMAILS)%')] private bool $enabled,
    ) {
    }

    /** Les e-mails de compte partent-ils vraiment ? (Sinon l'application propose de demander à l'administrateur.) */
    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function link(string $action, string $token): string
    {
        return rtrim($this->baseUri, '/').'/#'.$action.'='.$token;
    }

    public function verification(string $to, string $token): void
    {
        $this->send($to, 'Vérifiez votre adresse e-mail', "Bonjour,\n\nPour confirmer votre adresse e-mail dans Mon planning, ouvrez ce lien (valable 48 heures) :\n"
            .$this->link('verifier', $token)."\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.\n");
    }

    public function reset(string $to, string $token): void
    {
        $this->send($to, 'Nouveau mot de passe', "Bonjour,\n\nPour choisir un nouveau mot de passe dans Mon planning, ouvrez ce lien (valable 1 heure) :\n"
            .$this->link('reinitialiser', $token)."\n\nSi vous n'avez rien demandé, ignorez ce message : votre mot de passe ne change pas.\n");
    }

    private function send(string $to, string $subject, string $text): void
    {
        $email = (new Email())->from($this->from ?: 'ne-pas-repondre@planning.invalid')->to($to)->subject($subject)->text($text);
        $email->getHeaders()->addTextHeader('X-Transport', 'comptes');
        $this->mailer->send($email);
    }
}
