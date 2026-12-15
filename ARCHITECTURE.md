# Architecture

Ce document est écrit pour être raconté en entretien : chaque choix a sa raison.

## Vue d'ensemble

```
iPhone (Safari / écran d'accueil)
  └─ Front Angular (PWA)  ──  HTTPS, JSON, en-tête Authorization: Bearer <JWT>  ──▶  API Symfony  ──▶  MySQL / MariaDB
       copie du planning sur l'appareil (IndexedDB)                                  règles métier, sécurité,
       + file des modifications à envoyer                                            synchronisation, annulation
       mêmes règles que le serveur (fonctionne sans réseau)
```

Une seule utilisatrice au départ, quelques centaines de jours par an : le volume est minuscule. L'architecture vise
la **simplicité** et la **justesse des règles**, pas la montée en charge.

## API (Symfony 7.4 LTS)

### Couches

| Dossier | Rôle |
|---|---|
| `Entity/` | Modèle Doctrine : `User`, `Cabinet`, `Nurse`, `WorkDay`, `Rest`, `Note`, `PersonalEvent`, `SchoolHoliday`, `UndoLog`. Chaque ligne métier a un `owner`. |
| `Enum/` | `Slot` (full / am / pm, avec `value()` = 1 pour les trois et `overlaps()`), `NoteScope`, `VacationZone`. |
| `Dto/` | Corps de requête typés et validés (`#[MapRequestPayload]` + contraintes Validator, messages en français). |
| `Controller/` | Fins : lisent l'utilisateur connecté, appellent un service, renvoient du JSON. |
| `Service/` | Les règles : `PlanningService` (jours et repos), `CabinetService`, `NoteService`, `EventService` (rendez-vous perso), `StatsService`, `UndoService`, `PlanningSnapshot`. |
| `Repository/` | Requêtes, toujours filtrées par propriétaire (`findOwned`). |
| `EventSubscriber/ApiExceptionSubscriber` | Toute erreur `/api` devient `{"error": "message en français"}` avec le bon code (422, 404…). |
| `Command/` | `app:invite`, `app:user:create`, `app:user:list`, `app:user:disable`, `app:user:delete` (administration, sans accès au contenu des plannings), `app:holidays:import`, `app:contracts:remind` (e-mails de fin de contrat, tâche quotidienne), `app:demo:seed` / `app:demo:reset` (instance de démo seulement, `APP_DEMO=1`). |
| `Sync/` | Mode hors connexion : `SyncService` (opérations envoyées par les appareils, changements depuis un numéro), `SyncListener` (numéros d'ordre, traces de suppression). |
| `Security/`, `Account/` | Connexion et jetons (`TokenService`, `JwtListener`, `LoginHandler`, `PasswordPolicy`), comptes (`AccountService`, `AccountMailer`). |
| `Doctrine/`, `Http/`, `Logging/` | Filtre de propriétaire, en-têtes de sécurité, masquage des journaux. |

### Règles métier (dans `PlanningService`)

- Journée = 1, demi-journée = 1 (depuis le 07/12/2026) : les compteurs sont toujours des nombres entiers. Deux demi-journées dans deux cabinets le même jour = 2. Le créneau (`full` / `am` / `pm`) reste enregistré tel quel : il sert aux chevauchements et à l'affichage, plus au calcul. Côté front, `slotValue()` (rules.ts) applique la même règle. Plusieurs cabinets / infirmières le même jour : autorisé.
- `Slot::overlaps()` : la journée chevauche tout, une demi-journée chevauche la même demi-journée. **Toute la logique repos / cabinet repose sur cette seule fonction.**
- Ajouter un cabinet qui chevauche un repos **retire le repos** (et l'annulation le remet).
- Ajouter un repos sur une période déjà occupée est **refusé** (422, message affiché tel quel).
- Si le cabinet a des infirmières, il faut en choisir une ; elle doit appartenir à ce cabinet.
- Supprimer une infirmière garde ses jours, « sans infirmière indiquée ».
- **Cabinet en veille** (`Cabinet::active = false`, remplacement terminé) : il ne reçoit plus de nouveau jour (422), y compris
  en y déplaçant un jour d'un autre cabinet ; ses jours déjà placés restent modifiables et supprimables, et comptent toujours
  dans les compteurs. Mise en veille et réactivation par `PUT /api/cabinets/{id}/active`, annulables. Rien n'est supprimé.
- **Fin de contrat** (`Nurse::contractEnd`, facultative) : `PUT /api/nurses/{id}/contract`, annulable. Rappel 5 jours avant :
  dans l'application (front) et par e-mail (`app:contracts:remind`, une fois par date de fin grâce à `contractRemindedFor`).
- **Rendez-vous perso** (`PersonalEvent` : date, journée / matin / après-midi, texte, « RDV perso » par défaut) : simple information.
  Plusieurs par jour, aucune interaction avec les jours de cabinet ni les repos (rien n'est refusé ni retiré), hors compteurs.
  `POST /api/events` (plusieurs dates), `PUT` / `DELETE /api/events/{id}`, tous annulables.

### Annuler (après chaque modification)

Chaque modification enregistre dans `UndoLog` la liste des **opérations inverses** : `delete` (supprimer ce qu'on a créé)
ou `put` (remettre une ligne dans l'état noté). `POST /api/undo/{id}` les rejoue dans une transaction.
Les identifiants sont des **UUID v7 générés par le serveur** : une ligne supprimée revient avec le même identifiant.
Supprimer un cabinet note le cabinet, ses infirmières, ses jours et ses pense-bêtes : l'annulation remet tout à l'identique (testé).
Une seule exception : « Enregistrer le cabinet » (nom, couleur, infirmières, pense-bêtes envoyés en bloc) n'est pas annulable ;
la mise en veille, elle, l'est.

### Hors connexion (synchronisation)

L'application est **« locale d'abord »** : l'écran lit et écrit toujours la copie de l'appareil ; l'envoi au serveur se
fait en arrière-plan. Une infirmière sans réseau dans un cabinet consulte et modifie son planning normalement.

```
 toucher ─▶ Actions ─▶ LocalApi ─▶ moteur (engine.ts) ─▶ opérations ─▶ file d'envoi (IndexedDB)
                                    mêmes règles               │                │
 écran ◀── vue = copie du serveur + file (buildView) ◀─────────┘                │ dès que le réseau revient
                                                                                ▼
            GET /api/sync/changes?since=rev ◀── copie du serveur ◀── POST /api/sync {ops}
            (ce qui a changé, suppressions comprises)                (une opération = une ligne : put / delete)
```

- **Une opération = une ligne** : `{opId, at, type, action: put|delete, id, data}`. Le moteur du front traduit chaque geste
  (ajouter des jours, enregistrer un cabinet…) en opérations, avec les **mêmes règles** que `PlanningService` ; le serveur
  les **revérifie toutes** (`Sync\SyncService`) : il reste l'autorité.
- **Identifiants créés sur l'appareil** (UUID v7) : le serveur garde l'identifiant proposé et **refuse celui d'un autre compte**
  (« Identifiant déjà utilisé », sans rien révéler).
- **Idempotence** : chaque opération a un `opId` ; une opération déjà traitée (réponse perdue, renvoi) répond `already`
  sans rien refaire (`SyncOp`, gardées 30 jours).
- **Ordre des changements** : chaque ligne créée, modifiée ou supprimée reçoit un numéro `rev`, propre au compte et croissant
  (`SyncListener`, attribué en SQL sous verrou de la ligne du compte). `GET /api/sync/changes?since=N` renvoie, par pages, tout
  ce qui a un `rev` supérieur : jamais d'oubli ni de doublon, même si deux modifications tombent à la même milliseconde.
- **Suppressions** : la ligne est vraiment supprimée et laisse une **trace** (`Tombstone` : type et identifiant, aucun contenu)
  pour que les autres appareils l'apprennent. Une ligne qui revient (Annuler) efface sa trace. Traces purgées après 180 jours ;
  un appareil plus en retard reçoit `{reset: true}` et recharge tout.
- **Conflits** : par ligne, **la dernière modification gagne**, d'après l'heure de l'appareil (`updated_at`, à la seconde ;
  une heure dans le futur est ramenée à celle du serveur). Une modification plus ancienne que la version du serveur répond
  `superseded`. Les règles du planning priment toujours : une opération qui ne les respecte plus (repos sur un jour où un
  cabinet a été ajouté ailleurs, cabinet passé en veille…) répond `rejected` avec le message habituel. **Elle n'est jamais
  jetée en silence** : l'appareil la garde « à revoir » (écran « Modifications à revoir » : voir le jour, réessayer, abandonner).
- **Annuler** fonctionne sans réseau : ce qui n'est pas encore parti est retiré de la file ; ce qui est déjà parti est défait
  par l'opération inverse (état d'avant de chaque ligne touchée, calculé par `inverseOps()`). Les anciennes routes gardent
  leur annulation côté serveur (`UndoLog`) pour les versions de l'application encore en cache.
- **Compteurs** de « Mon activité » calculés sur l'appareil (`stats.ts`), avec les mêmes résultats que `StatsService` :
  les deux sont testés sur les mêmes cas (`shared/regles-cas.json`).
- **Connexion** : une coupure ou un jeton expiré ne déconnecte jamais et n'efface rien. La session expirée se signale
  (« Reconnectez-vous pour envoyer… ») ; la file attend. Seule la déconnexion volontaire efface la copie locale, avec un
  avertissement s'il reste des modifications non envoyées.
- **Réseau** : une coupure n'est jamais une erreur. Nouvel essai 5 s, 10 s, 20 s… jusqu'à 5 min ; envoi immédiat au retour
  du réseau, au retour de l'application au premier plan, et nouveautés demandées toutes les 5 minutes.
- **Heures en UTC** dans la base (le noyau fixe le fuseau de PHP à UTC) : indispensable pour comparer l'heure d'un appareil à
  celle du serveur. « Aujourd'hui » reste calculé dans le fuseau de l'utilisatrice.

### Réponse des modifications

(Routes classiques, encore utilisées par les versions de l'application en cache avant le 15/12.)
Chaque modification renvoie son résultat **et le planning complet** (`PlanningSnapshot`, avec son numéro `rev`). Le front n'a jamais à
deviner l'état du serveur : un seul aller-retour, aucune désynchronisation possible. C'est raisonnable parce que le volume est faible
(environ 250 jours par an) ; avec beaucoup de données on renverrait seulement ce qui a changé.

### Sécurité

État détaillé point par point, tests associés et limites : [`docs/SECURITE.md`](docs/SECURITE.md).

- **Connexion** (`Security/`) : `POST /api/login` → jeton d'accès **JWT RS256 de 15 minutes** (gardé en mémoire par
  l'application) + **cookie de renouvellement** HttpOnly, Secure, SameSite=Strict, limité à `/api/auth`, dont seule
  l'empreinte est en base (`RefreshToken`), renouvelé à chaque usage avec détection de réutilisation (`TokenService`).
  Chaque jeton porte la **version des jetons** du compte (`JwtListener`) : l'augmenter coupe toutes les sessions
  (« Se déconnecter de tous les appareils », mot de passe changé, compte désactivé).
- **Comptes** (`Account/`) : inscription **par invitation** seulement, mot de passe oublié, vérification et changement
  d'adresse (jetons à usage unique `AccountToken`, hachés, expirants), export JSON, suppression totale. E-mails de compte
  par un transport séparé, désactivés par défaut (`ACCOUNT_EMAILS`).
- **Mots de passe** : hachage `auto` de Symfony (bcrypt aujourd'hui), 12 caractères au moins, mots de passe courants
  refusés (`PasswordPolicy`, liste locale). 5 essais ratés / 15 min par adresse et par IP, même message si le compte n'existe pas.
- **Cloisonnement** à deux niveaux : `findOwned($user, $id)` dans chaque route, **et** un filtre Doctrine (`Doctrine\OwnerFilter`)
  activé pour toute requête HTTP authentifiée, qui ajoute `owner_id = compte connecté` à toute lecture. Un identifiant d'un
  autre compte se comporte comme inexistant. `IsolationTest` essaie chaque route de l'API et échoue si une route est oubliée.
- **Administration** : commandes `app:invite`, `app:user:list`, `app:user:disable`, `app:user:delete`. **Confidentialité par
  conception** : aucune commande ni aucun écran ne permet à l'administrateur de voir le planning d'une autre personne
  (seulement l'adresse, la date de création et l'état du compte) ; les commandes tournent sans le filtre de propriétaire
  mais n'affichent aucun contenu.
- **Validation côté serveur** de toutes les entrées (formats, longueurs, choix stricts, dates entre 2000 et 2100) ;
  propriétaire, identifiants et statut imposés par le serveur.
- **HTTP** (`Http\SecurityHeaders`, une seule source) : CSP stricte sans script en ligne, HSTS, `nosniff`, `no-referrer`,
  `Permissions-Policy`, pas d'affichage dans un cadre, `Cache-Control: no-store` sur l'API ; HTTPS obligatoire
  (`.htaccess`) ; CORS fermé hors développement ; erreurs neutres en français ; 300 requêtes / min / IP sur l'API.
- **Journaux** (`Logging\RedactProcessor`, Monolog) : sécurité 180 jours, erreurs 30 jours, sans mot de passe, jeton ni
  contenu saisi.
- **Secrets hors de git** : `.env.local` et clés `config/jwt/*.pem` ignorés, modèle `api/.env.example`, historique vérifié
  par gitleaks ; sauvegarde / restauration par `bin/backup` et `bin/restore`.

### Base de données

Migration MySQL / MariaDB (`migrations/Version20261113000000.php`). Index `(owner_id, date)` sur les jours, contrainte d'unicité
`(owner_id, date)` sur les repos (un seul repos par jour). Les suppressions en cascade sont faites explicitement dans le code
(en plus des clés étrangères) pour se comporter pareil sur SQLite, utilisé par les tests.

## Front (Angular 22)

### Organisation

| Dossier | Rôle |
|---|---|
| `core/dates.ts`, `holidays.ts`, `rules.ts`, `swipe.ts` | **Fonctions pures** : dates en français, jours fériés (calcul de Pâques), vacances par zone, règles de chevauchement, compteurs, pense-bêtes d'un cabinet, choix d'ajout (sans les cabinets en veille), légende, décision du balayage. Testées avec Vitest. |
| `core/engine.ts` | **Moteur hors connexion** (fonctions pures) : chaque geste → opérations sur une ligne, mêmes règles que l'API ; vue = copie du serveur + file ; opérations inverses pour « Annuler ». |
| `core/sync.service.ts` + `local-db.ts` | Copie locale (IndexedDB), file d'envoi, synchronisation en arrière-plan, nouvel essai progressif, état (hors connexion, en attente, à revoir). |
| `core/local-api.ts` | Mêmes méthodes que les modifications d'`api.service.ts`, appliquées sur l'appareil. |
| `core/stats.ts` | Compteurs de « Mon activité » (même calcul que `StatsService`). |
| `core/api.service.ts` | Un appel HTTP par route de l'API. |
| `core/auth.service.ts` + `auth.interceptor.ts` | Jeton d'accès **en mémoire**, renouvelé par le cookie (une fois, puis nouvel essai de l'appel) ; adresse du compte gardée sur l'appareil ; anciennes sessions reprises ; coupure réseau ≠ fin de session. |
| `core/account.service.ts` | Compte : invitation, mot de passe, adresse, export, suppression (réseau obligatoire). |
| `core/planning.store.ts` | Le planning (la vue de `SyncService`) en **signaux** + index par date ; `run()` affiche le message avec « Annuler ». |
| `core/ui.state.ts` | L'état de l'écran (onglet, vue, jour courant, sélection, fenêtre ouverte, « Retour »). Aucune donnée métier. |
| `core/actions.ts` | Les actions de l'utilisatrice et **tous les messages en français**, au même endroit. |
| `calendar/`, `activity/`, `sheets/`, `shell/`, `shared/` | Composants d'affichage, `OnPush`, sans logique métier. |

### Choix techniques

- **Signaux sans zone.js** : l'affichage se met à jour exactement quand une donnée change ; pas de magie de détection.
- **Pas de routeur** : l'application est un seul écran avec des vues et des fenêtres, comme le prototype ; « Retour » est géré dans `UiState`.
- **Styles du prototype repris tels quels** (`styles.css`) : le prototype validé fait foi, on n'a pas réinterprété le design. Thème clair / sombre automatique.
- **« Mon activité »** calcule ses compteurs sur l'appareil (`computeStats`, même calcul que `/api/stats`, vérifié sur des cas communs) : ils fonctionnent sans réseau.
- **Glisser pour sélectionner** (mode « Ajouter des jours ») : évènements *pointer* + `setPointerCapture` + `elementFromPoint`, `touch-action: none` sur la grille. **Jamais testé sur un vrai iPhone** : à vérifier à l'étape 4.
- **Rendez-vous perso** : choix « RDV perso » à côté de « Repos voulu » partout où l'on ajoute (mode ajout, fenêtre d'ajout,
  « Ajouter un cabinet » de la vue jour). Repère : ligne fuchsia en haut des cases (mois, semaine, année ; moitié gauche = matin,
  droite = après-midi, fonction pure `eventLine()`). Toucher une case qui en a un affiche un avertissement à valider avec « OK »
  (`UiState.notify`), puis le geste continue normalement ; en glissant sur plusieurs jours, un seul avertissement liste les jours.
- **Balayer pour changer de période** (calendrier) : `touchstart` / `touchend` sur la zone qui défile, décision dans
  `swipeStep()` (60 px minimum, geste nettement horizontal, 20 px de bord laissés au geste « retour » d'iOS, ignoré en mode
  ajout, avec une fenêtre ouverte et dans « Mon activité »). `touch-action: pan-y pinch-zoom` laisse au navigateur le défilement
  vertical et le zoom. Même effet que les flèches. **À vérifier sur un vrai iPhone.**
- **Animation « cube qui roule »** (`core/page-turn.ts`, flèches et balayage du calendrier) : une copie figée de la page
  actuelle et la nouvelle page sont deux faces d'un cube qui tourne (Web Animations, 380 ms). Pas d'animation dans
  « Mon activité », avec le réglage « réduire les animations », ni si une animation est déjà en cours ; la copie est
  toujours retirée (fin d'animation ou, par sécurité, après 680 ms).
- **Mises à jour de l'application installée** (`core/app-update.ts`) : quand le service worker a téléchargé une nouvelle version, un bandeau « Nouvelle version disponible · Mettre à jour » s'affiche ; l'utilisatrice choisit quand recharger (jamais au milieu d'une saisie). Vérification à l'ouverture, au retour au premier plan (iPhone) et toutes les 30 minutes.
- **PWA** : manifeste, icônes, service worker Angular (application gardée sur l'appareil, polices comprises : elle s'ouvre sans réseau). Les données ne passent pas par le cache du service worker (`/api` exclu) mais par la copie locale (IndexedDB, voir « Hors connexion »). Une réponse 504 du service worker (réseau absent) est traitée comme « hors connexion », jamais comme une erreur.

## Tests

- API : 102 tests PHPUnit (fonctionnels via HTTP + unitaires), base SQLite recréée à chaque lancement, horloge figée au 15/11/2026 pour tester « faits / prévus ». `SyncTest` couvre la synchronisation (idempotence, dernière modification gagnante, traces de suppression, refus expliqués, pages, purge, isolation entre comptes).
  La migration elle-même est vérifiée à la main sur MySQL (les tests construisent le schéma depuis les entités).
- Sécurité : `IsolationTest` (chaque route), `SessionTest`, `AccountTest`, `ValidationTest`, `SecurityHeadersTest`, `LoggingTest`.
- Front : 66 tests Vitest : session (`auth.service.spec.ts`), fonctions pures, moteur hors connexion (`engine.spec.ts`), file d'envoi face à un faux serveur (`sync.service.spec.ts` : sans réseau, relance de l'application, coupure pendant l'envoi, refus, Annuler, deux appareils, session expirée).
- Mêmes cas de calcul des deux côtés : `shared/regles-cas.json` (`RulesParityTest.php`, `stats.spec.ts`).
- Essais de bout en bout dans le navigateur, serveur arrêté : voir `docs/tests-hors-connexion.md`.
