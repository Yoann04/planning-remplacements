import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { firstValueFrom } from 'rxjs';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { authInterceptor } from './auth.interceptor';
import { AuthService } from './auth.service';

/** Ancien jeton de 30 jours (avant le 15/12/2026), pour l'adresse infirmiere@exemple.fr. */
const LEGACY = 'x.' + btoa(JSON.stringify({ username: 'infirmiere@exemple.fr' })).replace(/=+$/, '') + '.y';

function setup() {
  TestBed.resetTestingModule();
  TestBed.configureTestingModule({ providers: [provideHttpClient(withInterceptors([authInterceptor])), provideHttpClientTesting()] });
  return { auth: TestBed.inject(AuthService), http: TestBed.inject(HttpClient), ctl: TestBed.inject(HttpTestingController) };
}
const flushAll = () => new Promise(r => setTimeout(r));

describe('connexion : jeton en mémoire, cookie de renouvellement', () => {
  beforeEach(() => { localStorage.clear(); sessionStorage.clear(); });
  afterEach(() => TestBed.inject(HttpTestingController).verify());

  it('après connexion : le jeton reste en mémoire, seule l’adresse est gardée sur l’appareil', async () => {
    const { auth, ctl } = setup();
    const p = auth.login(' Infirmiere@Exemple.fr ', 'une phrase assez longue', true);
    const req = ctl.expectOne('/api/login');
    expect(req.request.body).toEqual({ email: 'infirmiere@exemple.fr', password: 'une phrase assez longue', remember: true });
    req.flush({ token: 'acces' });
    await p;
    expect(auth.token()).toBe('acces');
    expect(JSON.stringify({ ...localStorage })).not.toContain('acces');
    expect(JSON.stringify({ ...sessionStorage })).not.toContain('acces');
    expect(localStorage.getItem('planning.token.compte')).toBe('infirmiere@exemple.fr');
  });

  it('session ouverte avant la mise à jour : gardée, l’ancien jeton est échangé puis effacé', async () => {
    localStorage.setItem('planning.token', LEGACY);
    const { auth, ctl } = setup();
    expect(auth.account()).toBe('infirmiere@exemple.fr');
    const p = auth.ensure();
    const req = ctl.expectOne('/api/auth/session');
    expect(req.request.headers.get('Authorization')).toBe('Bearer ' + LEGACY);
    req.flush({ token: 'acces' });
    expect(await p).toBe(true);
    expect(localStorage.getItem('planning.token')).toBeNull();
    expect(localStorage.getItem('planning.token.compte')).toBe('infirmiere@exemple.fr');
  });

  it('sans réseau : la session n’est pas déclarée terminée ; refus du serveur : terminée, mais rien n’est effacé', async () => {
    localStorage.setItem('planning.token.compte', 'infirmiere@exemple.fr');
    const { auth, ctl } = setup();
    const offline = auth.ensure();
    ctl.expectOne('/api/auth/refresh').error(new ProgressEvent('error'), { status: 0 });
    await expect(offline).rejects.toBeTruthy();
    expect([auth.ended(), auth.loggedIn()]).toEqual([false, true]);

    const refused = auth.ensure();
    ctl.expectOne('/api/auth/refresh').flush({ error: 'Session expirée : reconnectez-vous.' }, { status: 401, statusText: 'Unauthorized' });
    expect(await refused).toBe(false);
    expect([auth.ended(), auth.expired(), auth.loggedIn(), auth.account()]).toEqual([true, true, true, 'infirmiere@exemple.fr']);
  });

  it('jeton expiré pendant un appel : renouvelé une fois, puis l’appel est refait', async () => {
    localStorage.setItem('planning.token.compte', 'infirmiere@exemple.fr');
    const { auth, http, ctl } = setup();
    auth.token.set('vieux');
    const call = firstValueFrom(http.get('/api/planning'));
    const first = ctl.expectOne('/api/planning');
    expect(first.request.headers.get('Authorization')).toBe('Bearer vieux');
    first.flush({}, { status: 401, statusText: 'Unauthorized' });
    await flushAll();
    const refresh = ctl.expectOne('/api/auth/refresh');
    expect(refresh.request.headers.has('Authorization')).toBe(false); // jamais de jeton vers les routes de session
    refresh.flush({ token: 'neuf' });
    await flushAll();
    const retry = ctl.expectOne('/api/planning');
    expect(retry.request.headers.get('Authorization')).toBe('Bearer neuf');
    retry.flush({ ok: true });
    expect(await call).toEqual({ ok: true });
  });

  it('déconnexion volontaire : tout est oublié et le serveur ferme la session de cet appareil', () => {
    localStorage.setItem('planning.token.compte', 'infirmiere@exemple.fr');
    const { auth, ctl } = setup();
    auth.token.set('acces');
    auth.logout();
    ctl.expectOne('/api/auth/logout').flush(null, { status: 204, statusText: 'No Content' });
    expect([auth.token(), auth.account(), localStorage.getItem('planning.token.compte')]).toEqual([null, null, null]);
  });
});
