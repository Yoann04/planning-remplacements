<?php

namespace App\Tests\Api;

use App\Doctrine\OwnerFilter;
use App\Entity\Cabinet;
use App\Repository\CabinetRepository;
use App\Repository\UserRepository;
use App\Tests\ApiTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Isolation entre comptes (priorité maximale) : pour CHAQUE route de l'API, le compte B essaie de lire, modifier ou
 * supprimer ce qui appartient au compte A. Le test échoue si une route de l'API n'est pas couverte ici.
 */
final class IsolationTest extends ApiTestCase
{
    /** Routes sans donnée d'un compte (publiques ou communes à tous), vérifiées ailleurs. */
    private const NOT_OWNED = [
        'GET /api/health' => 'public, aucune donnée de compte',
        'GET /api/holidays' => 'vacances scolaires, communes à tous',
        'POST /api/login' => 'AuthTest, SessionTest',
        'POST /api/auth/refresh' => 'cookie propre à l’appareil (SessionTest)',
        'POST /api/auth/logout' => 'cookie propre à l’appareil (SessionTest)',
        'POST /api/auth/session' => 'session du compte connecté (SessionTest)',
        'POST /api/auth/logout-all' => 'compte connecté seulement (SessionTest)',
        'POST /api/auth/invitation' => 'jeton d’invitation (AccountTest)',
        'POST /api/auth/signup' => 'jeton d’invitation (AccountTest)',
        'POST /api/auth/forgot' => 'même réponse pour tous (AccountTest)',
        'POST /api/auth/reset' => 'jeton à usage unique (AccountTest)',
        'POST /api/auth/verify' => 'jeton à usage unique (AccountTest)',
    ];

    /** @var array{cab: string, nurse: string, day: string, note: string, event: string, undo: string} */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser('a@exemple.fr');
        $this->createUser('b@exemple.fr');
        $this->loginAs('a@exemple.fr');
        [$cab, $n] = $this->cabinet('Cabinet de A', ['Infirmière de A']);
        $this->api('PUT', "/api/nurses/{$n['Infirmière de A']}/contract", ['end' => '2026-12-31']);
        $r = $this->api('POST', '/api/days', ['dates' => ['2026-11-20'], 'cabinetId' => $cab, 'nurseId' => $n['Infirmière de A'], 'slot' => 'full']);
        $day = $r['planning']['days'][0]['id'];
        $this->api('PUT', '/api/rests/2026-11-21', ['slot' => 'full']);
        $note = $this->api('POST', '/api/notes', ['scope' => 'cabinet', 'cabinetId' => $cab, 'text' => 'Secret de A'])['noteId'];
        $r = $this->api('POST', '/api/events', ['dates' => ['2026-11-22'], 'slot' => 'full', 'label' => 'RDV de A']);
        $this->a = ['cab' => $cab, 'nurse' => $n['Infirmière de A'], 'day' => $day, 'note' => $note, 'event' => $r['planning']['events'][0]['id'], 'undo' => $r['undoId']];
        $this->loginAs('b@exemple.fr');
    }

    /** Ce que le compte A voit de son planning (pour vérifier que rien n'a bougé). */
    private function planningOfA(): array
    {
        $this->loginAs('a@exemple.fr');
        $p = $this->api('GET', '/api/planning');
        unset($p['rev']);
        $this->loginAs('b@exemple.fr');

        return $p;
    }

    /** Une tentative par route : [statut attendu, appel]. */
    private function attempts(): array
    {
        $a = $this->a;

        return [
            'GET /api/planning' => fn () => $this->expectEmpty($this->api('GET', '/api/planning')),
            'GET /api/stats' => fn () => self::assertSame(0, $this->api('GET', '/api/stats')['days']['total']),
            'PATCH /api/me' => fn () => $this->expect(200, 'PATCH', '/api/me', ['zone' => 'C']), // sa propre zone seulement
            'GET /api/me' => fn () => self::assertSame('b@exemple.fr', $this->api('GET', '/api/me')['email']),
            'PUT /api/me/password' => fn () => $this->expect(422, 'PUT', '/api/me/password', ['current' => 'mauvais', 'password' => 'une phrase assez longue']),
            'PUT /api/me/email' => fn () => self::assertSame('Cette adresse ne peut pas être utilisée.', $this->api('PUT', '/api/me/email', ['current' => self::PASSWORD, 'email' => 'a@exemple.fr'])['error']),
            'GET /api/me/export' => fn () => self::assertSame([], $this->api('GET', '/api/me/export')['planning']['cabinets']),
            'DELETE /api/me' => fn () => $this->expect(422, 'DELETE', '/api/me', ['current' => 'mauvais']),
            'POST /api/cabinets' => fn () => $this->expect(201, 'POST', '/api/cabinets', ['name' => 'B', 'color' => '#000000', 'nurses' => [['id' => $a['nurse'], 'name' => 'Volée']], 'notes' => [['id' => $a['note'], 'text' => 'Volé']]]),
            'PUT /api/cabinets/{id}' => fn () => $this->expect(404, 'PUT', "/api/cabinets/{$a['cab']}", ['name' => 'Piraté', 'color' => '#000000']),
            'PUT /api/cabinets/{id}/active' => fn () => $this->expect(404, 'PUT', "/api/cabinets/{$a['cab']}/active", ['active' => false]),
            'DELETE /api/cabinets/{id}' => fn () => $this->expect(404, 'DELETE', "/api/cabinets/{$a['cab']}"),
            'POST /api/days' => fn () => $this->expect(404, 'POST', '/api/days', ['dates' => ['2026-11-25'], 'cabinetId' => $a['cab'], 'nurseId' => $a['nurse'], 'slot' => 'full']),
            'PUT /api/days/{id}' => fn () => $this->expect(404, 'PUT', "/api/days/{$a['day']}", ['cabinetId' => $a['cab'], 'nurseId' => $a['nurse'], 'slot' => 'am']),
            'DELETE /api/days/{id}' => fn () => $this->expect(404, 'DELETE', "/api/days/{$a['day']}"),
            'POST /api/rests' => fn () => $this->expect(200, 'POST', '/api/rests', ['dates' => ['2026-11-21'], 'slot' => 'full', 'toggle' => true]), // son repos à elle
            'PUT /api/rests/{date}' => fn () => $this->expect(200, 'PUT', '/api/rests/2026-11-21', ['slot' => 'am']),
            'DELETE /api/rests/{date}' => fn () => $this->expect(200, 'DELETE', '/api/rests/2026-11-21'),
            'POST /api/events' => fn () => $this->expect(201, 'POST', '/api/events', ['dates' => ['2026-11-22'], 'slot' => 'am', 'label' => '']),
            'PUT /api/events/{id}' => fn () => $this->expect(404, 'PUT', "/api/events/{$a['event']}", ['slot' => 'am', 'label' => 'Intrus']),
            'DELETE /api/events/{id}' => fn () => $this->expect(404, 'DELETE', "/api/events/{$a['event']}"),
            'POST /api/notes' => fn () => $this->expect(422, 'POST', '/api/notes', ['scope' => 'nurse', 'nurseId' => $a['nurse'], 'text' => 'Intrus']),
            'PUT /api/notes/{id}' => fn () => $this->expect(404, 'PUT', "/api/notes/{$a['note']}", ['text' => 'Intrus']),
            'DELETE /api/notes/{id}' => fn () => $this->expect(404, 'DELETE', "/api/notes/{$a['note']}"),
            'PUT /api/nurses/{id}/contract' => fn () => $this->expect(404, 'PUT', "/api/nurses/{$a['nurse']}/contract", ['end' => null]),
            'POST /api/undo/{id}' => fn () => $this->expect(404, 'POST', "/api/undo/{$a['undo']}"),
            'POST /api/sync' => fn () => self::assertSame('rejected', $this->api('POST', '/api/sync', ['ops' => [['opId' => '01936000-0000-7000-8000-000000000001', 'at' => '2026-11-15T09:59:00.000+01:00', 'type' => 'workday', 'action' => 'delete', 'id' => $a['day']]]])['results'][0]['status']),
            'GET /api/sync/changes' => function () use ($a) {
                $changes = $this->api('GET', '/api/sync/changes?since=0')['changes'];
                self::assertSame([], array_intersect(array_column($changes, 'id'), array_values($a)), 'Aucun identifiant de A');
                self::assertStringNotContainsString(' de A', json_encode($changes, \JSON_UNESCAPED_UNICODE));
            },
        ];
    }

    private function expect(int $status, string $method, string $uri, ?array $body = null): void
    {
        $r = $this->api($method, $uri, $body);
        self::assertSame($status, $this->httpStatus(), "$method $uri : ".json_encode($r));
        if (isset($r['planning'])) {
            $this->expectEmpty($r['planning']);
        }
    }

    /** Le compte B ne voit jamais rien de A. */
    private function expectEmpty(array $p): void
    {
        foreach (['cabinets', 'nurses', 'days', 'notes'] as $k) {
            foreach ($p[$k] as $row) {
                self::assertStringNotContainsString(' de A', json_encode($row, \JSON_UNESCAPED_UNICODE), "$k : donnée de A visible");
                self::assertNotContains($row['id'] ?? null, array_values($this->a), "$k : identifiant de A visible");
            }
        }
        self::assertNotContains('RDV de A', array_column($p['events'], 'label'));
    }

    public function testEveryRouteKeepsAccountsApart(): void
    {
        $before = $this->planningOfA();
        foreach ($this->attempts() as $route => $attempt) {
            $attempt();
        }
        self::assertEquals($before, $this->planningOfA(), "Rien n'a changé pour A");
    }

    public function testNoApiRouteIsForgotten(): void
    {
        $routes = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection() as $route) {
            if (str_starts_with($route->getPath(), '/api')) {
                foreach ($route->getMethods() ?: ['ANY'] as $m) {
                    $routes[] = "$m {$route->getPath()}";
                }
            }
        }
        $covered = [...array_keys($this->attempts()), ...array_keys(self::NOT_OWNED)];
        self::assertSame([], array_values(array_diff($routes, $covered)), "Route de l'API sans test d'isolation : l'ajouter à IsolationTest");
    }

    public function testTheCentralFilterHidesOtherAccountsEvenFromAnUnfilteredQuery(): void
    {
        $em = $this->em();
        $b = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'b@exemple.fr']);
        $em->persist(new Cabinet($b, 'Cabinet de B', 'B', '#000000'));
        $em->flush();
        $em->clear();
        $em->getFilters()->enable(OwnerFilter::NAME)->setParameter('owner', bin2hex($b->getId()->toBinary()));
        try {
            // findAll() n'a aucune condition de propriétaire : le filtre l'ajoute.
            self::assertSame(['Cabinet de B'], array_map(fn ($c) => $c->getName(), static::getContainer()->get(CabinetRepository::class)->findAll()));
        } finally {
            $em->getFilters()->disable(OwnerFilter::NAME);
        }
        self::assertCount(2, static::getContainer()->get(CabinetRepository::class)->findAll(), 'Sans filtre (commandes) : tout');
    }
}
