<?php

namespace App\Tests\Api;

use App\Tests\ApiTestCase;

/**
 * Compteurs « Mon activité ». Aujourd'hui est fixé au 15/11/2026 (voir ApiTestCase).
 * Règle du 07/12/2026 : journée entière ou demi-journée, chacune compte 1 (jamais de 0,5).
 */
final class StatsTest extends ApiTestCase
{
    public function testCountersForAMonth(): void
    {
        $this->createUser();
        $this->loginAs();
        [$ti, $n] = $this->cabinet('Les Tilleuls', ['Hélène A.', 'Isabelle R.']);
        [$po] = $this->cabinet('Pont');

        $this->api('POST', '/api/days', ['dates' => ['2026-11-02', '2026-11-03', '2026-11-15'], 'cabinetId' => $ti, 'nurseId' => $n['Hélène A.'], 'slot' => 'full']);
        $this->api('POST', '/api/days', ['dates' => ['2026-11-16', '2026-11-17'], 'cabinetId' => $ti, 'nurseId' => $n['Isabelle R.'], 'slot' => 'full']);
        $this->api('POST', '/api/days', ['dates' => ['2026-11-26'], 'cabinetId' => $po, 'slot' => 'pm']);
        $this->api('POST', '/api/days', ['dates' => ['2026-12-01'], 'cabinetId' => $po, 'slot' => 'full']); // hors période
        $this->api('POST', '/api/rests', ['dates' => ['2026-11-07', '2026-11-28'], 'slot' => 'full']);
        $this->api('PUT', '/api/rests/2026-11-26', ['slot' => 'am']);

        $s = $this->api('GET', '/api/stats?from=2026-11-01&to=2026-11-30');
        self::assertResponseIsSuccessful();
        self::assertSame('2026-11-15', $s['today']);
        // L'après-midi du 26/11 compte 1, comme une journée ; les nombres sont entiers (pas de 0,5 ni de décimales).
        self::assertSame(['total' => 6, 'done' => 3, 'todo' => 3], $s['days'], '15/11 compte comme fait (aujourd\'hui inclus)');
        self::assertSame(['done' => 1, 'todo' => 2], $s['rests'], 'Le repos du matin du 26/11 compte 1');
        self::assertSame(['total' => 5, 'done' => 3, 'todo' => 2, 'nurses' => [$n['Hélène A.'] => 3, $n['Isabelle R.'] => 2]], $s['cabinets'][$ti]);
        self::assertSame(['total' => 1, 'done' => 0, 'todo' => 1, 'nurses' => ['-' => 1]], $s['cabinets'][$po]);
        self::assertSame(['2026-11' => 6], $s['months']);

        $all = $this->api('GET', '/api/stats');
        self::assertSame(7, $all['days']['total']);
        self::assertSame(['2026-11' => 6, '2026-12' => 1], $all['months']);
    }

    public function testTwoHalfDaysInTwoCabinetsTheSameDayCountTwo(): void
    {
        $this->createUser();
        $this->loginAs();
        [$ti, $n] = $this->cabinet('Les Tilleuls', ['Hélène A.']);
        [$po] = $this->cabinet('Pont');
        $this->api('POST', '/api/days', ['dates' => ['2026-11-10'], 'cabinetId' => $ti, 'nurseId' => $n['Hélène A.'], 'slot' => 'am']);
        $this->api('POST', '/api/days', ['dates' => ['2026-11-10'], 'cabinetId' => $po, 'slot' => 'pm']);
        $this->api('POST', '/api/days', ['dates' => ['2026-11-20'], 'cabinetId' => $ti, 'nurseId' => $n['Hélène A.'], 'slot' => 'pm']);
        $this->api('PUT', '/api/rests/2026-11-20', ['slot' => 'am']);

        $s = $this->api('GET', '/api/stats?from=2026-11-01&to=2026-11-30');
        self::assertSame(['total' => 3, 'done' => 2, 'todo' => 1], $s['days'], '10/11 : matin + après-midi dans deux cabinets = 2');
        self::assertSame(['total' => 2, 'done' => 1, 'todo' => 1, 'nurses' => [$n['Hélène A.'] => 2]], $s['cabinets'][$ti], 'Filtre par infirmière : 1 par demi-journée');
        self::assertSame(['total' => 1, 'done' => 1, 'todo' => 0, 'nurses' => ['-' => 1]], $s['cabinets'][$po]);
        self::assertSame(['done' => 0, 'todo' => 1], $s['rests'], 'Repos du matin = 1');
    }

    public function testInvalidPeriod(): void
    {
        $this->createUser();
        $this->loginAs();
        $this->api('GET', '/api/stats?from=2026-12-01&to=2026-11-01');
        self::assertSame(422, $this->httpStatus());
    }
}
