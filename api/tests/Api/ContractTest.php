<?php

namespace App\Tests\Api;

use App\Tests\ApiTestCase;

/** Fin de contrat d'une infirmière (05/12) : saisie, retrait, annulation, cloisonnement. */
final class ContractTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser();
        $this->createUser('autre@exemple.fr');
        $this->loginAs();
    }

    private function contractOf(array $planning, string $nurseId): ?string
    {
        return array_column($planning['nurses'], 'contractEnd', 'id')[$nurseId];
    }

    public function testSetChangeClearAndUndo(): void
    {
        [, $n] = $this->cabinet('Les Tilleuls', ['Hélène A.', 'Isabelle R.']);
        $id = $n['Hélène A.'];
        self::assertNull($this->contractOf($this->api('GET', '/api/planning'), $id), 'Aucune date par défaut');

        $r = $this->api('PUT', "/api/nurses/$id/contract", ['end' => '2026-12-09']);
        self::assertResponseIsSuccessful();
        self::assertSame('2026-12-09', $this->contractOf($r['planning'], $id));
        self::assertNull($this->contractOf($r['planning'], $n['Isabelle R.']), 'Les autres infirmières ne bougent pas');

        $r = $this->api('PUT', "/api/nurses/$id/contract", ['end' => '2027-03-31']);
        $r = $this->api('POST', '/api/undo/'.$r['undoId']);
        self::assertSame('2026-12-09', $this->contractOf($r['planning'], $id), "L'annulation remet la date précédente");

        $r = $this->api('PUT', "/api/nurses/$id/contract", ['end' => null]);
        self::assertNull($this->contractOf($r['planning'], $id));
        $r = $this->api('POST', '/api/undo/'.$r['undoId']);
        self::assertSame('2026-12-09', $this->contractOf($r['planning'], $id));
    }

    public function testEditingTheCabinetKeepsTheContractDate(): void
    {
        [$cab, $n] = $this->cabinet('Les Tilleuls', ['Hélène A.']);
        $this->api('PUT', '/api/nurses/'.$n['Hélène A.'].'/contract', ['end' => '2026-12-09']);
        $r = $this->api('PUT', "/api/cabinets/$cab", ['name' => 'Les Tilleuls', 'color' => '#3B82F6', 'nurses' => [['id' => $n['Hélène A.'], 'name' => 'Hélène Martin']]]);
        self::assertSame('2026-12-09', $this->contractOf($r['planning'], $n['Hélène A.']), 'Renommer une infirmière garde sa date');

        // Supprimer le cabinet puis annuler : la date revient avec l'infirmière.
        $r = $this->api('DELETE', "/api/cabinets/$cab");
        $r = $this->api('POST', '/api/undo/'.$r['undoId']);
        self::assertSame('2026-12-09', $this->contractOf($r['planning'], $n['Hélène A.']));
    }

    public function testValidationAndIsolation(): void
    {
        [, $n] = $this->cabinet('Les Tilleuls', ['Hélène A.']);
        $id = $n['Hélène A.'];
        $r = $this->api('PUT', "/api/nurses/$id/contract", ['end' => '2026-02-30']);
        self::assertSame(422, $this->httpStatus());
        self::assertSame('Date invalide.', $r['error']);

        $this->loginAs('autre@exemple.fr');
        $this->api('PUT', "/api/nurses/$id/contract", ['end' => '2026-12-09']);
        self::assertSame(404, $this->httpStatus());
        $this->loginAs();
        self::assertNull($this->contractOf($this->api('GET', '/api/planning'), $id));
    }
}
