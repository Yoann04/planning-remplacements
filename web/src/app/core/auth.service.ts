import { HttpClient } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { environment } from '../../environments/environment';

const KEY = environment.storageKey;
const ACCOUNT = KEY + '.compte';

/**
 * Connexion. Le jeton JWT est gardé dans localStorage (« Rester connectée ») ou sessionStorage (oublié à la fermeture).
 * L'adresse du compte est gardée à côté : elle désigne la copie locale du planning (mode hors connexion).
 *
 * Une session expirée (jeton refusé) ne déconnecte pas : l'application reste utilisable sur l'appareil,
 * les modifications attendent dans la file, et il suffit de se reconnecter (même compte) pour les envoyer.
 * Seule la déconnexion volontaire efface tout.
 */
@Injectable({ providedIn: 'root' })
export class AuthService {
  private http = inject(HttpClient);
  readonly token = signal<string | null>(read(KEY));
  // Connexions d'avant le mode hors connexion : l'adresse est lue dans le jeton (pas besoin de se reconnecter).
  readonly account = signal<string | null>(read(ACCOUNT) ?? emailOf(read(KEY)));
  /** Un compte est ouvert sur cet appareil (avec ou sans session valide). */
  readonly loggedIn = computed(() => !!this.account());
  /** Session expirée : se reconnecter pour envoyer les modifications. */
  readonly expired = computed(() => !!this.account() && !this.token());

  constructor() {
    // Garde l'adresse à côté du jeton (même stockage) : elle reste connue même quand le jeton expirera.
    const a = this.account(), t = this.token();
    if (a && t && !read(ACCOUNT)) {
      try { (localStorage.getItem(KEY) ? localStorage : sessionStorage).setItem(ACCOUNT, a); } catch { /* rien */ }
    }
  }

  async login(email: string, password: string, remember: boolean): Promise<void> {
    const em = email.trim().toLowerCase();
    const r = await firstValueFrom(this.http.post<{ token: string }>(`${environment.apiUrl}/api/login`, { email: em, password }));
    clear();
    const store = remember ? localStorage : sessionStorage;
    try { store.setItem(KEY, r.token); store.setItem(ACCOUNT, em); } catch { /* navigation privée : gardé en mémoire */ }
    this.token.set(r.token);
    this.account.set(em);
  }

  /** Jeton refusé (expiré) : on l'oublie, mais le compte et ses données restent sur l'appareil. */
  expire(): void {
    try { localStorage.removeItem(KEY); sessionStorage.removeItem(KEY); } catch { /* rien */ }
    this.token.set(null);
  }

  logout(): void {
    clear();
    this.token.set(null);
    this.account.set(null);
  }
}

/** Adresse contenue dans un jeton JWT (champ « username » de Lexik), sans vérifier la signature (le serveur le fait). */
export function emailOf(token: string | null): string | null {
  try {
    const part = token?.split('.')[1];
    if (!part) return null;
    const json = JSON.parse(decodeURIComponent(escape(atob(part.replace(/-/g, '+').replace(/_/g, '/')))));
    return typeof json.username === 'string' ? json.username.toLowerCase() : null;
  } catch { return null; }
}

function read(key: string): string | null {
  try { return localStorage.getItem(key) ?? sessionStorage.getItem(key); } catch { return null; }
}
function clear(): void {
  try { for (const s of [localStorage, sessionStorage]) { s.removeItem(KEY); s.removeItem(ACCOUNT); } } catch { /* rien */ }
}
