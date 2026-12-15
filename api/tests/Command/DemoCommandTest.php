<?php

namespace App\Tests\Command;

use App\Command\DemoResetCommand;
use App\Repository\UserRepository;
use App\Service\DemoSeeder;
use App\Service\Today;
use App\Tests\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Instance de démo : app:demo:seed et app:demo:reset. Aujourd'hui = 15/11/2026 (voir ApiTestCase) ;
 * .env.test met APP_DEMO=1 et un DEMO_PASSWORD de test.
 */
final class DemoCommandTest extends ApiTestCase
{
    private const DEMO = 'demo@planning.test';
    private const DEMO_PASSWORD = 'mot-de-passe-de-test-demo'; // valeur de .env.test, pas un vrai mot de passe

    private function runCommand(string $name): CommandTester
    {
        $tester = new CommandTester((new Application(static::$kernel))->find($name));
        $tester->execute([]);

        return $tester;
    }

    private function demoPlanning(): array
    {
        $r = $this->api('POST', '/api/login', ['email' => self::DEMO, 'password' => self::DEMO_PASSWORD]);
        self::assertResponseIsSuccessful('Le compte de démo se connecte avec DEMO_PASSWORD');
        $this->client->request('GET', '/api/planning', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$r['token']]);

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    public function testSeedCreatesRealisticFictitiousDataAroundToday(): void
    {
        $t = $this->runCommand('app:demo:seed');
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        self::assertStringContainsString('4 cabinets (dont 1 en veille)', $t->getDisplay());

        $p = $this->demoPlanning();
        self::assertCount(4, $p['cabinets']);
        self::assertSame(['Les Acacias'], array_column(array_filter($p['cabinets'], fn ($c) => !$c['active']), 'name'));
        self::assertCount(6, $p['nurses']);
        $dates = array_column($p['days'], 'date');
        self::assertSame('2026-08-03', min($dates), '3 mois passés');
        self::assertGreaterThanOrEqual('2027-02-01', max($dates), '3 mois à venir');
        $slots = array_count_values(array_column($p['days'], 'slot'));
        self::assertGreaterThan(50, $slots['full']);
        self::assertGreaterThan(5, $slots['am'] + $slots['pm'], 'Des demi-journées');
        $restSlots = array_count_values(array_column($p['rests'], 'slot'));
        self::assertGreaterThan(20, $restSlots['full']);
        self::assertGreaterThan(0, $restSlots['am'], 'Des demi-journées de repos');
        self::assertEqualsCanonicalizing(['cabinet', 'nurse', 'day'], array_values(array_unique(array_column($p['notes'], 'scope'))));
        self::assertCount(3, $p['events']);

        // Cohérent avec les règles : aucun repos sur une période occupée par un cabinet, le cabinet en veille sans jour à venir.
        $byDate = [];
        foreach ($p['days'] as $d) {
            $byDate[$d['date']][] = $d['slot'];
        }
        foreach ($p['rests'] as $r) {
            foreach ($byDate[$r['date']] ?? [] as $s) {
                self::assertTrue('full' !== $r['slot'] && 'full' !== $s && $s !== $r['slot'], 'Repos et cabinet se chevauchent le '.$r['date']);
            }
        }
        $ac = array_column($p['cabinets'], 'id', 'name')['Les Acacias'];
        self::assertNotEmpty(array_filter($p['days'], fn ($d) => $d['cabinetId'] === $ac), 'Historique des Acacias gardé');
        self::assertEmpty(array_filter($p['days'], fn ($d) => $d['cabinetId'] === $ac && $d['date'] > '2026-11-15'));
    }

    public function testSeedRefusesToRunTwiceAndResetRecreatesOnlyTheDemoAccount(): void
    {
        $this->createUser(); // vraie utilisatrice, même base
        $this->loginAs();
        [$cab] = $this->cabinet('Son cabinet');
        $this->api('POST', '/api/days', ['dates' => ['2026-11-20'], 'cabinetId' => $cab, 'slot' => 'full']);

        self::assertSame(0, $this->runCommand('app:demo:seed')->getStatusCode());
        $first = $this->demoPlanning();
        $t = $this->runCommand('app:demo:seed');
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('app:demo:reset', $t->getDisplay());

        // La démo est modifiée par un visiteur, puis remise à zéro.
        $id = $first['cabinets'][0]['id'];
        $this->em()->getConnection()->executeStatement('DELETE FROM work_day');
        self::assertSame(0, $this->runCommand('app:demo:reset')->getStatusCode());
        $again = $this->demoPlanning();
        // Un appareil resté ouvert sur l'ancienne démo recharge tout (sinon il garderait les anciennes lignes).
        $sync = static::getContainer()->get(\App\Sync\SyncService::class);
        $demo = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::DEMO]);
        self::assertSame(['reset' => true], $sync->changes($demo, $first['rev']));
        self::assertArrayHasKey('changes', $sync->changes($demo, $again['rev']));
        self::assertCount(\count($first['days']), $again['days']);
        self::assertNotContains($id, array_column($again['cabinets'], 'id'), 'Données recréées (nouveaux identifiants)');

        // Les données de l'autre compte : intactes (sauf le jour effacé à la main ci-dessus), et invisibles pour la démo.
        $this->loginAs();
        $mine = $this->api('GET', '/api/planning');
        self::assertSame(['Son cabinet'], array_column($mine['cabinets'], 'name'));
        self::assertSame([], $mine['events']);
    }

    public function testRefusedOutsideADemoInstance(): void
    {
        $c = static::getContainer();
        $command = new DemoResetCommand($c->get(DemoSeeder::class), $c->get(EntityManagerInterface::class), $c->get(UserRepository::class),
            $c->get(UserPasswordHasherInterface::class), $c->get(Today::class), false, self::DEMO, self::DEMO_PASSWORD);
        $app = new ConsoleApplication();
        $app->addCommand($command);
        $t = new CommandTester($app->find('app:demo:reset'));
        $t->execute([]);
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString("n'est pas une démo", $t->getDisplay());
        self::assertNull($c->get(UserRepository::class)->findOneBy(['email' => self::DEMO]), 'Rien créé');
    }

    public function testHealthSaysItIsADemo(): void
    {
        $r = $this->api('GET', '/api/health');
        self::assertSame(['status' => 'ok', 'demo' => true, 'accountEmails' => true, 'demoEmail' => 'demo@planning.test', 'demoPassword' => self::DEMO_PASSWORD], $r);

        // Les identifiants pré-remplis permettent bien de se connecter.
        $this->runCommand('app:demo:seed');
        $this->api('POST', '/api/login', ['email' => $r['demoEmail'], 'password' => $r['demoPassword']]);
        self::assertResponseIsSuccessful();
    }
}
