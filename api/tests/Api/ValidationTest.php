<?php

namespace App\Tests\Api;

use App\Tests\ApiTestCase;

/**
 * Validation des données (15/12/2026) : types, longueurs, formats, plages de dates, choix stricts, et aucune confiance
 * dans les champs envoyés par l'appareil (propriétaire, identifiants, statut) : le serveur les impose.
 */
final class ValidationTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser();
        $this->createUser('autre@exemple.fr');
        $this->loginAs();
    }

    private function error(string $method, string $uri, array $body): string
    {
        $r = $this->api($method, $uri, $body);
        self::assertSame(422, $this->httpStatus(), "$method $uri ".json_encode($body).' → '.json_encode($r));

        return $r['error'];
    }

    public function testDatesMustBeRealAndInARangeThatMakesSense(): void
    {
        [$cab] = $this->cabinet('Les Tilleuls');
        [$withNurse, $n] = $this->cabinet('Pont', ['Anne']);
        self::assertSame('Date invalide.', $this->error('POST', '/api/days', ['dates' => ['2026-02-30'], 'cabinetId' => $cab, 'slot' => 'full']));
        self::assertSame('Date invalide.', $this->error('POST', '/api/days', ['dates' => ['20/11/2026'], 'cabinetId' => $cab, 'slot' => 'full']));
        foreach (['1999-12-31', '2101-01-01'] as $far) {
            self::assertSame('Date hors de la plage acceptée (2000 à 2100).', $this->error('POST', '/api/days', ['dates' => [$far], 'cabinetId' => $cab, 'slot' => 'full']));
            self::assertSame('Date hors de la plage acceptée (2000 à 2100).', $this->error('POST', '/api/rests', ['dates' => [$far], 'slot' => 'full']));
            self::assertSame('Date hors de la plage acceptée (2000 à 2100).', $this->error('POST', '/api/events', ['dates' => [$far], 'slot' => 'full']));
            self::assertSame('Date hors de la plage acceptée (2000 à 2100).', $this->error('PUT', "/api/rests/$far", ['slot' => 'full']));
            self::assertSame('Date hors de la plage acceptée (2000 à 2100).', $this->error('POST', '/api/notes', ['scope' => 'day', 'date' => $far, 'text' => 'x']));
            self::assertSame('Date hors de la plage acceptée (2000 à 2100).', $this->error('PUT', "/api/nurses/{$n['Anne']}/contract", ['end' => $far]));
        }
        self::assertSame("Trop de jours d'un coup (400 au maximum).", $this->error('POST', '/api/rests', ['dates' => array_map(fn ($i) => date('Y-m-d', strtotime("2027-01-01 +$i days")), range(0, 400)), 'slot' => 'full']));
    }

    public function testLengthsFormatsAndStrictChoices(): void
    {
        [$cab] = $this->cabinet('Les Tilleuls');
        self::assertSame('Nom trop long (80 caractères au maximum).', $this->error('POST', '/api/cabinets', ['name' => str_repeat('a', 81), 'color' => '#000000']));
        self::assertSame('Donnez un nom au cabinet.', $this->error('POST', '/api/cabinets', ['name' => '   ', 'color' => '#000000']));
        self::assertSame('Les initiales doivent faire 1 à 3 lettres.', $this->error('POST', '/api/cabinets', ['name' => 'X', 'code' => 'AB1', 'color' => '#000000']));
        self::assertSame('Couleur invalide.', $this->error('POST', '/api/cabinets', ['name' => 'X', 'color' => 'red']));
        self::assertSame('Couleur invalide.', $this->error('POST', '/api/cabinets', ['name' => 'X', 'color' => '#00000g']));
        self::assertSame('Pense-bête trop long (500 caractères au maximum).', $this->error('POST', '/api/notes', ['scope' => 'day', 'date' => '2026-11-20', 'text' => str_repeat('é', 501)]));
        self::assertSame('Rattachement invalide.', $this->error('POST', '/api/notes', ['scope' => 'patient', 'text' => 'x']));
        self::assertSame('Durée invalide.', $this->error('POST', '/api/days', ['dates' => ['2026-11-20'], 'cabinetId' => $cab, 'slot' => 'FULL']));
        self::assertSame('Zone invalide.', $this->error('PATCH', '/api/me', ['zone' => 'D']));
        self::assertSame('Cabinet inconnu.', $this->error('POST', '/api/days', ['dates' => ['2026-11-20'], 'cabinetId' => "1' OR '1'='1", 'slot' => 'full']));
        // Mauvais type : refusé proprement, jamais une erreur 500.
        $this->api('POST', '/api/days', ['dates' => '2026-11-20', 'cabinetId' => $cab, 'slot' => 'full']);
        self::assertContains($this->httpStatus(), [400, 422]);
        $this->client->request('POST', '/api/days', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => $this->client->getServerParameter('HTTP_AUTHORIZATION', '')], content: '{pas du json');
        self::assertLessThan(500, $this->client->getResponse()->getStatusCode());
    }

    public function testTheServerImposesOwnerAndIdentifiers(): void
    {
        $other = static::getContainer()->get(\App\Repository\UserRepository::class)->findOneBy(['email' => 'autre@exemple.fr']);
        // Champs inventés (propriétaire, identifiant, statut) : ignorés.
        $r = $this->api('POST', '/api/cabinets', ['name' => 'Les Tilleuls', 'color' => '#3B82F6', 'owner' => $other->getId()->toRfc4122(), 'ownerId' => $other->getId()->toRfc4122(), 'id' => '01900000-0000-7000-8000-000000000999', 'active' => false]);
        self::assertSame(201, $this->httpStatus());
        self::assertNotSame('01900000-0000-7000-8000-000000000999', $r['cabinetId'], 'Identifiant choisi par le serveur');
        self::assertTrue($r['planning']['cabinets'][0]['active'], 'Statut non modifiable par ce champ');
        $this->loginAs('autre@exemple.fr');
        self::assertSame([], $this->api('GET', '/api/planning')['cabinets'], "Rien chez l'autre compte");
    }

    public function testTextIsStoredAsTextNeverInterpreted(): void
    {
        $html = '<img src=x onerror=alert(1)> & <script>alert("x")</script>';
        $r = $this->api('POST', '/api/notes', ['scope' => 'day', 'date' => '2026-11-20', 'text' => $html]);
        self::assertSame($html, $r['planning']['notes'][0]['text'], "Rendu tel quel (l'application l'affiche comme du texte, jamais comme du HTML)");
        self::assertStringStartsWith('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
    }
}
