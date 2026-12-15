import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { AuthService } from '../core/auth.service';
import { SyncService } from '../core/sync.service';
import { UiState } from '../core/ui.state';

/**
 * Petite pastille en haut de l'écran, seulement quand il y a quelque chose à dire :
 * hors connexion, modifications en attente, à revoir, session expirée, ou « Tout est enregistré » (3 secondes).
 */
@Component({
  selector: 'app-sync-pill',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { style: 'display:contents' },
  template: `
    @if (pill(); as p) {
      @if (p.action) {
        <button class="syncpill" [class]="'syncpill ' + p.tone" (click)="open(p.action)">{{ p.text }}</button>
      } @else {
        <div class="syncpill" [class]="'syncpill ' + p.tone" role="status">{{ p.text }}</div>
      }
    }`,
})
export class SyncPill {
  private sync = inject(SyncService);
  private auth = inject(AuthService);
  private ui = inject(UiState);

  protected pill = computed((): { text: string; tone: string; action?: 'review' | 'relogin' } | null => {
    const p = this.sync.pending(), r = this.sync.rejected().length, pl = (n: number) => (n > 1 ? 's' : '');
    if (this.auth.expired()) return { text: p ? `Reconnectez-vous pour envoyer ${p} modification${pl(p)}` : 'Session expirée · se reconnecter', tone: 'warn', action: 'relogin' };
    if (r) return { text: `${r} modification${pl(r)} à revoir`, tone: 'warn', action: 'review' };
    if (!this.sync.online()) return { text: p ? `Hors connexion · ${p} en attente d'envoi` : 'Hors connexion', tone: 'off' };
    if (p) return { text: `${p} modification${pl(p)} en attente d'envoi`, tone: 'wait' };
    if (this.sync.justSaved()) return { text: 'Tout est enregistré', tone: 'ok' };
    return null;
  });

  protected open(a: 'review' | 'relogin'): void {
    this.ui.openSheet({ type: a });
  }
}
