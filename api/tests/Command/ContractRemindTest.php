<?php

namespace App\Tests\Command;

use App\Tests\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Rappel de fin de contrat par e-mail : 5 jours avant, un seul e-mail par date de fin, un e-mail par compte.
 * Aujourd'hui = 15/11/2026 (voir ApiTestCase). Aucun envoi réel (MAILER_DSN=null://null).
 */
final class ContractRemindTest extends ApiTestCase
{
    private function remind(array $options = []): CommandTester
    {
        $t = new CommandTester((new Application(static::$kernel))->find('app:contracts:remind'));
        $t->execute($options);

        return $t;
    }

    public function testRemindsOnceWithinFiveDaysAndAgainForANewDate(): void
    {
        $this->createUser();
        $this->loginAs();
        [, $n] = $this->cabinet('Les Tilleuls', ['Hélène A.', 'Isabelle R.', 'Camille P.', 'Laure V.']);
        $set = fn (string $who, string $end) => $this->api('PUT', '/api/nurses/'.$n[$who].'/contract', ['end' => $end]);
        $set('Hélène A.', '2026-11-20');   // dans 5 jours : rappel
        $set('Isabelle R.', '2026-11-21'); // dans 6 jours : pas encore
        $set('Camille P.', '2026-11-14');  // déjà terminé : pas d'e-mail
        $set('Laure V.', '2026-11-15');    // aujourd'hui : rappel

        $t = $this->remind();
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        self::assertEmailCount(1, null, 'Un seul e-mail pour le compte, avec les deux contrats');
        $mail = self::getMailerMessage();
        self::assertEmailAddressContains($mail, 'To', 'infirmiere@exemple.fr');
        self::assertEmailAddressContains($mail, 'From', 'rappels@planning.test');
        self::assertEmailHeaderSame($mail, 'Subject', '2 contrats se terminent bientôt');
        self::assertEmailTextBodyContains($mail, "Laure V. (Les Tilleuls) : aujourd'hui, le 15 novembre 2026");
        self::assertEmailTextBodyContains($mail, 'Hélène A. (Les Tilleuls) : dans 5 jours, le 20 novembre 2026');
        self::assertStringNotContainsString('Isabelle', $mail->getTextBody());
        self::assertStringNotContainsString('Camille', $mail->getTextBody());

        // Relancée le même jour (ou le lendemain) : rien de nouveau.
        $t = $this->remind();
        self::assertStringContainsString('Aucun rappel', $t->getDisplay());

        // Nouvelle date de fin pour Hélène : nouveau rappel quand elle entre dans les 5 jours.
        $set('Hélène A.', '2026-11-18');
        $this->remind();
        $mail = self::getMailerMessage(0);
        self::assertEmailHeaderSame($mail, 'Subject', 'Fin de contrat dans 3 jours : Hélène A.');
    }

    public function testOneEmailPerAccountAndDryRunSendsNothing(): void
    {
        $this->createUser();
        $this->createUser('autre@exemple.fr');
        $this->loginAs();
        [, $a] = $this->cabinet('Les Tilleuls', ['Hélène A.']);
        $this->api('PUT', '/api/nurses/'.$a['Hélène A.'].'/contract', ['end' => '2026-11-17']);
        $this->loginAs('autre@exemple.fr');
        [, $b] = $this->cabinet('Saint-Roch', ['Anne G.']);
        $this->api('PUT', '/api/nurses/'.$b['Anne G.'].'/contract', ['end' => '2026-11-16']);

        $t = $this->remind(['--dry-run' => true]);
        self::assertStringContainsString('[essai] infirmiere@exemple.fr : Fin de contrat dans 2 jours : Hélène A.', $t->getDisplay());
        self::assertEmailCount(0);

        $this->remind();
        self::assertEmailCount(2);
        $byTo = [];
        foreach ([self::getMailerMessage(0), self::getMailerMessage(1)] as $m) {
            $byTo[$m->getTo()[0]->getAddress()] = $m->getTextBody();
        }
        self::assertEqualsCanonicalizing(['infirmiere@exemple.fr', 'autre@exemple.fr'], array_keys($byTo));
        self::assertStringContainsString('Hélène A.', $byTo['infirmiere@exemple.fr']);
        self::assertStringNotContainsString('Anne', $byTo['infirmiere@exemple.fr'], 'Chaque compte ne reçoit que ses contrats');
        self::assertStringNotContainsString('Hélène', $byTo['autre@exemple.fr']);
    }
}
