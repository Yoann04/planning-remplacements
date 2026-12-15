import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { environment } from '../../environments/environment';
import { AuthService } from './auth.service';

const api = (p: string) => `${environment.apiUrl}/api${p}`;

/** Compte : invitation, mot de passe, adresse, export, suppression. Réseau obligatoire (jamais en file d'attente). */
@Injectable({ providedIn: 'root' })
export class AccountService {
  private http = inject(HttpClient);
  private auth = inject(AuthService);

  invitation = (token: string) => firstValueFrom(this.http.post<{ email: string | null }>(api('/auth/invitation'), { token }));

  async signup(token: string, email: string, password: string, remember: boolean): Promise<void> {
    const r = await firstValueFrom(this.http.post<{ token: string; email: string }>(api('/auth/signup'), { token, email: email.trim().toLowerCase(), password, remember }));
    this.auth.open(r.email, r.token, remember);
  }

  forgot = (email: string) => firstValueFrom(this.http.post<{ message: string }>(api('/auth/forgot'), { email: email.trim().toLowerCase() }));
  reset = (token: string, password: string) => firstValueFrom(this.http.post<{ message: string }>(api('/auth/reset'), { token, password }));
  verify = (token: string) => firstValueFrom(this.http.post<{ email: string }>(api('/auth/verify'), { token }));
  me = () => firstValueFrom(this.http.get<{ email: string; verified: boolean; pendingEmail: string | null; createdAt: string }>(api('/me')));

  /** Nouveau mot de passe : cet appareil reste connecté (nouveau jeton), les autres devront se reconnecter. */
  async changePassword(current: string, password: string): Promise<string> {
    const r = await firstValueFrom(this.http.put<{ token: string; message: string }>(api('/me/password'), { current, password }));
    this.auth.token.set(r.token);
    return r.message;
  }

  changeEmail = (current: string, email: string) => firstValueFrom(this.http.put<{ message: string }>(api('/me/email'), { current, email }));

  /** Télécharge le fichier JSON de toutes ses données. */
  async download(): Promise<void> {
    const blob = await firstValueFrom(this.http.get(api('/me/export'), { responseType: 'blob' }));
    const url = URL.createObjectURL(blob);
    const a = Object.assign(document.createElement('a'), { href: url, download: `mon-planning-${new Date().toISOString().slice(0, 10)}.json` });
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  async deleteAccount(current: string): Promise<void> {
    await firstValueFrom(this.http.delete(api('/me'), { body: { current } }));
  }
}

/** Lien reçu (invitation, nouveau mot de passe, vérification) : jeton placé après « # », jamais envoyé au serveur dans l'adresse. */
export type Entry = { type: 'invitation' | 'reinitialiser' | 'verifier'; token: string };

export function readEntry(hash: string): Entry | null {
  const m = /^#(invitation|reinitialiser|verifier)=([0-9a-f]{64})$/.exec(hash);
  return m ? { type: m[1] as Entry['type'], token: m[2] } : null;
}
