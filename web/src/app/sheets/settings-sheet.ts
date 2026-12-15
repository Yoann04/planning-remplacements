import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { Actions } from '../core/actions';
import { AuthService } from '../core/auth.service';
import { Zone } from '../core/models';
import { PlanningStore } from '../core/planning.store';
import { SyncService } from '../core/sync.service';
import { SyncStatus } from '../shell/sync-status';
import { UiState } from '../core/ui.state';
import { SheetHead } from './sheet-head';

/** Réglages : zone de vacances scolaires, état de l'enregistrement, déconnexion (avertit s'il reste des modifications non envoyées). */
@Component({
  selector: 'app-settings-sheet',
  imports: [SheetHead, SyncStatus],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { style: 'display:contents' },
  template: `
    <app-sheet-head title="Réglages" />
    <div class="f"><div class="lbl">Vacances scolaires</div>
      <div class="opts">
        @for (z of zones; track z[0]) { <button class="opt" [attr.aria-pressed]="store.zone() === z[0]" [disabled]="actions.busy()" (click)="actions.setZone(z[0])">{{ z[1] }}</button> }
      </div>
      <p class="hint">Dijon est en zone A. Dates officielles de l'Éducation nationale, mises à jour chaque année. Les jours fériés sont ceux de la France métropolitaine.</p>
    </div>
    <div class="f"><div class="lbl">Enregistrement</div><app-sync-status /></div>
    <div class="f"><div class="lbl">Compte</div><p class="hint">Connectée avec {{ auth.account() }}.</p></div>
    @if (confirming()) {
      <div class="card"><p><strong>{{ unsent() }} modification{{ unsent() > 1 ? 's' : '' }} pas encore envoyée{{ unsent() > 1 ? 's' : '' }}.</strong></p>
        <p class="hint">Si vous vous déconnectez maintenant, elle{{ unsent() > 1 ? 's' : '' }} ser{{ unsent() > 1 ? 'ont' : 'a' }} perdue{{ unsent() > 1 ? 's' : '' }}. Attendez d'avoir du réseau pour qu'elle{{ unsent() > 1 ? 's partent' : ' parte' }}.</p>
        <div class="row"><button class="btn" (click)="confirming.set(false)">Rester connectée</button><button class="btn danger primary" (click)="logout(true)">Se déconnecter quand même</button></div></div>
    } @else {
      <button class="btn" (click)="logout()">Se déconnecter</button>
    }`,
})
export class SettingsSheet {
  protected store = inject(PlanningStore);
  protected actions = inject(Actions);
  protected auth = inject(AuthService);
  private sync = inject(SyncService);
  protected confirming = signal(false);
  protected unsent = computed(() => this.sync.pending() + this.sync.rejected().length);
  private ui = inject(UiState);
  protected zones: [Zone, string][] = [['A', 'Zone A'], ['B', 'Zone B'], ['C', 'Zone C'], ['none', 'Aucune']];

  protected logout(force = false): void {
    if (!force && this.unsent()) { this.confirming.set(true); return; }
    this.auth.logout();
    this.store.reset();
    this.ui.reset();
  }
}
