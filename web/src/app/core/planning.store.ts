import { Injectable, computed, inject } from '@angular/core';
import { AuthService } from './auth.service';
import { errorMessage } from './auth.interceptor';
import { publicHoliday, schoolHoliday } from './holidays';
import { Cabinet, Mutation, Note, Nurse, PersonalEvent, Slot, WorkDay, Zone } from './models';
import { indexPlanning } from './rules';
import { SyncService } from './sync.service';
import { UiState } from './ui.state';

const DELETED: Cabinet = { id: '?', name: 'Cabinet supprimé', code: '?', color: '#3B82F6', active: false };

/**
 * Données du planning (signaux), lues dans la copie de l'appareil (SyncService) : tout fonctionne sans réseau.
 * Les modifications passent par LocalApi → SyncService (file d'envoi).
 */
@Injectable({ providedIn: 'root' })
export class PlanningStore {
  private ui = inject(UiState);
  private auth = inject(AuthService);
  readonly sync = inject(SyncService);

  readonly planning = this.sync.view;
  readonly holidays = this.sync.holidays;
  readonly loaded = this.sync.ready;
  readonly loadError = this.sync.loadError;

  readonly cabinets = computed(() => this.planning().cabinets);
  readonly nurses = computed(() => this.planning().nurses);
  readonly zone = computed<Zone>(() => this.planning().user.zone);
  private readonly index = computed(() => indexPlanning(this.planning()));
  private readonly cabById = computed(() => new Map(this.cabinets().map(c => [c.id, c])));
  private readonly nurseById = computed(() => new Map(this.nurses().map(n => [n.id, n])));

  cab = (id: string): Cabinet => this.cabById().get(id) ?? DELETED;
  nurse = (id: string | null): Nurse | undefined => (id ? this.nurseById().get(id) : undefined);
  nursesOf = (cabId: string | null) => this.nurses().filter(n => n.cabinetId === cabId);
  entries = (k: string): WorkDay[] => this.index().days.get(k) ?? [];
  rest = (k: string): Slot | null => this.index().rests.get(k)?.slot ?? null;
  /** Rendez-vous perso du jour (matin, après-midi, journée). */
  events = (k: string): PersonalEvent[] => this.index().events.get(k) ?? [];
  ferie = (k: string) => publicHoliday(k);
  vacation = (k: string) => schoolHoliday(k, this.zone(), this.holidays());
  dayNotes = (k: string): Note[] => this.planning().notes.filter(n => n.scope === 'day' && n.date === k);
  cabNotes = (cabId: string): Note[] => this.planning().notes.filter(n => n.scope === 'cabinet' && n.cabinetId === cabId);
  nurseNotes = (nurseId: string): Note[] => this.planning().notes.filter(n => n.scope === 'nurse' && n.nurseId === nurseId);

  /** Ouvre la copie locale du compte connecté et lance la synchronisation. */
  async load(): Promise<void> {
    const account = this.auth.account();
    if (account) await this.sync.start(account);
  }

  /** Déconnexion volontaire : la copie locale est effacée. */
  async reset(): Promise<void> {
    await this.sync.reset();
  }

  /**
   * Lance une modification (enregistrée sur l'appareil, envoyée ensuite). Succès : message avec « Annuler ».
   * Erreur de saisie : le message est renvoyé (affiché dans la fenêtre) ou montré en bas d'écran.
   */
  async run(call: () => Promise<Mutation>, message: (r: Mutation) => string | null, opts: { inline?: boolean } = {}): Promise<{ ok: boolean; error?: string; result?: Mutation }> {
    try {
      const r = await call();
      const msg = message(r);
      if (msg) this.ui.toast(msg, r.undoId ?? null);
      return { ok: true, result: r };
    } catch (e) {
      const error = errorMessage(e);
      if (!opts.inline) this.ui.toast(error);
      return { ok: false, error };
    }
  }

  async undo(id: string): Promise<void> {
    this.ui.hideToast();
    this.ui.toast(await this.sync.undo(id) ? 'Modification annulée' : "Cette modification ne peut plus être annulée.");
  }
}
