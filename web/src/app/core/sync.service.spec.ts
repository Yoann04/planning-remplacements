import { HttpErrorResponse } from '@angular/common/http';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiService } from './api.service';
import { AuthService } from './auth.service';
import { Change, EMPTY_PLANNING, EntityType, WireOp, addDays, applyOp, deleteDay, setRests, updateDay } from './engine';
import { Planning } from './models';
import { SyncService } from './sync.service';

const KEYS: Record<EntityType, keyof Planning> = { cabinet: 'cabinets', nurse: 'nurses', workday: 'days', rest: 'rests', note: 'notes', event: 'events' };
const net = () => new HttpErrorResponse({ status: 0 });

/**
 * Faux serveur, avec le comportement de l'API sur ce qui compte ici : opérations déjà reçues (idempotence),
 * « la dernière modification gagne », refus d'une règle, changements numérotés, et coupures réseau
 * avant ou après le traitement (réponse perdue).
 */
class FakeServer {
  state: Planning = {
    ...EMPTY_PLANNING, user: { email: 'infirmiere@exemple.fr', zone: 'A' },
    cabinets: [{ id: 'c1', name: 'Les Tilleuls', code: 'TI', color: '#3B82F6', active: true }],
    nurses: [{ id: 'n1', cabinetId: 'c1', name: 'Hélène A.', contractEnd: null }],
  };
  rev = 0;
  log: (Change & { rev: number })[] = [];
  seen = new Set<string>();
  touched = new Map<string, string>();
  pushes = 0;
  /** Coupure réseau au prochain envoi : avant traitement, ou après (le serveur a tout appliqué, la réponse est perdue). */
  cut: 'before' | 'after' | null = null;
  offline = false;
  unauthorized = false;
  rule: ((op: WireOp) => string | null) | null = null;

  api = {
    planning: () => this.call(() => ({ ...structuredClone(this.state), rev: this.rev })),
    holidays: () => this.call(() => []),
    push: (ops: WireOp[]) => this.call(() => {
      this.pushes++;
      if (this.cut === 'before') { this.cut = null; throw net(); }
      const results = ops.map(op => this.apply(op));
      if (this.cut === 'after') { this.cut = null; throw net(); }
      return { results };
    }),
    changes: (since: number) => this.call(() => ({ rev: this.rev, more: false, changes: this.log.filter(c => c.rev > since).map(({ rev: _, ...c }) => c) })),
  };

  private async call<T>(f: () => T): Promise<T> {
    if (this.offline) throw net();
    if (this.unauthorized) throw new HttpErrorResponse({ status: 401 });
    return f();
  }

  private apply(op: WireOp): { opId: string; status: string; error?: string } {
    if (this.seen.has(op.opId)) return { opId: op.opId, status: 'already' };
    const msg = this.rule?.(op);
    if (msg) return { opId: op.opId, status: 'rejected', error: msg };
    const last = op.id ? this.touched.get(op.id) : undefined;
    this.seen.add(op.opId);
    if (last && last > op.at) return { opId: op.opId, status: 'superseded' };
    const before = this.state;
    this.state = applyOp(before, op);
    if (op.id) this.touched.set(op.id, op.at);
    for (const t of Object.keys(KEYS) as EntityType[]) {
      const b = new Map((before[KEYS[t]] as { id: string }[]).map(r => [r.id, JSON.stringify(r)]));
      const a = new Map((this.state[KEYS[t]] as { id: string }[]).map(r => [r.id, r]));
      for (const [id, r] of a) if (b.get(id) !== JSON.stringify(r)) this.log.push({ rev: ++this.rev, t, id, d: r as unknown as Record<string, unknown> });
      for (const id of b.keys()) if (!a.has(id)) this.log.push({ rev: ++this.rev, t, id, d: null });
    }
    if (op.type === 'settings') this.log.push({ rev: ++this.rev, t: 'settings', d: { zone: this.state.user.zone } });
    return { opId: op.opId, status: 'applied' };
  }
}

/** Stockage de l'appareil, en mémoire mais partagé entre deux « lancements » de l'application. */
class MemoryDb {
  data = new Map<string, unknown>();
  get = <T>(k: string) => Promise.resolve(structuredClone(this.data.get(k)) as T | undefined);
  set = (v: Record<string, unknown>) => { for (const [k, x] of Object.entries(v)) this.data.set(k, structuredClone(x)); return Promise.resolve(); };
  clear = () => { this.data.clear(); return Promise.resolve(); };
}

function device(server: FakeServer, db = new MemoryDb()) {
  const token = signal<string | null>('jeton');
  const ended = signal(false);
  TestBed.resetTestingModule();
  TestBed.configureTestingModule({
    providers: [
      { provide: ApiService, useValue: server.api },
      { provide: AuthService, useValue: { token, ended, ensure: () => Promise.resolve(!ended() && !!token()), expire: () => token.set(null) } },
    ],
  });
  const sync = TestBed.inject(SyncService);
  sync.db = db;
  return { sync, db, token, ended };
}

const days = (p: Planning) => p.days.map(d => `${d.date}/${d.slot}`).sort();

describe('mode hors connexion : file d’envoi et synchronisation', () => {
  let server: FakeServer;
  beforeEach(() => { vi.useFakeTimers(); server = new FakeServer(); });
  afterEach(() => vi.useRealTimers());

  it('sans réseau : on ajoute, modifie, supprime ; tout part au retour du réseau', async () => {
    const { sync } = device(server);
    await sync.start('infirmiere@exemple.fr');
    server.offline = true;
    await sync.perform(p => addDays(p, ['2026-12-01', '2026-12-02'], 'c1', 'n1', 'full'));
    const d2 = sync.view().days.find(d => d.date === '2026-12-02')!.id;
    await sync.perform(p => updateDay(p, d2, 'c1', 'n1', 'am'));
    await sync.perform(p => setRests(p, ['2026-12-03'], 'full', false));
    const r = sync.view().rests[0].id;
    await sync.perform(() => ({ drafts: [{ type: 'rest', action: 'delete', id: r }], result: {} }));
    await sync.sync();
    expect(sync.online()).toBe(false);
    expect(sync.pending()).toBe(4); // 4 modifications (5 opérations)
    expect(days(sync.view())).toEqual(['2026-12-01/full', '2026-12-02/am']);
    expect(server.state.days).toEqual([]);

    server.offline = false;
    await sync.sync();
    expect([sync.online(), sync.pending()]).toEqual([true, 0]);
    expect(days(server.state)).toEqual(['2026-12-01/full', '2026-12-02/am']);
    expect(days(sync.server())).toEqual(days(server.state));
    expect(sync.lastSync()).not.toBeNull();
  });

  it('réponse 504 du service worker (réseau absent) = hors connexion, pas une erreur', async () => {
    const { sync } = device(server);
    await sync.start('infirmiere@exemple.fr');
    server.api.changes = () => Promise.reject(new HttpErrorResponse({ status: 504 }));
    await sync.perform(p => addDays(p, ['2026-12-01'], 'c1', 'n1', 'full'));
    await sync.sync();
    expect(sync.online()).toBe(false);
    expect(sync.view().days).toHaveLength(1);
  });

  it('application relancée sans réseau : le planning et la file sont toujours là', async () => {
    const first = device(server);
    await first.sync.start('infirmiere@exemple.fr');
    server.offline = true;
    await first.sync.perform(p => addDays(p, ['2026-12-01'], 'c1', 'n1', 'full'));

    const again = device(server, first.db); // même appareil, nouvelle ouverture
    await again.sync.start('infirmiere@exemple.fr');
    expect(again.sync.ready()).toBe(true);
    expect(days(again.sync.view())).toEqual(['2026-12-01/full']);
    expect(again.sync.pending()).toBe(1);
    server.offline = false;
    await again.sync.sync();
    expect(days(server.state)).toEqual(['2026-12-01/full']);
  });

  it('coupure pendant l’envoi (réponse perdue) : renvoyées, les opérations ne sont pas appliquées deux fois', async () => {
    const { sync } = device(server);
    await sync.start('infirmiere@exemple.fr');
    server.cut = 'after';
    await sync.perform(p => addDays(p, ['2026-12-01'], 'c1', 'n1', 'full'));
    await sync.sync();
    expect(sync.pending()).toBe(1); // l'appareil ne sait pas que c'est arrivé
    await sync.sync();
    expect(server.pushes).toBe(2);
    expect(server.state.days).toHaveLength(1);
    expect(sync.pending()).toBe(0);
  });

  it('coupure avant l’envoi : rien n’est perdu, nouvel essai de plus en plus espacé', async () => {
    const { sync } = device(server);
    await sync.start('infirmiere@exemple.fr');
    server.cut = 'before';
    await sync.perform(p => addDays(p, ['2026-12-01'], 'c1', 'n1', 'full'));
    await sync.sync();
    expect(sync.pending()).toBe(1);
    await vi.advanceTimersByTimeAsync(7000); // premier nouvel essai automatique : vers 5 s
    expect(server.state.days).toHaveLength(1);
    expect(sync.pending()).toBe(0);
  });

  it('refus au retour du réseau : gardée « à revoir », puis corrigée ou abandonnée — jamais jetée en silence', async () => {
    const { sync } = device(server);
    await sync.start('infirmiere@exemple.fr');
    server.offline = true;
    await sync.perform(p => setRests(p, ['2026-12-05'], 'full', false));
    await sync.perform(p => addDays(p, ['2026-12-06'], 'c1', 'n1', 'full'));
    server.offline = false;
    server.rule = op => (op.type === 'rest' ? 'Ce jour a déjà un cabinet sur cette période.' : null);
    await sync.sync();
    expect(sync.rejected().map(o => [o.label, o.error])).toEqual([['Repos voulu (journée)', 'Ce jour a déjà un cabinet sur cette période.']]);
    expect(sync.view().rests).toEqual([]); // refusée : plus affichée comme enregistrée
    expect(days(server.state)).toEqual(['2026-12-06/full']); // l'autre modification est passée

    // « Réessayer » après correction ailleurs : passe.
    server.rule = null;
    await sync.retry(sync.rejected()[0].opId);
    await sync.sync();
    expect([sync.rejected().length, server.state.rests.length]).toEqual([0, 1]);

    // « Abandonner » : la modification disparaît.
    server.rule = () => 'Refusé.';
    await sync.perform(p => setRests(p, ['2026-12-10'], 'am', false));
    await sync.sync();
    await sync.abandon(sync.rejected()[0].opId);
    expect([sync.rejected().length, sync.pending(), sync.view().rests.length]).toEqual([0, 0, 1]);
  });

  it('« Annuler » hors connexion retire la modification ; une fois envoyée, envoie l’inverse', async () => {
    const { sync } = device(server);
    await sync.start('infirmiere@exemple.fr');
    server.offline = true;
    const a = await sync.perform(p => addDays(p, ['2026-12-01'], 'c1', 'n1', 'full'));
    expect(await sync.undo(a.actionId!)).toBe(true);
    expect([sync.pending(), sync.view().days.length]).toEqual([0, 0]);

    server.offline = false;
    const b = await sync.perform(p => addDays(p, ['2026-12-02'], 'c1', 'n1', 'full'));
    await sync.sync();
    expect(server.state.days).toHaveLength(1);
    await sync.undo(b.actionId!);
    expect(sync.view().days).toEqual([]);
    await sync.sync();
    expect(server.state.days).toEqual([]);
    expect(await sync.undo(b.actionId!)).toBe(false); // une seule fois
  });

  it('« Annuler » une suppression fait revenir la ligne avec le même identifiant', async () => {
    const { sync } = device(server);
    await sync.start('infirmiere@exemple.fr');
    await sync.perform(p => addDays(p, ['2026-12-01'], 'c1', 'n1', 'full'));
    await sync.sync();
    const id = server.state.days[0].id;
    const del = await sync.perform(p => deleteDay(p, id));
    await sync.sync();
    expect(server.state.days).toEqual([]);
    await sync.undo(del.actionId!);
    await sync.sync();
    expect(server.state.days.map(d => d.id)).toEqual([id]);
  });

  it('deux appareils modifient le même jour : la dernière modification gagne partout', async () => {
    vi.setSystemTime(new Date('2026-12-01T08:00:00Z'));
    const a = device(server);
    await a.sync.start('infirmiere@exemple.fr');
    await a.sync.perform(p => addDays(p, ['2026-12-01'], 'c1', 'n1', 'full'));
    await a.sync.sync();
    const id = server.state.days[0].id;
    const b = device(server); // l'autre appareil
    await b.sync.start('infirmiere@exemple.fr');

    vi.setSystemTime(new Date('2026-12-01T09:00:00Z'));
    await a.sync.perform(p => updateDay(p, id, 'c1', 'n1', 'am')); // A, hors ligne, à 9 h
    vi.setSystemTime(new Date('2026-12-01T09:30:00Z'));
    await b.sync.perform(p => updateDay(p, id, 'c1', 'n1', 'pm')); // B à 9 h 30
    await b.sync.sync();
    await a.sync.sync(); // A revient : sa modification, plus ancienne, est ignorée
    await b.sync.sync();
    expect(days(server.state)).toEqual(['2026-12-01/pm']);
    expect(days(a.sync.view())).toEqual(['2026-12-01/pm']);
    expect(days(b.sync.view())).toEqual(['2026-12-01/pm']);
  });

  it('session expirée : rien n’est effacé, la file attend la reconnexion', async () => {
    const { sync, token, ended } = device(server);
    await sync.start('infirmiere@exemple.fr');
    server.unauthorized = true;
    await sync.perform(p => addDays(p, ['2026-12-01'], 'c1', 'n1', 'full'));
    await sync.sync();
    token.set(null); ended.set(true); // ce que font l'intercepteur et AuthService quand le renouvellement est refusé
    expect([sync.pending(), sync.view().days.length, sync.ready()]).toEqual([1, 1, true]);
    await sync.sync();
    expect(server.pushes).toBe(0);
    server.unauthorized = false;
    token.set('nouveau jeton'); ended.set(false); // reconnexion
    await sync.sync();
    expect([sync.pending(), server.state.days.length]).toEqual([0, 1]);
  });

  it('première ouverture sans réseau : message clair, pas d’erreur technique', async () => {
    server.offline = true;
    const { sync } = device(server);
    await sync.start('infirmiere@exemple.fr');
    expect(sync.ready()).toBe(false);
    expect(sync.loadError()).toContain('la première ouverture a besoin d\'internet');
  });

  it('un autre compte sur le même appareil ne voit jamais les données du précédent', async () => {
    const first = device(server);
    await first.sync.start('infirmiere@exemple.fr');
    await first.sync.perform(p => addDays(p, ['2026-12-01'], 'c1', 'n1', 'full'));
    server.offline = true;
    const other = device(new FakeServer(), first.db);
    other.sync['api'] = { ...server.api, planning: () => Promise.reject(net()) } as never;
    await other.sync.start('autre@exemple.fr');
    expect([other.sync.ready(), other.sync.view().days.length]).toEqual([false, 0]);
    expect(first.db.data.has('queue')).toBe(false);
  });
});
