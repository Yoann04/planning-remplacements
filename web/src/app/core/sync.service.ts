import { Injectable, computed, inject, signal } from '@angular/core';
import { environment } from '../../environments/environment';
import { ApiService } from './api.service';
import { unreachable } from './auth.interceptor';
import { AuthService } from './auth.service';
import { Change, Draft, EMPTY_PLANNING, Outcome, QueuedOp, WireOp, applyChanges, applyOp, buildView, inverseOps } from './engine';
import { LocalDb } from './local-db';
import { Planning, SchoolHoliday } from './models';
import { uuidv7 } from './uuid';

/** Une modification de l'utilisatrice : ses opérations et de quoi la défaire (« Annuler »). */
interface ActionRecord { opIds: string[]; inverse: Draft[] }

const BATCH = 100;
const MAX_DELAY = 5 * 60_000;
/** Sans modification en attente, on demande quand même les nouveautés (autre appareil) toutes les 5 minutes. */
const REFRESH = 5 * 60_000;

/**
 * Mode hors connexion (« local d'abord ») : l'écran lit et écrit toujours la copie de l'appareil ; l'envoi au serveur
 * se fait en arrière-plan, dès que le réseau le permet. Voir ARCHITECTURE.md (« Hors connexion »).
 *
 *  - start() : ouvre la copie locale (l'application démarre sans réseau), puis synchronise ;
 *  - perform() : applique une modification localement et la met dans la file d'envoi ;
 *  - sync() : envoie la file (POST /api/sync), puis récupère les changements (GET /api/sync/changes) ;
 *  - undo() : retire de la file ce qui n'est pas parti, sinon envoie l'opération inverse.
 * Une coupure de réseau n'est jamais une erreur : on réessaie plus tard (5 s, 10 s, 20 s… jusqu'à 5 min).
 */
@Injectable({ providedIn: 'root' })
export class SyncService {
  private api = inject(ApiService);
  private auth = inject(AuthService);
  /** Stockage de l'appareil (remplaçable dans les tests). */
  db: Pick<LocalDb, 'get' | 'set' | 'clear'> = new LocalDb(environment.storageKey + '.donnees');

  /** Dernière copie reçue du serveur. */
  readonly server = signal<Planning>(EMPTY_PLANNING);
  /** File d'envoi (dans l'ordre des modifications). */
  readonly queue = signal<QueuedOp[]>([]);
  readonly holidays = signal<SchoolHoliday[]>([]);
  /** Ce que voit l'utilisatrice. */
  readonly view = computed(() => buildView(this.server(), this.queue()));
  readonly ready = signal(false);
  readonly loadError = signal('');
  /** Faux dès qu'un appel échoue faute de réseau, vrai dès qu'un appel réussit. */
  readonly online = signal(typeof navigator === 'undefined' ? true : navigator.onLine);
  readonly syncing = signal(false);
  readonly lastSync = signal<string | null>(null);
  /** Modifications (et non opérations) pas encore envoyées : ajouter un cabinet qui retire un repos = 1 modification. */
  readonly pending = computed(() => new Set(this.queue().filter(o => o.status === 'pending' || o.status === 'sending').map(o => o.actionId)).size);
  readonly rejected = computed(() => this.queue().filter(o => o.status === 'rejected'));
  /** « Tout est enregistré » : affiché quelques secondes quand la file vient de se vider. */
  readonly justSaved = signal(false);

  private actions = new Map<string, ActionRecord>();
  private account: string | null = null;
  private running: Promise<void> | null = null;
  private again = false;
  private failures = 0;
  private holidaysFetched = false;
  private timer: ReturnType<typeof setTimeout> | undefined;
  private savedTimer: ReturnType<typeof setTimeout> | undefined;

  constructor() {
    if (typeof window === 'undefined') return;
    window.addEventListener('online', () => { this.online.set(true); this.failures = 0; void this.sync(); });
    window.addEventListener('offline', () => this.online.set(false));
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') void this.sync(); });
  }

  /** Ouvre la copie locale du compte, puis synchronise. Sans copie locale ni réseau : message d'attente. */
  async start(account: string): Promise<void> {
    this.loadError.set('');
    // Demande au navigateur de ne pas effacer la copie locale pour faire de la place (accordé ou non selon le navigateur).
    void navigator.storage?.persist?.().catch(() => false);
    if (this.account !== account) {
      this.ready.set(false);
      const saved = await this.db.get<string>('account').catch(() => undefined);
      if (saved && saved !== account) await this.db.clear(); // autre compte sur cet appareil : on ne mélange jamais
      const [server, queue, holidays, last] = await Promise.all([
        this.db.get<Planning>('server'), this.db.get<QueuedOp[]>('queue'), this.db.get<SchoolHoliday[]>('holidays'), this.db.get<string>('lastSync'),
      ]).catch(() => [undefined, undefined, undefined, undefined] as const);
      this.account = account;
      // Un envoi interrompu (application fermée) repart : le serveur reconnaît les opérations déjà reçues.
      this.queue.set((queue ?? []).map(o => (o.status === 'sending' ? { ...o, status: 'pending' } : o)));
      this.holidays.set(holidays ?? []);
      this.lastSync.set(last ?? null);
      if (server) { this.server.set(server); this.ready.set(true); }
    }
    await this.sync();
    if (!this.ready()) this.loadError.set(this.online()
      ? 'Impossible de charger votre planning pour le moment.'
      : 'Pas de réseau : la première ouverture a besoin d\'internet pour charger votre planning. Elle fonctionnera ensuite sans réseau.');
  }

  /** Déconnexion volontaire : tout ce qui est sur l'appareil est effacé. */
  async reset(): Promise<void> {
    clearTimeout(this.timer);
    this.account = null;
    this.actions.clear();
    this.server.set(EMPTY_PLANNING);
    this.queue.set([]);
    this.ready.set(false);
    this.lastSync.set(null);
    await this.db.clear().catch(() => undefined);
  }

  /**
   * Applique une modification (calculée par le moteur sur la vue actuelle) : visible tout de suite, envoyée ensuite.
   * Renvoie le résultat et l'identifiant pour « Annuler ». Une erreur de saisie (RuleError) remonte telle quelle.
   */
  async perform(command: (p: Planning) => Outcome): Promise<{ result: Record<string, unknown>; actionId: string | null }> {
    const before = this.view();
    const { drafts, result } = command(before);
    if (!drafts.length) return { result, actionId: null };
    const actionId = uuidv7();
    const ops = drafts.map(d => this.queued(d, actionId));
    const after = ops.reduce(applyOp, before);
    this.actions.set(actionId, { opIds: ops.map(o => o.opId), inverse: inverseOps(before, after) });
    this.queue.update(q => [...q, ...ops]);
    await this.persist();
    this.soon();
    return { result, actionId };
  }

  /** « Annuler » : ce qui n'est pas parti est retiré de la file ; si une partie est déjà partie, on envoie l'inverse. */
  async undo(actionId: string): Promise<boolean> {
    const a = this.actions.get(actionId);
    if (!a) return false;
    this.actions.delete(actionId);
    const mine = new Set(a.opIds);
    const q = this.queue();
    const left = q.filter(o => mine.has(o.opId) && (o.status === 'pending' || o.status === 'rejected'));
    const sent = a.opIds.length > left.length; // en route, acceptée ou déjà reçue par le serveur
    const kept = q.filter(o => !(mine.has(o.opId) && (o.status === 'pending' || o.status === 'rejected')));
    this.queue.set(sent ? [...kept, ...a.inverse.map(d => this.queued({ ...d, label: d.label ?? 'Annulation' }, uuidv7()))] : kept);
    await this.persist();
    this.soon();
    return true;
  }

  /** « Modifications à revoir » : abandonner (la modification disparaît) ou réessayer (après correction ailleurs). */
  async abandon(opId: string): Promise<void> {
    this.queue.update(q => q.filter(o => o.opId !== opId));
    await this.persist();
  }
  async retry(opId: string): Promise<void> {
    this.queue.update(q => q.map(o => (o.opId === opId ? { ...o, status: 'pending', error: undefined } : o)));
    await this.persist();
    void this.sync();
  }

  /** Envoie la file puis récupère les nouveautés. Un seul passage à la fois ; un appel pendant un passage en relance un. */
  sync(): Promise<void> {
    if (!this.account) return Promise.resolve();
    // Passage en cours : on en demande un autre, et l'appel attend la fin de ce passage suivant.
    if (this.running) { this.again = true; return this.running.then(() => this.running ?? undefined); }
    clearTimeout(this.timer);
    this.running = this.pass().finally(() => {
      this.running = null;
      if (this.again) { this.again = false; void this.sync(); } else this.schedule();
    });
    return this.running;
  }

  private async pass(): Promise<void> {
    if (this.auth.ended()) return; // session terminée : on attend la reconnexion, la file reste
    this.syncing.set(true);
    const hadPending = this.pending() > 0;
    try {
      if (!(await this.auth.ensure())) return; // renouvellement refusé : session terminée
      if (!this.ready()) await this.fullLoad();
      await this.push();
      await this.pull();
      this.failures = 0;
      this.online.set(true);
      this.lastSync.set(new Date().toISOString());
      await this.persist();
      if (hadPending && this.pending() === 0 && !this.rejected().length) this.flashSaved();
    } catch (e) {
      this.failures++;
      if (unreachable(e)) this.online.set(false);
      // 401 : AuthService.expire() (intercepteur) ; 429, 5xx, réseau : nouvel essai plus tard. Jamais d'erreur affichée.
      this.queue.update(q => q.map(o => (o.status === 'sending' ? { ...o, status: 'pending' } : o)));
    } finally {
      this.syncing.set(false);
    }
  }

  private async fullLoad(): Promise<void> {
    const [p, h] = await Promise.all([this.api.planning(), this.api.holidays()]);
    this.server.set(p);
    this.holidays.set(h);
    this.holidaysFetched = true;
    this.ready.set(true);
    await this.persist();
  }

  private async push(): Promise<void> {
    for (;;) {
      const batch = this.queue().filter(o => o.status === 'pending').slice(0, BATCH);
      if (!batch.length) return;
      const ids = new Set(batch.map(o => o.opId));
      this.queue.update(q => q.map(o => (ids.has(o.opId) ? { ...o, status: 'sending' } : o)));
      await this.persist();
      const { results } = await this.api.push(batch.map(({ opId, at, type, action, id, data }) => ({ opId, at, type, action, id, data })));
      const byId = new Map(results.map(r => [r.opId, r]));
      this.queue.update(q => q.map(o => {
        const r = byId.get(o.opId);
        if (!r) return o.status === 'sending' ? { ...o, status: 'pending' } : o;
        if (r.status === 'rejected') return { ...o, status: 'rejected', error: r.error ?? 'Modification refusée.' };
        return { ...o, status: r.status === 'applied' || r.status === 'already' ? 'done' : 'dropped' };
      }));
      await this.persist();
    }
  }

  /** Nouveautés du serveur ; puis les opérations confirmées quittent la file (elles sont dans la copie). */
  private async pull(): Promise<void> {
    let server = this.server();
    for (;;) {
      const c = await this.api.changes(server.rev ?? 0);
      if (c.reset) { server = await this.api.planning(); break; }
      server = applyChanges(server, c.changes ?? [], c.rev ?? server.rev ?? 0);
      if (!c.more) break;
    }
    if (!this.holidaysFetched) { this.holidays.set(await this.api.holidays()); this.holidaysFetched = true; } // une fois par ouverture
    this.server.set(server);
    this.queue.update(q => q.filter(o => o.status !== 'done' && o.status !== 'dropped'));
  }

  private queued(d: Draft, actionId: string): QueuedOp {
    return { opId: uuidv7(), at: new Date().toISOString(), type: d.type, action: d.action, id: d.id, data: d.data ?? null, actionId, status: 'pending', label: d.label ?? 'Modification', date: d.date };
  }

  private persist(): Promise<void> {
    if (!this.account) return Promise.resolve();
    return this.db.set({ account: this.account, server: this.server(), queue: this.queue(), holidays: this.holidays(), lastSync: this.lastSync() })
      .catch(() => undefined); // stockage plein ou indisponible : l'application continue en mémoire
  }

  /** Envoi rapide après une modification (regroupe les touchers successifs). */
  private soon(): void {
    clearTimeout(this.timer);
    this.timer = setTimeout(() => void this.sync(), 400);
  }

  /** Prochain essai : vite après un échec (puis de plus en plus espacé), sinon une simple mise à jour périodique. */
  private schedule(): void {
    clearTimeout(this.timer);
    if (!this.account) return;
    const delay = this.failures
      ? Math.min(MAX_DELAY, 5000 * 2 ** (this.failures - 1)) * (0.8 + Math.random() * 0.4)
      : this.pending() ? 5000 : REFRESH;
    this.timer = setTimeout(() => void this.sync(), delay);
  }

  private flashSaved(): void {
    clearTimeout(this.savedTimer);
    this.justSaved.set(true);
    this.savedTimer = setTimeout(() => this.justSaved.set(false), 3000);
  }
}

export type { WireOp, Change };
