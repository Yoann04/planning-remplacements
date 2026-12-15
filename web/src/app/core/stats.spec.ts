import { describe, expect, it } from 'vitest';
import cases from '../../../../shared/regles-cas.json';
import { EMPTY_PLANNING } from './engine';
import { Planning } from './models';
import { computeStats } from './stats';

/** Compteurs calculés sur l'appareil = compteurs de l'API, sur les mêmes cas (voir RulesParityTest.php). */
describe('compteurs hors connexion identiques à ceux du serveur (shared/regles-cas.json)', () => {
  const p = { ...EMPTY_PLANNING, ...cases.planning, nurses: cases.planning.nurses.map(n => ({ ...n, contractEnd: null })) } as Planning;
  for (const c of cases.cas) {
    it(c.nom, () => {
      const s = computeStats(p, c.from, c.to, cases.today);
      expect({ days: s.days, rests: s.rests, cabinets: s.cabinets, months: s.months }).toEqual(c.attendu);
    });
  }
});
