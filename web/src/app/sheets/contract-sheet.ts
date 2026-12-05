import { ChangeDetectionStrategy, Component, computed, inject, input, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Actions } from '../core/actions';
import { PlanningStore } from '../core/planning.store';
import { CONTRACT_REMIND_DAYS } from '../core/rules';
import { UiState } from '../core/ui.state';
import { DeleteBlock, SheetHead } from './sheet-head';

/** Date de fin du contrat d'une infirmière (section « Contrats » de la fiche d'un cabinet). */
@Component({
  selector: 'app-contract-sheet',
  imports: [SheetHead, DeleteBlock, FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { style: 'display:contents' },
  template: `
    <app-sheet-head title="Fin de contrat" />
    <p class="sub">{{ who() }}</p>
    <div class="f"><label class="lbl" for="shContract">Date de fin du contrat</label>
      <input id="shContract" type="date" [(ngModel)]="end">
      <p class="hint">Rappel {{ days }} jours avant cette date : dans l'application et par e-mail.</p>
    </div>
    @if (err()) { <p class="err" role="alert">{{ err() }}</p> }
    <div style="display:flex;flex-direction:column;gap:8px">
      <button class="btn primary big" [disabled]="actions.busy()" (click)="save()">Enregistrer</button>
      <button class="btn text" (click)="ui.closeSheet()">Annuler</button>
      @if (nurse()?.contractEnd) { <app-delete-block label="Retirer la date" [question]="'Retirer la date de fin de ' + (nurse()?.name ?? '') + ' ?'" (confirmed)="clear()" /> }
    </div>`,
})
export class ContractSheet {
  protected ui = inject(UiState);
  protected actions = inject(Actions);
  private store = inject(PlanningStore);
  protected days = CONTRACT_REMIND_DAYS;
  readonly nurseId = input.required<string>();
  protected end = signal('');
  protected err = signal('');
  protected nurse = computed(() => this.store.nurse(this.nurseId()));
  protected who = computed(() => { const n = this.nurse(); return n ? `${n.name} · ${this.store.cab(n.cabinetId).name}` : ''; });

  ngOnInit(): void {
    this.end.set(this.nurse()?.contractEnd ?? '');
  }

  protected async save(): Promise<void> {
    const v = this.end().trim();
    if (!v) { this.err.set('Choisissez une date, ou « Retirer la date ».'); return; }
    const r = await this.actions.saveContract(this.nurseId(), v);
    if (r.ok) this.ui.closeSheet(); else this.err.set(r.error ?? '');
  }

  protected clear = async () => {
    const r = await this.actions.saveContract(this.nurseId(), null);
    if (r.ok) this.ui.closeSheet(); else this.err.set(r.error ?? '');
  };
}
