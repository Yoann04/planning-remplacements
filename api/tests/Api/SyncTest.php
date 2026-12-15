<?php

namespace App\Tests\Api;

use App\Tests\ApiTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Mode hors connexion : POST /api/sync (modifications faites sur l'appareil) et GET /api/sync/changes.
 * Aujourd'hui = 15/11/2026 10:00 (voir ApiTestCase).
 */
final class SyncTest extends ApiTestCase
{
    private const AT = '2026-11-15T09:00:00.000+01:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser();
        $this->createUser('autre@exemple.fr');
        $this->loginAs();
    }

    private static function id(): string
    {
        return Uuid::v7()->toRfc4122();
    }

    private static function op(string $type, string $action, ?string $id, ?array $data = null, string $at = self::AT, ?string $opId = null): array
    {
        return ['opId' => $opId ?? self::id(), 'at' => $at, 'type' => $type, 'action' => $action, 'id' => $id, 'data' => $data];
    }

    /** Envoie des opérations ; renvoie les statuts (ou « rejected: message »). */
    private function push(array ...$ops): array
    {
        $r = $this->api('POST', '/api/sync', ['ops' => $ops]);
        self::assertResponseIsSuccessful(json_encode($r));

        return array_map(static fn ($x) => 'rejected' === $x['status'] ? 'rejected: '.$x['error'] : $x['status'], $r['results']);
    }

    private function changes(int $since): array
    {
        $r = $this->api('GET', "/api/sync/changes?since=$since");
        self::assertResponseIsSuccessful();

        return $r;
    }

    /** Résumé des changements : ['cabinet:Tilleuls', 'workday:2026-11-20', 'rest:supprimé'] */
    private static function summary(array $changes): array
    {
        return array_map(static fn ($c) => $c['t'].':'.(null === $c['d'] ? 'supprimé' : ($c['d']['name'] ?? $c['d']['date'] ?? $c['d']['text'] ?? $c['d']['zone'] ?? '?')), $changes['changes']);
    }

    /** Un cabinet avec une infirmière, créés hors connexion. */
    private function cabinetOffline(string $name = 'Les Tilleuls'): array
    {
        $cab = self::id();
        $nurse = self::id();
        self::assertSame(['applied', 'applied'], $this->push(
            self::op('cabinet', 'put', $cab, ['name' => $name, 'code' => '', 'color' => '#3B82F6', 'active' => true]),
            self::op('nurse', 'put', $nurse, ['cabinetId' => $cab, 'name' => 'Hélène A.', 'contractEnd' => null]),
        ));

        return [$cab, $nurse];
    }

    private function day(string $id, string $cab, ?string $nurse, string $date = '2026-11-20', string $slot = 'full'): array
    {
        return ['date' => $date, 'cabinetId' => $cab, 'nurseId' => $nurse, 'slot' => $slot];
    }

    public function testCreatedOfflineWithTheDeviceIdentifiersAndVisibleEverywhere(): void
    {
        $start = $this->api('GET', '/api/planning')['rev'];
        [$cab, $nurse] = $this->cabinetOffline();
        $day = self::id();
        $note = self::id();
        self::assertSame(['applied', 'applied'], $this->push(
            self::op('workday', 'put', $day, $this->day($day, $cab, $nurse)),
            self::op('note', 'put', $note, ['scope' => 'cabinet', 'cabinetId' => $cab, 'text' => 'Clé chez la pharmacie']),
        ));

        $p = $this->api('GET', '/api/planning');
        self::assertSame($day, $p['days'][0]['id'], "L'identifiant créé sur l'appareil est gardé");
        self::assertSame('TI', $p['cabinets'][0]['code'], 'Initiales calculées comme sur les routes classiques');
        self::assertSame(['cabinet:Les Tilleuls', 'nurse:Hélène A.', 'workday:2026-11-20', 'note:Clé chez la pharmacie'], self::summary($this->changes($start)));
        self::assertSame($p['rev'], $this->changes($start)['rev']);
        self::assertSame([], $this->changes($p['rev'])['changes'], 'Rien de neuf depuis');
    }

    public function testReplayingTheSameOperationChangesNothing(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $op = self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse));
        self::assertSame(['applied'], $this->push($op));
        $rev = $this->api('GET', '/api/planning')['rev'];
        // Réseau coupé pendant la réponse : l'appareil renvoie la même opération.
        self::assertSame(['already'], $this->push($op));
        self::assertCount(1, $this->api('GET', '/api/planning')['days']);
        self::assertSame([], $this->changes($rev)['changes']);
    }

    public function testTheLatestModificationWins(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $day = self::id();
        $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse), '2026-11-15T09:00:00.000+01:00'));
        // Appareil B (en ligne) passe le jour en matin à 9 h 30 ; appareil A (hors ligne) l'avait passé en après-midi à 9 h 10.
        self::assertSame(['applied'], $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse, slot: 'am'), '2026-11-15T09:30:00.000+01:00')));
        self::assertSame(['superseded'], $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse, slot: 'pm'), '2026-11-15T09:10:00.000+01:00')));
        self::assertSame('am', $this->api('GET', '/api/planning')['days'][0]['slot']);
        // Suppression plus ancienne que la dernière modification : ignorée aussi.
        self::assertSame(['superseded'], $this->push(self::op('workday', 'delete', $day, null, '2026-11-15T09:20:00.000+01:00')));
        self::assertCount(1, $this->api('GET', '/api/planning')['days']);
    }

    public function testDeletionsLeaveATraceAndAComebackErasesIt(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $day = self::id();
        $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse)));
        $rev = $this->api('GET', '/api/planning')['rev'];

        self::assertSame(['applied'], $this->push(self::op('workday', 'delete', $day, null, '2026-11-15T09:05:00.000+01:00')));
        self::assertSame(['workday:supprimé'], self::summary($this->changes($rev)));
        self::assertSame(['applied'], $this->push(self::op('workday', 'delete', $day, null, '2026-11-15T09:06:00.000+01:00')), 'Supprimer deux fois : sans effet');

        // Une modification faite AVANT la suppression (autre appareil) ne fait pas revenir le jour…
        self::assertSame(['superseded'], $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse, slot: 'am'), '2026-11-15T09:01:00.000+01:00')));
        self::assertSame([], $this->api('GET', '/api/planning')['days']);
        // … mais « Annuler » (plus tard) le fait revenir avec le même identifiant, et la trace disparaît.
        self::assertSame(['applied'], $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse), '2026-11-15T09:07:00.000+01:00')));
        self::assertSame($day, $this->api('GET', '/api/planning')['days'][0]['id']);
        self::assertSame(['workday:2026-11-20'], self::summary($this->changes($rev)));
    }

    public function testDeletingACabinetOfflineRemovesEverythingThatDependsOnIt(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $day = self::id();
        $this->push(
            self::op('workday', 'put', $day, $this->day($day, $cab, $nurse)),
            self::op('note', 'put', self::id(), ['scope' => 'nurse', 'nurseId' => $nurse, 'text' => 'Préfère les tournées du matin']),
        );
        $rev = $this->api('GET', '/api/planning')['rev'];
        self::assertSame(['applied'], $this->push(self::op('cabinet', 'delete', $cab, null, '2026-11-15T09:30:00.000+01:00')));
        $p = $this->api('GET', '/api/planning');
        self::assertSame([[], [], [], []], [$p['cabinets'], $p['nurses'], $p['days'], $p['notes']]);
        $gone = self::summary($this->changes($rev));
        sort($gone);
        self::assertSame(['cabinet:supprimé', 'note:supprimé', 'nurse:supprimé', 'workday:supprimé'], $gone);
    }

    public function testDeletingANurseKeepsHerDaysWithoutNurse(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $day = self::id();
        $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse)));
        self::assertSame(['applied'], $this->push(self::op('nurse', 'delete', $nurse, null, '2026-11-15T09:30:00.000+01:00')));
        self::assertNull($this->api('GET', '/api/planning')['days'][0]['nurseId']);
    }

    public function testBusinessRulesAreCheckedAgainAndRefusalsExplained(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $this->push(self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse, '2026-11-20', 'am')));

        self::assertSame(
            [
                'rejected: Ce jour a déjà un cabinet sur cette période.',
                'applied',
                "rejected: Choisissez l'infirmière remplacée.",
                'rejected: Durée invalide.',
                'rejected: Date invalide.',
                'rejected: Date invalide.',
                'rejected: Couleur invalide.',
                'rejected: Texte trop long (500 caractères au maximum).',
                'rejected: Modification illisible.',
            ],
            $this->push(
                self::op('rest', 'put', self::id(), ['date' => '2026-11-20', 'slot' => 'am']),
                self::op('rest', 'put', self::id(), ['date' => '2026-11-20', 'slot' => 'pm']), // l'autre moitié : possible
                self::op('workday', 'put', self::id(), $this->day('', $cab, null, '2026-11-21')),
                self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse, '2026-11-21', 'soir')),
                self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse, '2026-02-30')),
                self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse, '1999-12-31')),
                self::op('cabinet', 'put', self::id(), ['name' => 'X', 'color' => 'rouge']),
                self::op('note', 'put', self::id(), ['scope' => 'day', 'date' => '2026-11-20', 'text' => str_repeat('a', 501)]),
                ['opId' => self::id(), 'at' => 'hier', 'type' => 'rest', 'action' => 'put', 'id' => self::id(), 'data' => []],
            ),
        );

        // Cabinet passé en veille sur un autre appareil : le jour ajouté hors connexion est refusé (pas jeté).
        $this->push(self::op('cabinet', 'put', $cab, ['name' => 'Les Tilleuls', 'code' => 'LT', 'color' => '#3B82F6', 'active' => false], '2026-11-15T09:40:00.000+01:00'));
        self::assertSame(['rejected: Ce cabinet est en veille : réactivez-le dans sa fiche pour y ajouter des jours.'],
            $this->push(self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse, '2026-11-25'))));
        // Un refus n'est pas mémorisé : « Réessayer » après réactivation fonctionne avec la même opération.
        $retry = self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse, '2026-11-26'));
        self::assertStringStartsWith('rejected', $this->push($retry)[0]);
        $this->push(self::op('cabinet', 'put', $cab, ['name' => 'Les Tilleuls', 'code' => 'LT', 'color' => '#3B82F6', 'active' => true], '2026-11-15T09:50:00.000+01:00'));
        self::assertSame(['applied'], $this->push($retry));
    }

    public function testAddingADayRemovesTheClashingRestAndSameDayTwiceIsADuplicate(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $this->push(self::op('rest', 'put', self::id(), ['date' => '2026-11-22', 'slot' => 'full']));
        self::assertSame(['applied', 'duplicate'], $this->push(
            self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse, '2026-11-22', 'am')),
            self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse, '2026-11-22', 'am')), // même jour ajouté sur l'autre appareil
        ));
        $p = $this->api('GET', '/api/planning');
        self::assertSame(['Les Tilleuls/am'], $this->dayState($p, '2026-11-22'));
    }

    public function testOneRestPerDayTheNewestWins(): void
    {
        $a = self::id();
        $b = self::id();
        $this->push(self::op('rest', 'put', $a, ['date' => '2026-11-23', 'slot' => 'am'], '2026-11-15T09:00:00.000+01:00'));
        self::assertSame(['applied'], $this->push(self::op('rest', 'put', $b, ['date' => '2026-11-23', 'slot' => 'full'], '2026-11-15T09:10:00.000+01:00')));
        self::assertSame(['superseded'], $this->push(self::op('rest', 'put', $a, ['date' => '2026-11-23', 'slot' => 'pm'], '2026-11-15T09:05:00.000+01:00')));
        $p = $this->api('GET', '/api/planning');
        self::assertSame([['id' => $b, 'date' => '2026-11-23', 'slot' => 'full']], $p['rests']);
    }

    public function testSettingsAndOldRoutesShowUpInTheChanges(): void
    {
        $rev = $this->api('GET', '/api/planning')['rev'];
        self::assertSame(['applied'], $this->push(self::op('settings', 'put', null, ['zone' => 'C'])));
        $this->cabinet('Pont'); // route classique (ancienne version de l'application)
        self::assertSame(['settings:C', 'cabinet:Pont'], self::summary($this->changes($rev)));
        self::assertSame('C', $this->api('GET', '/api/planning')['user']['zone']);
    }

    public function testDeviceClockInTheFutureIsBroughtBackToServerTime(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $day = self::id();
        // Horloge de l'appareil en avance d'un an : sa modification ne doit pas « gagner » pour toujours.
        $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse), '2027-11-15T09:00:00.000+01:00'));
        self::assertSame(['applied'], $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse, slot: 'pm'), '2026-11-15T10:00:00.000+01:00')));
    }

    public function testChangesComeByPagesInOrder(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $ops = [];
        for ($i = 1; $i <= 30; ++$i) {
            $ops[] = self::op('workday', 'put', self::id(), $this->day('', $cab, $nurse, sprintf('2026-12-%02d', $i)));
        }
        $this->push(...$ops);
        $seen = [];
        $since = 0;
        $sync = static::getContainer()->get(\App\Sync\SyncService::class);
        $user = static::getContainer()->get(\App\Repository\UserRepository::class)->findOneBy(['email' => 'infirmiere@exemple.fr']);
        do {
            $page = $sync->changes($user, $since, 7);
            self::assertLessThanOrEqual(7, \count($page['changes']));
            array_push($seen, ...array_column($page['changes'], 'id'));
            $since = $page['rev'];
        } while ($page['more']);
        self::assertCount(32, array_unique($seen), '1 cabinet + 1 infirmière + 30 jours, sans doublon ni oubli');
    }

    public function testOldTracesArePurgedAndALateDeviceReloadsEverything(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $day = self::id();
        $this->push(self::op('workday', 'put', $day, $this->day($day, $cab, $nurse)));
        $before = $this->api('GET', '/api/planning')['rev'];
        $this->push(self::op('workday', 'delete', $day, null, '2026-11-15T09:30:00.000+01:00'));

        static::mockTime('2027-06-01 10:00:00 Europe/Paris'); // plus de 180 jours après
        $this->loginAs();
        $this->push(self::op('settings', 'put', null, ['zone' => 'B'], '2027-06-01T09:00:00.000+02:00'));
        self::assertSame(['reset' => true], $this->changes($before), 'La trace de suppression a été purgée : tout recharger');
    }

    public function testIsolationBetweenAccounts(): void
    {
        [$cab, $nurse] = $this->cabinetOffline();
        $day = self::id();
        $note = self::id();
        $this->push(
            self::op('workday', 'put', $day, $this->day($day, $cab, $nurse)),
            self::op('note', 'put', $note, ['scope' => 'cabinet', 'cabinetId' => $cab, 'text' => 'Privé']),
        );
        $mine = $this->api('GET', '/api/planning');

        $this->loginAs('autre@exemple.fr');
        $other = $this->api('GET', '/api/planning');
        self::assertSame([], $this->changes(0)['changes'], "Aucun changement de l'autre compte");
        self::assertSame(
            [
                'rejected: Identifiant déjà utilisé.', // écraser un jour de l'autre compte
                'rejected: Identifiant déjà utilisé.', // le supprimer
                'rejected: Identifiant déjà utilisé.', // modifier son pense-bête
                'rejected: Cabinet introuvable.',      // ajouter un jour dans son cabinet
                'rejected: Cabinet introuvable.',      // y rattacher un pense-bête
                'rejected: Infirmière introuvable.',   // pense-bête sur son infirmière
                'rejected: Identifiant déjà utilisé.', // créer un cabinet avec l'identifiant du sien
            ],
            $this->push(
                self::op('workday', 'put', $day, $this->day($day, $cab, $nurse, slot: 'am'), '2026-11-15T09:59:00.000+01:00'),
                self::op('workday', 'delete', $day, null, '2026-11-15T09:59:00.000+01:00'),
                self::op('note', 'put', $note, ['scope' => 'cabinet', 'cabinetId' => $cab, 'text' => 'Intrus'], '2026-11-15T09:59:00.000+01:00'),
                self::op('workday', 'put', self::id(), $this->day('', $cab, null)),
                self::op('note', 'put', self::id(), ['scope' => 'cabinet', 'cabinetId' => $cab, 'text' => 'Intrus']),
                self::op('note', 'put', self::id(), ['scope' => 'nurse', 'nurseId' => $nurse, 'text' => 'Intrus']),
                self::op('cabinet', 'put', $cab, ['name' => 'Volé', 'color' => '#3B82F6']),
            ),
        );
        // Rejouer l'opId d'un autre compte : refusé, sans rien révéler.
        $this->loginAs();
        $op = self::op('event', 'put', self::id(), ['date' => '2026-11-24', 'slot' => 'full', 'label' => '']);
        $this->push($op);
        $this->loginAs('autre@exemple.fr');
        self::assertSame(['rejected: Modification illisible.'], $this->push($op));
        self::assertEquals($other, $this->api('GET', '/api/planning'));

        $this->loginAs();
        $after = $this->api('GET', '/api/planning');
        unset($mine['rev'], $after['rev'], $after['events']);
        unset($mine['events']);
        self::assertEquals($mine, $after, "Rien n'a changé pour la première");
    }

    public function testInvalidRequests(): void
    {
        $this->api('POST', '/api/sync', ['ops' => 'non']);
        self::assertSame(400, $this->httpStatus());
        $this->api('POST', '/api/sync', ['ops' => array_fill(0, 201, [])]);
        self::assertSame(413, $this->httpStatus());
        $this->api('GET', '/api/sync/changes?since=-1');
        self::assertSame(400, $this->httpStatus());
    }
}
