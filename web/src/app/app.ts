import { ChangeDetectionStrategy, Component, ElementRef, afterNextRender, afterRenderEffect, effect, inject, signal, viewChild } from '@angular/core';
import { ActivityView } from './activity/activity-view';
import { CabinetView } from './activity/cabinet-view';
import { DayView } from './calendar/day-view';
import { MonthView } from './calendar/month-view';
import { WeekView } from './calendar/week-view';
import { YearView } from './calendar/year-view';
import { AppUpdate } from './core/app-update';
import { AuthService } from './core/auth.service';
import { Instance } from './core/instance';
import { longDate, todayKey } from './core/dates';
import { contractAlerts } from './core/rules';
import { environment } from '../environments/environment';
import { PageTurn } from './core/page-turn';
import { PlanningStore } from './core/planning.store';
import { Point, swipeStep } from './core/swipe';
import { UiState } from './core/ui.state';
import { BottomBars } from './shell/bottom-bars';
import { Login } from './shell/login';
import { SheetHost } from './shell/sheet-host';
import { SyncPill } from './shell/sync-pill';
import { EntryScreen } from './shell/entry';
import { readEntry } from './core/account.service';

/** Coquille : connexion, puis une colonne façon iPhone (contenu qui défile, barres du bas, message, fenêtre). */
@Component({
  selector: 'app-root',
  imports: [Login, MonthView, YearView, WeekView, DayView, ActivityView, CabinetView, BottomBars, SheetHost, SyncPill, EntryScreen],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div id="app">
      @if (instance.demo()) { <div class="demo-band" role="note">Démo : données fictives</div> }
      @if (auth.loggedIn() && store.loaded()) { <app-sync-pill /> }
      <main id="main" #main [class.swipe]="ui.tab() === 'cal'"
            (touchstart)="swipeStart($event)" (touchend)="swipeEnd($event)" (touchcancel)="swipeFrom = null">
        @if (entry(); as e) {
          <app-entry [entry]="e" (finished)="closeEntry()" />
        } @else if (!auth.loggedIn() || (auth.expired() && !store.loaded())) {
          <!-- Session terminée et rien encore sur l'appareil (première ouverture de cette version) : simple écran de connexion. -->
          <app-login />
        } @else if (!store.loaded()) {
          <div class="loading">
            @if (store.loadError()) { <p>{{ store.loadError() }}</p><button class="btn" (click)="store.load()">Réessayer</button><button class="btn text" (click)="logout()">Changer de compte</button> }
            @else { <p>Chargement de votre planning…</p> }
          </div>
        } @else if (ui.tab() === 'act') {
          @if (ui.actCab()) { <app-cabinet-view /> } @else { <app-activity-view /> }
        } @else {
          @switch (ui.view()) {
            @case ('year') { <app-year-view /> }
            @case ('month') { <app-month-view /> }
            @case ('week') { <app-week-view /> }
            @case ('day') { <app-day-view /> }
          }
        }
      </main>
      @if (!entry() && auth.loggedIn() && store.loaded()) { <app-bottom-bars /> }
    </div>
    @if (update.ready()) {
      <div class="update" role="status"><span>Nouvelle version disponible</span><button (click)="update.apply()">Mettre à jour</button></div>
    }
    <div id="toast" role="status" aria-live="polite">
      @if (ui.toastState(); as t) {
        <div class="toast"><span>{{ t.msg }}</span>@if (t.undoId) { <button (click)="store.undo(t.undoId)">Annuler</button> }</div>
      }
    </div>
    <app-sheet-host />
    @if (ui.notice(); as n) {
      <div class="scrim" style="z-index:59" (click)="ui.closeNotice()"></div>
      <div class="notice" [class.warn]="n.tone === 'warn'" role="alertdialog" aria-modal="true" aria-labelledby="noticeT">
        <h2 id="noticeT">{{ n.title }}</h2>
        @for (l of n.lines; track $index) { <p>{{ l }}</p> }
        @if (n.hint) { <p class="hint" style="font-weight:500">{{ n.hint }}</p> }
        <button class="btn primary big" (click)="ui.closeNotice()" autofocus>OK</button>
      </div>
    }`,
})
export class App {
  protected auth = inject(AuthService);
  protected store = inject(PlanningStore);
  protected ui = inject(UiState);
  protected update = inject(AppUpdate);
  private turn = inject(PageTurn);
  /** Instance de démonstration (indiqué par /api/health) : bandeau permanent. */
  protected instance = inject(Instance);
  private main = viewChild.required<ElementRef<HTMLElement>>('main');
  /** Point de départ du doigt pour le balayage (un seul doigt). */
  protected swipeFrom: Point | null = null;

  constructor() {
    // Fins de contrat : rappel à l'ouverture (contrats terminés ou finissant dans les 5 jours), une fois par jour sur cet appareil.
    effect(() => {
      if (!this.store.loaded()) return;
      const list = contractAlerts(this.store.nurses()), key = environment.storageKey + '.contracts', today = todayKey();
      if (!list.length) return;
      try { if (localStorage.getItem(key) === today) return; localStorage.setItem(key, today); } catch { /* stockage indisponible : on prévient quand même */ }
      const lines = list.map(n => {
        const end = n.contractEnd!, d = Math.round((Date.parse(end) - Date.parse(today)) / 864e5);
        return `${n.name} · ${this.store.cab(n.cabinetId).name} — ${d < 0 ? 'terminé le' : d === 0 ? "se termine aujourd'hui," : `dans ${d} jour${d > 1 ? 's' : ''}, le`} ${longDate(end)}`;
      });
      this.ui.notify(list.length > 1 ? 'Contrats à renouveler' : 'Contrat à renouveler', lines, null,
        { tone: 'warn', hint: 'Pour mettre à jour la date : Mon activité, le cabinet, puis la section « Contrats ».' });
    });
    // Échap ferme l'avertissement comme « OK ».
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && this.ui.notice()) this.ui.closeNotice(); });
    // Compte ouvert → copie locale du planning puis synchronisation ; déconnexion volontaire → tout est vidé.
    // Une session expirée ne vide rien (voir AuthService.expired).
    effect(() => {
      if (this.auth.loggedIn()) void this.store.load();
      else { void this.store.reset(); this.ui.reset(); }
    });
    // Reconnecté après une session expirée : on envoie tout de suite.
    effect(() => { if (this.auth.token()) void this.store.sync.sync(); });
    // Le message du bas remonte au-dessus de la barre de sélection.
    effect(() => document.body.classList.toggle('adding', !!this.ui.add() || this.ui.pick().length > 0));
    this.ui.scrollTop = () => this.main().nativeElement.scrollTop;
    afterNextRender(() => (this.turn.main = this.main().nativeElement));
    // Défilement demandé par l'état (haut de page à chaque changement d'écran, position d'origine pour « Retour »).
    afterRenderEffect(() => {
      const y = this.ui.scrollTo();
      if (y !== null) { this.main().nativeElement.scrollTop = y; this.ui.scrollTo.set(null); }
    });
  }

  /** Lien reçu par e-mail ou par l'administrateur (invitation, nouveau mot de passe, vérification d'adresse). */
  protected entry = signal(readEntry(location.hash));

  protected closeEntry(): void {
    history.replaceState(null, '', location.pathname + location.search); // le jeton ne reste pas dans l'adresse
    this.entry.set(null);
  }

  protected logout(): void {
    this.auth.logout();
  }

  protected swipeStart(e: TouchEvent): void {
    this.swipeFrom = e.touches.length === 1 ? { x: e.touches[0].clientX, y: e.touches[0].clientY } : null;
  }

  /** Balayage horizontal dans le calendrier : même effet que les flèches précédent / suivant. */
  protected swipeEnd(e: TouchEvent): void {
    const from = this.swipeFrom, t = e.changedTouches[0];
    this.swipeFrom = null;
    if (!from || !t) return;
    const step = swipeStep(from, { x: t.clientX, y: t.clientY }, window.innerWidth,
      { tab: this.ui.tab(), sheetOpen: !!this.ui.sheet(), adding: !!this.ui.add() });
    if (!step) return;
    this.turn.go(step);
  }
}
