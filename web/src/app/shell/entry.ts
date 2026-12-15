import { ChangeDetectionStrategy, Component, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { AccountService, Entry } from '../core/account.service';
import { errorMessage } from '../core/auth.interceptor';
import { Icon } from '../shared/icon';

/**
 * Écrans ouverts depuis un lien : créer son compte (invitation), choisir un nouveau mot de passe, confirmer son adresse.
 * Gros boutons, phrases courtes ; le mot de passe : 12 caractères au moins, une phrase de quelques mots convient très bien.
 */
@Component({
  selector: 'app-entry',
  imports: [FormsModule, Icon],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { style: 'display:contents' },
  template: `
    <form class="login" (ngSubmit)="submit()" novalidate>
      <div class="logo"><app-icon name="logo" [size]="32" [stroke]="2" /></div>
      @switch (entry().type) {
        @case ('invitation') {
          <div><h1>Créer mon compte</h1><p class="hs" style="margin-top:4px">Vous avez été invitée à utiliser Mon planning.</p></div>
          @if (state() === 'ready') {
            <div><label for="em">Adresse e-mail</label>
              <input id="em" name="em" type="email" inputmode="email" autocomplete="username" [(ngModel)]="email" [readonly]="fixed()"></div>
          }
        }
        @case ('reinitialiser') { <div><h1>Nouveau mot de passe</h1></div> }
        @case ('verifier') { <div><h1>Adresse e-mail</h1></div> }
      }
      @if (state() === 'ready' && entry().type !== 'verifier') {
        <div><label for="pw">Mot de passe</label>
          <div class="pwf"><input id="pw" name="pw" [type]="show() ? 'text' : 'password'" autocomplete="new-password" [(ngModel)]="password">
            <button type="button" (click)="show.set(!show())">{{ show() ? 'Masquer' : 'Afficher' }}</button></div>
          <p class="hint">Au moins 12 caractères. Une phrase de quelques mots est plus sûre et plus facile à retenir (par exemple : « le chat dort au soleil »).</p></div>
        <div><label for="pw2">Encore une fois</label><input id="pw2" name="pw2" [type]="show() ? 'text' : 'password'" autocomplete="new-password" [(ngModel)]="password2"></div>
        @if (entry().type === 'invitation') { <label class="chk"><input type="checkbox" name="remember" [(ngModel)]="remember">Rester connectée</label> }
        <p class="err" role="alert">{{ err() }}</p>
        <button class="btn primary big" type="submit" [disabled]="busy()">{{ busy() ? 'Un instant…' : entry().type === 'invitation' ? 'Créer mon compte' : 'Enregistrer' }}</button>
      }
      @if (state() === 'loading') { <p>Vérification du lien…</p> }
      @if (state() === 'done' || state() === 'invalid') {
        <p [class.err]="state() === 'invalid'" role="status">{{ message() }}</p>
        <button class="btn primary big" type="button" (click)="finished.emit()">{{ entry().type === 'verifier' ? 'Continuer' : 'Se connecter' }}</button>
      }
    </form>`,
})
export class EntryScreen {
  private account = inject(AccountService);
  readonly entry = input.required<Entry>();
  readonly finished = output<void>();
  protected state = signal<'loading' | 'ready' | 'done' | 'invalid'>('loading');
  protected email = signal('');
  protected fixed = signal(false);
  protected password = signal('');
  protected password2 = signal('');
  protected remember = signal(true);
  protected show = signal(false);
  protected busy = signal(false);
  protected err = signal('');
  protected message = signal('');

  ngOnInit(): void {
    const e = this.entry();
    if (e.type === 'invitation') {
      this.account.invitation(e.token).then(r => { this.email.set(r.email ?? ''); this.fixed.set(!!r.email); this.state.set('ready'); },
        err => { this.message.set(errorMessage(err)); this.state.set('invalid'); });
    } else if (e.type === 'verifier') {
      this.account.verify(e.token).then(r => { this.message.set(`Adresse confirmée : ${r.email}.`); this.state.set('done'); },
        err => { this.message.set(errorMessage(err)); this.state.set('invalid'); });
    } else {
      this.state.set('ready');
    }
  }

  protected async submit(): Promise<void> {
    const e = this.entry();
    if (this.password() !== this.password2()) { this.err.set('Les deux mots de passe sont différents.'); return; }
    if (e.type === 'invitation' && !/^\S+@\S+\.\S+$/.test(this.email().trim())) { this.err.set('Entrez une adresse e-mail valide.'); return; }
    this.err.set('');
    this.busy.set(true);
    try {
      if (e.type === 'invitation') {
        await this.account.signup(e.token, this.email(), this.password(), this.remember());
        this.finished.emit(); // compte ouvert : l'application se charge
      } else {
        this.message.set((await this.account.reset(e.token, this.password())).message);
        this.state.set('done');
      }
    } catch (err) {
      this.err.set(errorMessage(err));
    } finally {
      this.busy.set(false);
    }
  }
}
