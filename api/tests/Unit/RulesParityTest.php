<?php

namespace App\Tests\Unit;

use App\Entity\Cabinet;
use App\Entity\Nurse;
use App\Entity\Rest;
use App\Entity\WorkDay;
use App\Enum\Slot;
use App\Service\StatsService;
use App\Tests\ApiTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Compteurs de l'API = compteurs calculés sur l'appareil (mode hors connexion), sur les mêmes cas :
 * shared/regles-cas.json, aussi vérifié par web/src/app/core/stats.spec.ts. Aujourd'hui = 15/11/2026.
 */
final class RulesParityTest extends ApiTestCase
{
    public function testSameCountersAsTheApplication(): void
    {
        $cases = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/shared/regles-cas.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('2026-11-15', $cases['today'], "Même « aujourd'hui » que ApiTestCase");
        $user = $this->createUser();
        $em = $this->em();
        $cabs = $nurses = [];
        foreach ($cases['planning']['cabinets'] as $c) {
            $cabs[$c['id']] = new Cabinet($user, $c['name'], $c['code'], $c['color'], Uuid::fromString($c['id']));
            $cabs[$c['id']]->setActive($c['active']);
            $em->persist($cabs[$c['id']]);
        }
        foreach ($cases['planning']['nurses'] as $n) {
            $em->persist($nurses[$n['id']] = new Nurse($cabs[$n['cabinetId']], $n['name'], Uuid::fromString($n['id'])));
        }
        foreach ($cases['planning']['days'] as $d) {
            $em->persist(new WorkDay(new \DateTimeImmutable($d['date']), $cabs[$d['cabinetId']], $d['nurseId'] ? $nurses[$d['nurseId']] : null, Slot::from($d['slot']), Uuid::fromString($d['id'])));
        }
        foreach ($cases['planning']['rests'] as $r) {
            $em->persist(new Rest($user, new \DateTimeImmutable($r['date']), Slot::from($r['slot']), Uuid::fromString($r['id'])));
        }
        $em->flush();

        $stats = static::getContainer()->get(StatsService::class);
        foreach ($cases['cas'] as $c) {
            $s = $stats->compute($user, new \DateTimeImmutable($c['from']), new \DateTimeImmutable($c['to']));
            self::assertEquals($c['attendu'], ['days' => $s['days'], 'rests' => $s['rests'], 'cabinets' => $s['cabinets'], 'months' => $s['months']], $c['nom']);
        }
    }
}
