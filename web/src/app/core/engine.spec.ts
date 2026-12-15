import { describe, expect, it } from 'vitest';
import { EMPTY_PLANNING, Outcome, QueuedOp, RuleError, addDays, applyChanges, applyOp, buildView, deleteCabinet, inverseOps, saveCabinet, setCabinetActive, setRests, updateDay } from './engine';
import { Planning } from './models';

/** Planning de départ : un cabinet avec une infirmière, un cabinet en veille, un repos et un pense-bête. */
function base(): Planning {
  return {
    ...EMPTY_PLANNING,
    cabinets: [
      { id: 'c1', name: 'Les Tilleuls', code: 'TI', color: '#3B82F6', active: true },
      { id: 'c2', name: 'Pont', code: 'PO', color: '#E5484D', active: false },
    ],
    nurses: [{ id: 'n1', cabinetId: 'c1', name: 'Hélène A.', contractEnd: null }],
    days: [{ id: 'd1', date: '2026-11-20', cabinetId: 'c1', nurseId: 'n1', slot: 'am' }],
    rests: [{ id: 'r1', date: '2026-11-21', slot: 'full' }],
    notes: [{ id: 'o1', scope: 'nurse', date: null, cabinetId: null, nurseId: 'n1', text: 'Clé' }],
    events: [],
  };
}

const apply = (p: Planning, o: Outcome) => o.drafts.reduce(applyOp, p);
const sortAll = (p: Planning) => JSON.parse(JSON.stringify(p, (_k, v) => (Array.isArray(v) ? [...v].sort((a, b) => String(a?.id).localeCompare(String(b?.id))) : v)));

describe('moteur hors connexion : mêmes règles que le serveur', () => {
  it('ajoute des jours, ignore les doublons et retire le repos qui chevauche', () => {
    const p = base();
    const o = addDays(p, ['2026-11-20', '2026-11-21', '2026-11-22'], 'c1', 'n1', 'am');
    expect(o.result).toEqual({ added: 2, duplicates: 1, restsRemoved: 1 });
    const next = apply(p, o);
    expect(next.rests).toEqual([]);
    expect(next.days.filter(d => d.date === '2026-11-21')).toHaveLength(1);
  });

  it('refuse comme le serveur : cabinet en veille, infirmière manquante ou étrangère', () => {
    const p = base();
    expect(() => addDays(p, ['2026-11-25'], 'c2', null, 'full')).toThrow(new RuleError('Ce cabinet est en veille : réactivez-le dans sa fiche pour y ajouter des jours.'));
    expect(() => addDays(p, ['2026-11-25'], 'c1', null, 'full')).toThrow("Choisissez l'infirmière remplacée.");
    expect(() => addDays(p, ['2026-11-25'], 'inconnu', null, 'full')).toThrow('Cabinet introuvable.');
    // Un jour déjà placé dans un cabinet en veille reste modifiable, mais on ne peut pas y déplacer un autre jour.
    expect(() => updateDay(p, 'd1', 'c2', null, 'full')).toThrow('veille');
  });

  it('repos sur plusieurs jours : ignore les jours occupés, et le mode ajout les retire si tous les ont déjà', () => {
    const p = base();
    expect(setRests(p, ['2026-11-20', '2026-11-23'], 'am', false).result).toEqual({ set: 1, removed: 0, skipped: 1 });
    expect(setRests(p, ['2026-11-21'], 'full', true).result).toEqual({ set: 0, removed: 1, skipped: 0 });
    // Un seul repos par jour : le repos existant est modifié (même identifiant).
    const o = setRests(p, ['2026-11-21'], 'pm', false);
    expect(apply(p, o).rests).toEqual([{ id: 'r1', date: '2026-11-21', slot: 'pm' }]);
  });

  it("supprimer un cabinet emporte ses infirmières, ses jours et leurs pense-bêtes ; supprimer une infirmière garde ses jours", () => {
    const p = base();
    const next = apply(p, deleteCabinet(p, 'c1'));
    expect([next.cabinets.map(c => c.id), next.nurses, next.days, next.notes]).toEqual([['c2'], [], [], []]);
    const sans = apply(p, saveCabinet(p, 'c1', { name: 'Les Tilleuls', code: 'TI', color: '#3B82F6', nurses: [], notes: [] }));
    expect(sans.days[0].nurseId).toBeNull();
    expect(sans.notes).toEqual([]);
  });

  it('crée un cabinet avec ses infirmières et ses pense-bêtes, initiales calculées comme sur le serveur', () => {
    const p = base();
    const o = saveCabinet(p, null, { name: 'Cabinet des Lilas', code: '', color: '#12a594', nurses: [{ name: ' Anne G. ' }], notes: [{ text: 'Code 1234' }] });
    const next = apply(p, o);
    const cab = next.cabinets.find(c => c.id === o.result['cabinetId'])!;
    expect(cab).toMatchObject({ name: 'Cabinet des Lilas', code: 'LI', color: '#12A594', active: true });
    expect(next.nurses.filter(n => n.cabinetId === cab.id).map(n => n.name)).toEqual(['Anne G.']);
    expect(() => saveCabinet(p, null, { name: ' ', code: '', color: '#123456', nurses: [], notes: [] })).toThrow('Donnez un nom au cabinet.');
  });

  it('mise en veille : jours encore prévus, rien à faire si déjà dans cet état', () => {
    const p = base();
    expect(setCabinetActive(p, 'c1', false, '2026-11-15').result).toEqual({ active: false, futureDays: 1 });
    expect(setCabinetActive(p, 'c2', false, '2026-11-15').drafts).toEqual([]);
  });

  it('« Annuler » remet exactement l’état d’avant, quelle que soit la modification', () => {
    const p = base();
    for (const o of [
      addDays(p, ['2026-11-21', '2026-11-22'], 'c1', 'n1', 'full'),
      deleteCabinet(p, 'c1'),
      saveCabinet(p, 'c1', { name: 'Tilleuls 2', code: 'T', color: '#000000', nurses: [], notes: [{ text: 'Nouveau' }] }),
      setRests(p, ['2026-11-21'], 'full', true),
      setCabinetActive(p, 'c2', true),
    ]) {
      const after = apply(p, o);
      const back = inverseOps(p, after).reduce(applyOp, after);
      expect(sortAll(back)).toEqual(sortAll(p));
    }
  });

  it('la vue = copie du serveur + modifications en attente (sans les refusées ni les inutiles)', () => {
    const p = base();
    const q = (status: QueuedOp['status'], id: string): QueuedOp => ({ opId: id, at: '', type: 'event', action: 'put', id, data: { date: '2026-11-24', slot: 'full', label: id }, actionId: 'a', status, label: '' });
    const v = buildView(p, [q('pending', 'e1'), q('sending', 'e2'), q('done', 'e3'), q('rejected', 'e4'), q('dropped', 'e5')]);
    expect(v.events.map(e => e.id)).toEqual(['e1', 'e2', 'e3']);
    expect(p.events).toEqual([]); // rien n'est modifié en place
  });

  it('applique les changements reçus du serveur (ajouts, modifications, suppressions, réglages)', () => {
    const p = base();
    const next = applyChanges(p, [
      { t: 'workday', id: 'd1', d: { id: 'd1', date: '2026-11-20', cabinetId: 'c1', nurseId: 'n1', slot: 'pm' } },
      { t: 'rest', id: 'r1', d: null },
      { t: 'settings', d: { zone: 'C' } },
    ], 42);
    expect([next.days[0].slot, next.rests, next.user.zone, next.rev]).toEqual(['pm', [], 'C', 42]);
  });
});
