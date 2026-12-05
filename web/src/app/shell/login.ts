import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, effect, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { AuthService } from '../core/auth.service';
import { errorMessage } from '../core/auth.interceptor';
import { Instance } from '../core/instance';
import { Icon } from '../shared/icon';

/** Connexion. Pas d'inscription : le compte est créé par l'administrateur. */
@Component({
  selector: 'app-login',
  imports: [FormsModule, Icon],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { style: 'display:contents' },
  template: `
    <form class="login" (ngSubmit)="submit()" novalidate>
      <div class="logo"><app-icon name="logo" [size]="32" [stroke]="2" /></div>
      <div><h1>Mon planning</h1><p class="hs" style="margin-top:4px">Vos jours de remplacement, partout avec vous.</p></div>
      @if (instance.demoEmail(); as de) {
        <div class="democard">
          <span class="lbl">Compte de démonstration</span>
          <div class="demorow"><span class="demomail" id="demoMail">{{ de }}</span>
            <button class="btn" type="button" (click)="copy(de)">{{ copied() ? 'Copiée' : 'Copier' }}</button></div>
          <p class="hint">Mot de passe : celui fourni avec le lien de la démo. Données fictives.</p>
        </div>
      }
      <div><label for="email">Adresse e-mail</label><input id="email" name="email" type="email" inputmode="email" autocomplete="username" placeholder="prenom.nom@exemple.fr" [(ngModel)]="email"></div>
      <div><label for="pw">Mot de passe</label>
        <div class="pwf"><input id="pw" name="pw" [type]="show() ? 'text' : 'password'" autocomplete="current-password" [(ngModel)]="password">
          <button type="button" (click)="show.set(!show())">{{ show() ? 'Masquer' : 'Afficher' }}</button></div></div>
      <label class="chk"><input type="checkbox" name="remember" [(ngModel)]="remember">Rester connectée</label>
      <p class="err" role="alert">{{ err() }}</p>
      <button class="btn primary big" type="submit" [disabled]="busy()">{{ busy() ? 'Connexion…' : 'Se connecter' }}</button>
      <button class="lnk" type="button" (click)="forgot.set(true)">Mot de passe oublié ?</button>
      @if (forgot()) { <p class="hint">Demandez à Yoann de vous créer un nouveau mot de passe.</p> }
      <p class="hint">Votre compte est déjà créé pour vous.</p>
    </form>`,
})
export class Login {
  private auth = inject(AuthService);
  protected instance = inject(Instance);
  protected copied = signal(false);
  protected email = signal('');
  protected password = signal('');
  protected remember = signal(true);
  protected show = signal(false);
  protected forgot = signal(false);
  protected busy = signal(false);
  protected err = signal('');

  constructor() {
    // Démo : le champ e-mail est pré-rempli avec le compte de démo (s'il est encore vide).
    effect(() => { const de = this.instance.demoEmail(); if (de && !this.email()) this.email.set(de); });
  }

  /** Copie l'adresse du compte de démo (repli : la sélectionner pour un copier-coller manuel). */
  protected async copy(text: string): Promise<void> {
    try {
      await navigator.clipboard.writeText(text);
    } catch {
      const el = document.getElementById('demoMail'), r = document.createRange();
      if (el) { r.selectNodeContents(el); const s = getSelection(); s?.removeAllRanges(); s?.addRange(r); }
    }
    this.copied.set(true);
    setTimeout(() => this.copied.set(false), 2000);
  }

  protected async submit(): Promise<void> {
    const em = this.email().trim();
    if (!/^\S+@\S+\.\S+$/.test(em)) { this.err.set('Entrez une adresse e-mail valide.'); document.getElementById('email')?.focus(); return; }
    if (!this.password()) { this.err.set('Entrez votre mot de passe.'); document.getElementById('pw')?.focus(); return; }
    this.err.set('');
    this.busy.set(true);
    try {
      await this.auth.login(em, this.password(), this.remember());
    } catch (e) {
      const tooMany = e instanceof HttpErrorResponse && e.status === 401 && /too many/i.test(String(e.error?.message ?? ''));
      this.err.set(tooMany ? 'Trop d\'essais. Patientez 15 minutes avant de réessayer.'
        : e instanceof HttpErrorResponse && e.status === 401 ? 'Adresse e-mail ou mot de passe incorrect.' : errorMessage(e));
    } finally {
      this.busy.set(false);
    }
  }
}
