import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { dayLabel } from '../core/dates';
import { SyncService } from '../core/sync.service';
import { UiState } from '../core/ui.state';
import { DeleteBlock, SheetHead } from './sheet-head';

/**
 * « Modifications à revoir » : modifications faites hors connexion que le serveur a refusées au retour du réseau
 * (par exemple un repos sur un jour où un cabinet a été ajouté depuis un autre appareil). Jamais jetées en silence :
 * l'utilisatrice choisit de les corriger (voir le jour), de les réessayer ou de les abandonner.
 */
@Component({
  selector: 'app-review-sheet',
  imports: [SheetHead, DeleteBlock],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { style: 'display:contents' },
  template: `
    <app-sheet-head title="Modifications à revoir" />
    <p class="sub">Ces modifications faites sans réseau n'ont pas pu être enregistrées. Corrigez-les ou abandonnez-les.</p>
    @for (o of sync.rejected(); track o.opId) {
      <div class="card review">
        <p><strong>{{ o.label }}</strong>@if (o.date) { · {{ day(o.date) }} }</p>
        <p class="hint">{{ o.error }}</p>
        <div class="row">
          @if (o.date) { <button class="btn" (click)="see(o.date)">Voir le jour</button> }
          <button class="btn" (click)="sync.retry(o.opId)">Réessayer</button>
        </div>
        <app-delete-block label="Abandonner cette modification" question="Abandonner cette modification ? Elle ne sera pas enregistrée." confirmLabel="Abandonner" (confirmed)="sync.abandon(o.opId)" />
      </div>
    } @empty {
      <p class="hint">Plus rien à revoir : tout est enregistré.</p>
    }`,
})
export class ReviewSheet {
  protected sync = inject(SyncService);
  private ui = inject(UiState);
  protected day = dayLabel;

  protected see(date: string): void {
    this.ui.closeSheet();
    this.ui.openDay(date);
  }
}
