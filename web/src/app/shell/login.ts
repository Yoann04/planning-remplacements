import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, effect, inject, input, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { AccountService } from '../core/account.service';
import { AuthService } from '../core/auth.service';
import { errorMessage } from '../core/auth.interceptor';
import { Instance } from '../core/instance';
import { SyncService } from '../core/sync.service';
import { UiState } from '../core/ui.state';
import { SheetHead } from '../sheets/sheet-head';
import { Icon } from '../shared/icon';

/**
 * Connexion. Pas d'inscription : le compte est créé par l'administrateur.
 * relogin : session expirée, dans une fenêtre ; même compte uniquement (ses données et sa file d'envoi restent).
 */
@Component({
  selector: 'app-login',
  imports: [FormsModule, Icon, SheetHead],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { style: 'display:contents' },
  template: `
    @if (relogin()) { <app-sheet-head title="Se reconnecter" /> }
    <form class="login" [class.inSheet]="relogin()" (ngSubmit)="submit()" novalidate>
      @if (relogin()) {
        <p class="hs">Votre session a expiré. Vos modifications sont gardées sur cet appareil : reconnectez-vous pour les envoyer.</p>
      } @else {
      <div class="logo"><app-icon name="logo" [size]="32" [stroke]="2" /></div>
      <div><h1>Mon planning</h1><p class="hs" style="margin-top:4px">Vos jours de remplacement, partout avec vous.</p></div>
      }
      @if (instance.demoEmail()) {
        <p class="demohint">{{ instance.demoPassword() ? 'Compte de démonstration déjà rempli : touchez « Se connecter ». Données fictives.' : 'Compte de démonstration déjà rempli ci-dessous. Mot de passe : celui fourni avec le lien de la démo.' }}</p>
      }
      <div><label for="email">Adresse e-mail</label><input id="email" name="email" type="email" inputmode="email" autocomplete="username" placeholder="prenom.nom@exemple.fr" [(ngModel)]="email" [readonly]="relogin()"></div>
      <div><label for="pw">Mot de passe</label>
        <div class="pwf"><input id="pw" name="pw" [type]="show() ? 'text' : 'password'" autocomplete="current-password" [(ngModel)]="password">
          <button type="button" (click)="show.set(!show())">{{ show() ? 'Masquer' : 'Afficher' }}</button></div></div>
      <label class="chk"><input type="checkbox" name="remember" [(ngModel)]="remember">Rester connectée</label>
      <p class="err" role="alert">{{ err() }}</p>
      <button class="btn primary big" type="submit" [disabled]="busy()">{{ busy() ? 'Connexion…' : 'Se connecter' }}</button>
      <button class="lnk" type="button" (click)="forgot.set(true)">Mot de passe oublié ?</button>
      @if (forgot()) {
        @if (instance.accountEmails()) {
          @if (sentMsg()) { <p class="hint" role="status">{{ sentMsg() }}</p> }
          @else { <p class="hint">Entrez votre adresse ci-dessus, puis : <button class="lnk" type="button" (click)="sendReset()">recevoir un lien pour choisir un nouveau mot de passe</button>.</p> }
        } @else { <p class="hint">Demandez à Yoann de vous créer un nouveau mot de passe.</p> }
      }
      @if (!relogin()) { <p class="hint">Votre compte est déjà créé pour vous.</p> }
    </form>`,
})
export class Login {
  private auth = inject(AuthService);
  private sync = inject(SyncService);
  private ui = inject(UiState);
  protected instance = inject(Instance);
  readonly relogin = input(false);
  protected email = signal('');
  protected password = signal('');
  protected remember = signal(true);
  protected show = signal(false);
  protected forgot = signal(false);
  protected busy = signal(false);
  protected err = signal('');
  protected sentMsg = signal('');
  private account = inject(AccountService);

  protected async sendReset(): Promise<void> {
    const em = this.email().trim();
    if (!/^\S+@\S+\.\S+$/.test(em)) { this.err.set('Entrez une adresse e-mail valide.'); document.getElementById('email')?.focus(); return; }
    this.err.set('');
    try { this.sentMsg.set((await this.account.forgot(em)).message); } catch (e) { this.err.set(errorMessage(e)); }
  }

  constructor() {
    // Compte déjà connu sur cet appareil (session expirée) : adresse déjà remplie.
    effect(() => { const a = this.auth.account(); if (a && (this.relogin() || !this.email())) this.email.set(a); });
    // Démo : identifiants du compte de démo pré-remplis (si les champs sont encore vides).
    effect(() => {
      const de = this.instance.demoEmail(), dp = this.instance.demoPassword();
      if (de && !this.email()) this.email.set(de);
      if (dp && !this.password()) this.password.set(dp);
    });
  }

  protected async submit(): Promise<void> {
    const em = this.email().trim();
    if (!/^\S+@\S+\.\S+$/.test(em)) { this.err.set('Entrez une adresse e-mail valide.'); document.getElementById('email')?.focus(); return; }
    if (!this.password()) { this.err.set('Entrez votre mot de passe.'); document.getElementById('pw')?.focus(); return; }
    this.err.set('');
    this.busy.set(true);
    try {
      if (this.relogin() && em.toLowerCase() !== this.auth.account()) { this.err.set('Reconnectez-vous avec le même compte.'); return; }
      await this.auth.login(em, this.password(), this.remember());
      if (this.relogin()) { this.ui.closeSheet(); this.ui.toast('Reconnectée : envoi des modifications…'); void this.sync.sync(); }
    } catch (e) {
      this.err.set(e instanceof HttpErrorResponse && e.status === 401 && typeof e.error?.error !== 'string' ? 'Adresse e-mail ou mot de passe incorrect.' : errorMessage(e));
    } finally {
      this.busy.set(false);
    }
  }
}
