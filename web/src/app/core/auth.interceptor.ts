import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { catchError, throwError } from 'rxjs';
import { AuthService } from './auth.service';
import { RuleError } from './engine';

/**
 * Ajoute « Authorization: Bearer <jeton> » aux appels de l'API. Jeton refusé (expiré) : la session est marquée expirée,
 * sans rien effacer (les données et les modifications en attente restent sur l'appareil).
 */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth = inject(AuthService);
  const token = auth.token();
  const isLogin = req.url.endsWith('/api/login');
  if (token && !isLogin) req = req.clone({ setHeaders: { Authorization: `Bearer ${token}` } });
  return next(req).pipe(catchError((e: unknown) => {
    if (e instanceof HttpErrorResponse && e.status === 401 && !isLogin) auth.expire();
    return throwError(() => e);
  }));
};

/**
 * Serveur injoignable : pas de réseau (0), ou réponse « passerelle » (502, 503, 504) — c'est aussi ce que renvoie
 * le service worker quand le réseau manque. Jamais présenté comme une erreur : l'application continue sur l'appareil.
 */
export const unreachable = (e: unknown) => e instanceof HttpErrorResponse && [0, 502, 503, 504].includes(e.status);

/** Message d'erreur en français à afficher, quelle que soit l'erreur. */
export function errorMessage(e: unknown): string {
  if (e instanceof RuleError) return e.message;
  if (e instanceof HttpErrorResponse) {
    if (unreachable(e)) return 'Pas de connexion internet. Réessayez dans un instant.';
    if (typeof e.error?.error === 'string') return e.error.error;
    if (e.status === 401) return 'Votre session a expiré. Reconnectez-vous.';
  }
  return 'Une erreur est survenue. Réessayez dans un instant.';
}
