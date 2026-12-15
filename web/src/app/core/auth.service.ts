import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { environment } from '../../environments/environment';

/** Ancien emplacement du jeton (avant le 15/12/2026) : lu une fois pour garder la session, puis effacé. */
const LEGACY = environment.storageKey;
const ACCOUNT = environment.storageKey + '.compte';
const api = (p: string) => `${environment.apiUrl}/api${p}`;
const json = { headers: { 'Content-Type': 'application/json' } };

/**
 * Connexion (décision du 15/12/2026, voir DECISIONS.md) :
 *  - le jeton d'accès (15 minutes) reste EN MÉMOIRE, jamais sur le disque ;
 *  - la session dure grâce au cookie de renouvellement (HttpOnly : illisible par le JavaScript, géré par le navigateur) ;
 *  - l'adresse du compte est gardée sur l'appareil : elle désigne la copie locale du planning (mode hors connexion).
 * Sans réseau, on ne sait pas si la session est encore valable : l'application continue sur l'appareil, et on renouvelle
 * au retour du réseau. Seul un refus du serveur (401) termine la session ; rien n'est effacé, il suffit de se reconnecter.
 */
@Injectable({ providedIn: 'root' })
export class AuthService {
  private http = inject(HttpClient);
  readonly token = signal<string | null>(null);
  readonly account = signal<string | null>(read(ACCOUNT) ?? emailOf(read(LEGACY)));
  /** Le serveur a refusé la session (cookie expiré ou révoqué) : se reconnecter pour envoyer les modifications. */
  readonly ended = signal(false);
  readonly loggedIn = computed(() => !!this.account());
  readonly expired = computed(() => !!this.account() && this.ended());
  private renewing: Promise<boolean> | null = null;

  constructor() {
    const a = this.account();
    if (a && !read(ACCOUNT)) keep(ACCOUNT, a, !!safe(() => localStorage.getItem(LEGACY)));
  }

  async login(email: string, password: string, remember: boolean): Promise<void> {
    const em = email.trim().toLowerCase();
    const r = await firstValueFrom(this.http.post<{ token: string }>(api('/login'), { email: em, password, remember }));
    this.open(em, r.token, remember);
  }

  /** Compte créé avec une invitation : il est ouvert tout de suite sur cet appareil. */
  open(email: string, token: string, remember = true): void {
    forget();
    keep(ACCOUNT, email, remember);
    this.account.set(email);
    this.token.set(token);
    this.ended.set(false);
  }

  /**
   * Jeton d'accès valable, en le renouvelant si besoin (un seul renouvellement à la fois).
   * Renvoie false si la session est terminée ; une coupure de réseau remonte en erreur (on réessaiera plus tard).
   */
  ensure(): Promise<boolean> {
    if (this.token()) return Promise.resolve(true);
    if (!this.account() || this.ended()) return Promise.resolve(false);
    return this.renew();
  }

  /** Nouveau jeton d'accès à partir du cookie (ou, une seule fois, de l'ancien jeton de 30 jours). */
  renew(): Promise<boolean> {
    return (this.renewing ??= this.doRenew().finally(() => (this.renewing = null)));
  }

  private async doRenew(): Promise<boolean> {
    const legacy = read(LEGACY);
    try {
      const r = legacy
        ? await firstValueFrom(this.http.post<{ token: string }>(api('/auth/session'), {}, { headers: { ...json.headers, Authorization: `Bearer ${legacy}` } }))
        : await firstValueFrom(this.http.post<{ token: string }>(api('/auth/refresh'), {}, json));
      if (legacy) safe(() => { localStorage.removeItem(LEGACY); sessionStorage.removeItem(LEGACY); });
      this.token.set(r.token);
      this.ended.set(false);
      return true;
    } catch (e) {
      if (e instanceof HttpErrorResponse && e.status === 401) {
        if (legacy) { safe(() => { localStorage.removeItem(LEGACY); sessionStorage.removeItem(LEGACY); }); return this.doRenew(); }
        this.token.set(null);
        this.ended.set(true);
        return false;
      }
      throw e; // pas de réseau : rien n'est décidé
    }
  }

  /** Jeton d'accès refusé : on tente un renouvellement avant de conclure. */
  expire(): void {
    this.token.set(null);
  }

  /** Déconnexion volontaire de cet appareil (la copie locale est effacée par l'application). */
  logout(): void {
    void firstValueFrom(this.http.post(api('/auth/logout'), {}, json)).catch(() => undefined);
    forget();
    this.token.set(null);
    this.account.set(null);
    this.ended.set(false);
  }

  /** Toutes les sessions du compte, sur tous les appareils. */
  async logoutEverywhere(): Promise<void> {
    await firstValueFrom(this.http.post(api('/auth/logout-all'), {}, json));
    this.logout();
  }
}

/** Adresse contenue dans un ancien jeton JWT (champ « username » de Lexik), sans vérifier la signature (le serveur le fait). */
export function emailOf(token: string | null): string | null {
  try {
    const part = token?.split('.')[1];
    if (!part) return null;
    const j = JSON.parse(decodeURIComponent(escape(atob(part.replace(/-/g, '+').replace(/_/g, '/')))));
    return typeof j.username === 'string' ? j.username.toLowerCase() : null;
  } catch { return null; }
}

function safe<T>(f: () => T): T | undefined {
  try { return f(); } catch { return undefined; }
}
function read(key: string): string | null {
  return safe(() => localStorage.getItem(key) ?? sessionStorage.getItem(key)) ?? null;
}
function keep(key: string, value: string, remember: boolean): void {
  safe(() => (remember ? localStorage : sessionStorage).setItem(key, value));
}
function forget(): void {
  safe(() => { for (const s of [localStorage, sessionStorage]) { s.removeItem(LEGACY); s.removeItem(ACCOUNT); } });
}
