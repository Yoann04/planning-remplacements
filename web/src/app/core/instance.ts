import { Injectable, inject, signal } from '@angular/core';
import { environment } from '../../environments/environment';
import { ApiService } from './api.service';

const KEY = environment.storageKey + '.instance';

/**
 * Type d'instance, lu au démarrage sur /api/health (public) : application normale ou démonstration.
 * Sur une démo : bandeau « Démo : données fictives » et adresse du compte de démo sur l'écran de connexion.
 * Le type est gardé sur l'appareil pour que le bandeau reste affiché sans réseau.
 */
@Injectable({ providedIn: 'root' })
export class Instance {
  readonly demo = signal(remembered());
  readonly demoEmail = signal<string | null>(null);
  readonly demoPassword = signal<string | null>(null);
  /** Les e-mails de compte partent-ils ? Sinon « Mot de passe oublié » renvoie vers l'administrateur. */
  readonly accountEmails = signal(false);

  constructor() {
    inject(ApiService).health().then(h => {
      this.demo.set(!!h.demo);
      this.demoEmail.set(h.demo && h.demoEmail ? h.demoEmail : null);
      this.demoPassword.set(h.demo && h.demoEmail && h.demoPassword ? h.demoPassword : null);
      this.accountEmails.set(!!h.accountEmails);
      try { localStorage.setItem(KEY, h.demo ? 'demo' : 'app'); } catch { /* rien */ }
    }, () => undefined);
  }
}

function remembered(): boolean {
  try { return localStorage.getItem(KEY) === 'demo'; } catch { return false; }
}
