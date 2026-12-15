import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { addDays, key, MONTHS } from '../core/dates';
import { SyncService } from '../core/sync.service';
import { UiState } from '../core/ui.state';

/** « 14 h 05 aujourd'hui », « hier à 9 h 30 », « le 3 décembre à 18 h » (heure de l'appareil). */
export function syncLabel(iso: string | null, now = new Date()): string {
  if (!iso) return 'pas encore';
  const d = new Date(iso), k = key(d), h = `${d.getHours()} h ${String(d.getMinutes()).padStart(2, '0')}`;
  if (k === key(now)) return `aujourd'hui à ${h}`;
  if (k === key(addDays(now, -1))) return `hier à ${h}`;
  return `le ${d.getDate() === 1 ? '1er' : d.getDate()} ${MONTHS[d.getMonth()]} à ${h}`;
}

/** État de l'enregistrement, en bas de « Mon activité » et dans les réglages. Jamais technique. */
@Component({
  selector: 'app-sync-status',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { style: 'display:contents' },
  template: `
    <div class="syncst" role="status">
      <p><strong>{{ state() }}</strong></p>
      <p>Dernière synchronisation : {{ last() }}.</p>
      @if (sync.rejected().length) { <button class="btn" (click)="ui.openSheet({ type: 'review' })">Voir les modifications à revoir</button> }
      <p class="foot">Votre planning est gardé sur cet appareil et sur le serveur : il reste consultable et modifiable sans réseau.</p>
    </div>`,
})
export class SyncStatus {
  protected sync = inject(SyncService);
  protected ui = inject(UiState);
  protected last = computed(() => syncLabel(this.sync.lastSync()));
  protected state = computed(() => {
    const p = this.sync.pending(), r = this.sync.rejected().length;
    if (r) return `${r} modification${r > 1 ? 's' : ''} à revoir`;
    if (p) return `${p} modification${p > 1 ? 's' : ''} en attente d'envoi${this.sync.online() ? '' : ' (hors connexion)'}`;
    return this.sync.online() ? 'Tout est enregistré' : 'Hors connexion · tout est enregistré sur cet appareil';
  });
}


