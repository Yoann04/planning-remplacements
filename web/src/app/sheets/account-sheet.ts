import { ChangeDetectionStrategy, Component, inject, input, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { AccountService } from '../core/account.service';
import { errorMessage } from '../core/auth.interceptor';
import { AuthService } from '../core/auth.service';
import { PlanningStore } from '../core/planning.store';
import { UiState } from '../core/ui.state';
import { SheetHead } from './sheet-head';

/**
 * Mon compte : changer de mot de passe, changer d'adresse, supprimer son compte (en trois temps, mot de passe redemandé).
 * Ces actions ont besoin du réseau : sans réseau, un message le dit simplement.
 */
@Component({
  selector: 'app-account-sheet',
  imports: [SheetHead, FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { style: 'display:contents' },
  template: `
    @switch (mode()) {
      @case ('password') {
        <app-sheet-head title="Changer de mot de passe" />
        <div class="f"><label class="lbl" for="cur">Mot de passe actuel</label><input id="cur" type="password" autocomplete="current-password" [(ngModel)]="current"></div>
        <div class="f"><label class="lbl" for="np">Nouveau mot de passe</label><input id="np" type="password" autocomplete="new-password" [(ngModel)]="password">
          <p class="hint">Au moins 12 caractères. Une phrase de quelques mots est plus sûre et plus facile à retenir.</p></div>
        <div class="f"><label class="lbl" for="np2">Encore une fois</label><input id="np2" type="password" autocomplete="new-password" [(ngModel)]="password2"></div>
        <p class="hint">Vos autres appareils devront se reconnecter avec le nouveau mot de passe.</p>
      }
      @case ('email') {
        <app-sheet-head title="Changer d'adresse e-mail" />
        <p class="sub">Adresse actuelle : {{ auth.account() }}</p>
        <div class="f"><label class="lbl" for="ne">Nouvelle adresse</label><input id="ne" type="email" inputmode="email" autocomplete="email" [(ngModel)]="email"></div>
        <div class="f"><label class="lbl" for="cur">Mot de passe actuel</label><input id="cur" type="password" autocomplete="current-password" [(ngModel)]="current"></div>
        <p class="hint">Un lien de confirmation partira à la nouvelle adresse. Elle ne sera utilisée qu'après le clic sur ce lien.</p>
      }
      @case ('delete') {
        <app-sheet-head title="Supprimer mon compte" />
        <div class="card"><p><strong>Tout sera effacé définitivement :</strong> vos cabinets, infirmières, jours, repos, pense-bêtes et rendez-vous,
          sur le serveur et sur cet appareil. Ce n'est pas possible d'annuler.</p>
          <p class="hint">Pour garder une copie, utilisez d'abord « Télécharger mes données » dans les réglages.</p></div>
        <div class="f"><label class="lbl" for="cur">Votre mot de passe</label><input id="cur" type="password" autocomplete="current-password" [(ngModel)]="current"></div>
      }
    }
    @if (done()) { <p class="hint" role="status"><strong>{{ done() }}</strong></p> }
    @if (err()) { <p class="err" role="alert">{{ err() }}</p> }
    <div style="display:flex;flex-direction:column;gap:8px">
      @if (mode() === 'delete') {
        @if (confirming()) {
          <div class="card"><p><strong>Dernière confirmation : supprimer votre compte et toutes vos données ?</strong></p>
            <div class="row"><button class="btn" (click)="confirming.set(false)">Non, garder mon compte</button>
              <button class="btn danger primary" [disabled]="busy()" (click)="deleteNow()">Oui, supprimer</button></div></div>
        } @else {
          <button class="btn danger" [disabled]="!current()" (click)="confirming.set(true)">Supprimer définitivement</button>
        }
      } @else if (!done()) {
        <button class="btn primary big" [disabled]="busy()" (click)="save()">{{ busy() ? 'Un instant…' : 'Enregistrer' }}</button>
      }
      <button class="btn text" (click)="ui.closeSheet()">{{ done() ? 'Fermer' : 'Annuler' }}</button>
    </div>`,
})
export class AccountSheet {
  protected ui = inject(UiState);
  protected auth = inject(AuthService);
  private account = inject(AccountService);
  private store = inject(PlanningStore);
  readonly mode = input.required<'password' | 'email' | 'delete'>();
  protected current = signal('');
  protected password = signal('');
  protected password2 = signal('');
  protected email = signal('');
  protected busy = signal(false);
  protected err = signal('');
  protected done = signal('');
  protected confirming = signal(false);

  protected async save(): Promise<void> {
    if (this.mode() === 'password' && this.password() !== this.password2()) { this.err.set('Les deux mots de passe sont différents.'); return; }
    this.err.set('');
    this.busy.set(true);
    try {
      this.done.set(this.mode() === 'password'
        ? await this.account.changePassword(this.current(), this.password())
        : (await this.account.changeEmail(this.current(), this.email())).message);
    } catch (e) {
      this.err.set(errorMessage(e));
    } finally {
      this.busy.set(false);
    }
  }

  protected async deleteNow(): Promise<void> {
    this.busy.set(true);
    this.err.set('');
    try {
      await this.account.deleteAccount(this.current());
      this.ui.closeSheet();
      this.auth.logout();
      await this.store.reset();
      this.ui.reset();
      this.ui.notify('Compte supprimé', ['Votre compte et toutes vos données ont été effacés.']);
    } catch (e) {
      this.err.set(errorMessage(e));
      this.confirming.set(false);
    } finally {
      this.busy.set(false);
    }
  }
}
