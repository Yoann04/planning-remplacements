import { Injectable, inject, signal } from '@angular/core';
import { ApiService } from './api.service';

/**
 * Type d'instance, lu une fois au démarrage sur /api/health (public) : application normale ou démonstration.
 * Sur une démo : bandeau « Démo : données fictives » et adresse du compte de démo sur l'écran de connexion.
 */
@Injectable({ providedIn: 'root' })
export class Instance {
  readonly demo = signal(false);
  readonly demoEmail = signal<string | null>(null);
  readonly demoPassword = signal<string | null>(null);

  constructor() {
    inject(ApiService).health().then(h => {
      this.demo.set(!!h.demo);
      this.demoEmail.set(h.demo && h.demoEmail ? h.demoEmail : null);
      this.demoPassword.set(h.demo && h.demoEmail && h.demoPassword ? h.demoPassword : null);
    }, () => undefined);
  }
}
