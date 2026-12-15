import { HttpContextToken, HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { catchError, from, switchMap, throwError } from 'rxjs';
import { AuthService } from './auth.service';
import { RuleError } from './engine';

/** Routes sans jeton d'accès : connexion, et session / compte sans être connectée. */
const PUBLIC = /\/api\/(login|auth\/(refresh|logout|session|invitation|signup|forgot|reset|verify))$/;
const RETRIED = new HttpContextToken(() => false);

/**
 * Ajoute « Authorization: Bearer <jeton> » aux appels de l'API. Jeton refusé (expiré au bout de 15 minutes) :
 * renouvellement par le cookie puis nouvel essai, une seule fois. Si la session est vraiment terminée, l'erreur remonte
 * (session expirée, rien n'est effacé). Une coupure de réseau n'est jamais une fin de session.
 */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth = inject(AuthService);
  if (PUBLIC.test(req.url.split('?')[0])) return next(req);
  const token = auth.token();
  const sent = token ? req.clone({ setHeaders: { Authorization: `Bearer ${token}` } }) : req;
  return next(sent).pipe(catchError((e: unknown) => {
    if (!(e instanceof HttpErrorResponse) || e.status !== 401 || req.context.get(RETRIED)) return throwError(() => e);
    auth.expire();
    return from(auth.renew()).pipe(switchMap(ok => {
      const t = auth.token();
      return ok && t ? next(req.clone({ setHeaders: { Authorization: `Bearer ${t}` }, context: req.context.set(RETRIED, true) })) : throwError(() => e);
    }));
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
    if (e.status === 429) return 'Trop de demandes. Réessayez dans quelques minutes.';
  }
  return 'Une erreur est survenue. Réessayez dans un instant.';
}
