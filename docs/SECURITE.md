# Sécurité — état des lieux

Dernière mise à jour : **15/12/2026**. Document à jour à chaque changement de sécurité ; il peut être présenté en entretien.

**Contexte.** Application de planning pour infirmières remplaçantes : jours de travail, cabinets, prénoms d'infirmières
remplacées, repos, rendez-vous perso, pense-bêtes. **Aucune donnée de santé** n'est demandée (rappel affiché à chaque
pense-bête). Une seule utilisatrice aujourd'hui ; ce travail prépare l'ouverture à d'autres **dans le code uniquement** :
l'hébergement (AlwaysData, offre gratuite) n'a pas changé et aucun e-mail de compte n'est envoyé en production.

**Grille de contrôle.** Les points ci-dessous suivent la spécification de Yoann (B1 à B10), rapprochés de
l'[OWASP ASVS 4.0, niveau 1](https://owasp.org/www-project-application-security-verification-standard/) et du
[Top 10 OWASP 2021](https://owasp.org/Top10/). État : ✅ fait et testé · 🟡 partiel · ⬜ à faire · ⚖️ relève d'une décision ou
d'un avis juridique. Vérification complète en une commande : `scripts/verifier.sh` (la même tourne sur GitHub à chaque envoi).

## Tableau

| # | Point | État | Comment | Test associé |
|---|---|---|---|---|
| B1 | Isolation entre comptes, chaque route | ✅ | Toute lecture passe par le propriétaire (`findOwned`) **et** un filtre Doctrine central (`OwnerFilter`) ajoute `owner_id = compte connecté` à toute requête pendant une requête HTTP : même une requête oubliée ne peut pas renvoyer les données d'un autre compte. Identifiants étrangers refusés sans rien révéler (404 / « Identifiant déjà utilisé »). | `IsolationTest` : une tentative par route de l'API, et **échec si une nouvelle route n'est pas couverte** ; filtre testé sur une requête sans condition. `SyncTest::testIsolationBetweenAccounts`. |
| B1 | Identifiants proposés par l'appareil (hors connexion) | ✅ | Acceptés seulement s'ils sont libres ; un identifiant d'un autre compte (ligne ou opération) est refusé. Les anciennes routes ne reprennent plus l'identifiant envoyé pour une nouvelle infirmière (risque trouvé pendant la revue). | `SyncTest`, `IsolationTest` (`POST /api/cabinets` avec des identifiants de A). |
| B2 | Limitation des essais de connexion | ✅ | 5 essais ratés en 15 minutes par adresse et par IP (Symfony), réponse 429 en français. **Même message** pour un mauvais mot de passe et une adresse inconnue. | `AuthTest` (429, messages identiques). |
| B2 | Hachage des mots de passe | ✅ | Symfony `auto` (bcrypt coût 13 aujourd'hui), re-haché à la connexion si l'algorithme recommandé change. | `AuthTest::testPasswordIsStoredHashed`. |
| B2 | Règles de mot de passe | ✅ | 12 caractères au moins, pas de règle de composition, refus des mots de passe très courants (liste locale `config/mots-de-passe-courants.txt`, aucun service extérieur interrogé), trop répétitifs ou contenant l'adresse. Même règle partout (inscription, changement, réinitialisation, `app:user:create`). Les mots de passe existants ne sont pas revérifiés. | `AccountTest` (inscription, réinitialisation, commande). |
| B2 | Jetons (accès + renouvellement) | ✅ | Jeton d'accès JWT RS256 de **15 minutes**, gardé **en mémoire** (plus dans `localStorage`). Session tenue par un **cookie HttpOnly, Secure, SameSite=Strict**, limité aux routes `/api/auth`, dont seule l'empreinte SHA-256 est en base ; **rotation** à chaque usage, **détection de réutilisation** (vol probable → toutes les sessions de l'appareil fermées) avec tolérance pour une réponse perdue. 60 jours avec « Rester connectée », sinon fermeture du navigateur (24 h au plus). Décision et compromis : `DECISIONS.md` (15/12/2026). | `SessionTest` (10 tests), `auth.service.spec.ts`. |
| B2 | Révocation, « Se déconnecter de tous les appareils » | ✅ | Version des jetons par compte, écrite dans chaque jeton d'accès et vérifiée à chaque appel : l'augmenter (déconnexion générale, changement ou réinitialisation du mot de passe, compte désactivé) invalide tout de suite tous les jetons et cookies. | `SessionTest::testLogoutEverywhereRevokesAllTokens`, `AccountTest`. |
| B3 | Inscription par invitation uniquement | ✅ | Pas d'inscription publique. `app:invite [adresse] [--jours=7]` crée un lien à usage unique, haché en base, expirant ; avec une adresse, le compte ne peut être créé qu'avec elle. | `AccountTest` (usage unique, expiration, adresse imposée). |
| B3 | Mot de passe oublié | ✅ (désactivé en production) | Jeton à usage unique, haché, **1 heure**, une nouvelle demande annule la précédente ; même réponse que l'adresse existe ou non ; seulement pour une adresse vérifiée ; toutes les sessions fermées après. **Aucun e-mail de compte n'est envoyé en production** (`ACCOUNT_EMAILS=0`) : l'application dit alors de demander à l'administrateur. En local : transport de test (`fichier://defaut`, messages dans `var/mails/`). | `AccountTest` (avec et sans envoi). |
| B3 | Vérification de l'adresse | 🟡 | Lien à usage unique (48 h). Une invitation adressée à une adresse précise vaut vérification (l'administrateur l'a choisie) ; une invitation « ouverte » demande la vérification par e-mail. **Une adresse non vérifiée n'empêche pas d'utiliser l'application** (seulement le mot de passe oublié) : à durcir quand les e-mails seront activés. | `AccountTest::testInvitationExpiresAndOpenInvitationNeedsAVerifiedAddress`. |
| B3 | Suppression du compte | ✅ | Depuis les réglages, en trois temps, mot de passe redemandé ; supprime **réellement** toutes les lignes du compte (11 tables), sur le serveur et sur l'appareil ; `app:user:delete` pour l'administrateur (adresse à retaper). | `AccountTest::testDeletingTheAccountReallyDeletesEverythingAndOnlyHers` (compte table par table, l'autre compte intact) ; essai dans le navigateur. |
| B3 | Export de ses données | ✅ | « Télécharger mes données » : fichier JSON lisible (compte, cabinets, infirmières, jours, repos, pense-bêtes, rendez-vous), sans mot de passe ni jeton. | `AccountTest::testExportContainsAllHerDataAndNoSecret`. |
| B3 | Changement de mot de passe / d'adresse | ✅ | Mot de passe actuel redemandé. Nouveau mot de passe : cet appareil reste connecté, les autres non. Nouvelle adresse : active seulement après le clic sur le lien envoyé à cette adresse (donc indisponible tant que les e-mails sont désactivés). | `AccountTest`. |
| B3 | Adresse unique et normalisée | ✅ | Espaces retirés, minuscules, contrainte d'unicité en base. (Pas de normalisation Unicode avancée : à revoir si des adresses internationalisées apparaissent.) | `AccountTest` (« Deja@Exemple.fr »). |
| B4 | Validation des entrées | ✅ | Types, longueurs (noms 80, pense-bêtes 500, textes 80), formats (couleurs `#RRGGBB`, initiales), **dates entre 2000 et 2100**, choix stricts (`full`/`am`/`pm`, portées, zones), 400 jours au plus par envoi. Propriétaire, identifiants et statut imposés par le serveur. Mêmes contrôles dans la synchronisation hors connexion. | `ValidationTest`, `SyncTest`. |
| B4 | Pas de données de santé | 🟡 ⚖️ | Rappel sous chaque champ de pense-bête ; rien d'autre n'est techniquement possible (texte libre). À reprendre dans les conditions d'utilisation (gabarit prêt). | — |
| B4 | Échappement à l'affichage (XSS) | ✅ | Angular affiche tout texte comme du texte (aucun `innerHTML` dans le code) ; politique de contenu stricte en plus. | `ValidationTest::testTextIsStoredAsTextNeverInterpreted`, `SecurityHeadersTest`. |
| B5 | HTTPS, HSTS | ✅ | Redirection vers HTTPS et HSTS (1 an, sans « preload » pour rester réversible) dans `api/public/.htaccess` ; HSTS aussi sur les réponses de l'API. | `SecurityHeadersTest`. **À vérifier sur le serveur après déploiement.** |
| B5 | En-têtes de sécurité | ✅ | `Content-Security-Policy` stricte (`script-src 'self'`, rien en ligne ; `style-src 'unsafe-inline'` car Angular insère les styles de ses composants), `X-Content-Type-Options`, `Referrer-Policy: no-referrer`, `Permissions-Policy`, `X-Frame-Options`, `frame-ancestors 'none'`. Mêmes valeurs à un seul endroit (`App\Http\SecurityHeaders`), vérifiées dans `.htaccess`. API : `Cache-Control: no-store`. | `SecurityHeadersTest` ; essai dans le navigateur (aucune violation). |
| B5 | CORS | ✅ | Fermé : application et API sur le même domaine. Ouvert seulement en développement si `CORS_ALLOW_ORIGIN` est défini. | `SecurityHeadersTest::testNoCorsForOtherSites`. |
| B5 | Pas de détails d'erreur | ✅ | Production : `APP_DEBUG=0` (vérifié sur le serveur le 15/12), toute erreur de l'API devient un message neutre en français, y compris celles des jetons. | `SecurityHeadersTest::testErrorsNeverLeakDetails`. |
| B5 | Limitation générale du débit | ✅ | 300 requêtes par minute et par IP sur l'API (429 + `Retry-After`), 10 demandes par 15 minutes sur les routes publiques de compte. La synchronisation hors connexion envoie par lots et réessaie de plus en plus lentement. | `AccountTest::testPublicAccountRoutesAreRateLimited`. |
| B6 | Secrets dans l'historique git | ✅ | gitleaks 8.30.1 sur tout l'historique (31 commits) : **aucun secret**. Les seuls fichiers signalés dans le dossier de travail sont ignorés par git (`.env.local`, clés JWT locales). Analyse refaite à chaque envoi sur GitHub. | `scripts/verifier.sh`, `.github/workflows/verification.yml`. |
| B6 | Fichiers de secrets hors de git, modèle | ✅ | `.env.local` et `config/jwt/*.pem` ignorés ; `api/.env.example` sans valeur réelle. Rotation : voir plus bas. | — |
| B7 | Dépendances | ✅ | `composer audit` et `npm audit` dans la vérification (GitHub chaque lundi aussi), Dependabot (Symfony limité aux correctifs de la LTS 7.4, Angular sans changement majeur automatique). Au 15/12 : `lcobucci/jwt` 5.7.0 (alerte ECDSA, sans effet ici : RS256), `css-what` mis à jour (outil de compilation) → **0 alerte connue**. | `scripts/verifier.sh`. |
| B8 | Journaux | ✅ | `var/log/securite-*.log` (180 jours) : connexions refusées (adresse, IP), comptes créés / supprimés / désactivés, mots de passe changés, réutilisation d'un jeton ; `var/log/erreurs-*.log` (30 jours). **Jamais** de mot de passe, de jeton ni de contenu saisi (masquage automatique, requêtes SQL exclues). | `LoggingTest`. |
| B8 | Sauvegarde et restauration | ✅ | `bin/backup` (fichier compressé, droits 600, mot de passe jamais visible) et `bin/restore` (nom de la base à retaper). **Restauration testée en local** le 15/12 (base modifiée puis restaurée : identique). Pas de planification sur AlwaysData (décision). | Essai manuel, décrit plus bas. |
| B9 | Administration minimale | ✅ | `app:invite`, `app:user:list` (adresse, date de création, état seulement), `app:user:disable` (et `--reactiver`), `app:user:delete`. **Aucune commande ni écran n'affiche le planning d'une autre personne** (confidentialité par conception). | `AccountTest::testAdminCommands`. |
| B10 | Conformité (RGPD) | ⚖️ | Inventaire et durées proposées ci-dessous ; gabarits **provisoires, non publiés** dans `docs/conformite/`. À faire valider. | — |

### Hors connexion (partie A), du point de vue sécurité

- Copie du planning sur l'appareil (IndexedDB), effacée à la déconnexion volontaire et quand un autre compte se connecte
  sur le même appareil. **Limite** : sans « Rester connectée » (ordinateur partagé), la copie reste dans le navigateur
  jusqu'à la prochaine connexion ou déconnexion ; il faut se déconnecter. Pas de chiffrement local (la clé serait sur le
  même appareil) : la protection est celle du téléphone (code de verrouillage).
- Les opérations envoyées sont revérifiées comme les autres (droits, règles, validation) et idempotentes.

## Ce qui n'est pas couvert (dit franchement)

- **Pas de test d'intrusion** par un tiers, pas d'analyse statique de sécurité dédiée (SAST) au-delà des tests.
- **Pas de double authentification** (ASVS niveau 2). Raisonnable pour une seule utilisatrice ; à prévoir avant d'ouvrir largement.
- **E-mails de compte désactivés** en production : vérification d'adresse et mot de passe oublié passent par l'administrateur.
- **Adresse non vérifiée** : l'application reste utilisable (voir B3).
- **Jetons d'accès non révocables avant 15 minutes** s'ils sont volés *et* que la version des jetons ne change pas
  (c'est le compromis d'un jeton court ; la déconnexion générale les coupe tout de suite).
- **Journaux sur le même serveur** que l'application, sans envoi ailleurs ni alerte automatique.
- **Sauvegardes** : sur le même serveur, lancées à la main ; pas de copie hors site.
- **Hébergement** : sécurité du serveur, de PHP, de MariaDB et du TLS assurée par AlwaysData (hors de ce dépôt).
- **Le service worker** garde une copie de l'application (pas des données) ; les polices viennent de Google Fonts
  (adresse IP transmise à Google à la première ouverture) — à remplacer par des polices hébergées ici avant une ouverture
  plus large (point RGPD connu).
- **iPhone** : rien n'a encore été vérifié sur un vrai appareil (voir `docs/tests-hors-connexion.md`).

## Données traitées (inventaire RGPD, à valider par Yoann)

| Donnée | Pourquoi | Où | Durée de conservation proposée |
|---|---|---|---|
| Adresse e-mail | Identifiant de connexion, e-mails de rappel | Base (compte) | Tant que le compte existe |
| Mot de passe | Connexion | Base, **haché** seulement | Tant que le compte existe |
| Cabinets (nom, initiales, couleur), prénoms des infirmières remplacées, fins de contrat | Planning | Base + appareil | Tant que le compte existe ; supprimés avec le compte |
| Jours, repos, rendez-vous perso | Planning, compteurs | Base + appareil | Idem |
| Pense-bêtes (texte libre) | Rappels | Base + appareil | Idem (aucune donnée de santé : rappel affiché) |
| Zone de vacances | Affichage | Base | Idem |
| Journaux de sécurité (adresse saisie, IP, date) | Détecter les abus | Serveur | 180 jours |
| Journaux d'erreurs | Corriger les pannes | Serveur | 30 jours |
| Jetons (empreintes) | Sessions, liens à usage unique | Base | Effacés au plus tard 1 jour (sessions) ou 30 jours (liens) après leur expiration |
| Traces de suppression, opérations traitées | Synchronisation hors connexion | Base | 180 jours / 30 jours |
| Sauvegardes | Reprise après incident | Serveur | À définir (proposition : 30 jours) |
| Compte inactif | — | — | **À décider** (proposition : prévenir après 2 ans sans connexion, supprimer 3 mois plus tard) |

## Points qui relèvent d'un avis juridique (⚖️)

- Statut des données saisies par une infirmière sur ses collègues (prénoms) et ses remplacements : **intérêt légitime ou
  contrat** ? Information des personnes nommées ?
- Interdiction des données de santé dans les pense-bêtes : suffit-elle sans hébergement certifié HDS ? (L'application n'en
  demande aucune ; le texte libre ne peut pas l'empêcher techniquement.)
- Responsable de traitement (Yoann ? une structure ?), mentions légales de l'éditeur et de l'hébergeur, contact RGPD.
- Durées de conservation ci-dessus, et sort des données à la suppression d'un compte (sauvegardes).
- Transfert d'adresse IP à Google (polices) ; sous-traitant AlwaysData (contrat, localisation en France).
- Conditions d'utilisation : gratuité, absence de garantie, responsabilité en cas de perte de données.

Gabarits **provisoires, à compléter et à faire valider, à ne pas mettre en ligne** : `docs/conformite/`.

## Procédures

### Rotation des clés et secrets

- **Clés JWT** (`config/jwt/*.pem`, phrase `JWT_PASSPHRASE`) : sur le serveur, choisir une nouvelle phrase dans
  `.env.local`, `php bin/console lexik:jwt:generate-keypair --overwrite`, `composer dump-env prod`,
  `php bin/console cache:clear`. Effet : les jetons d'accès en cours (15 min) sont refusés ; les appareils en redemandent un
  avec leur cookie, sans reconnexion.
- **`APP_SECRET`** : nouvelle valeur aléatoire dans `.env.local`, `composer dump-env prod`, vider le cache.
- **Mot de passe de la base** : le changer dans l'administration d'AlwaysData, reporter `DATABASE_URL` dans `.env.local`
  (saisie masquée, comme le 13/11), `composer dump-env prod`.
- **Mot de passe SMTP** (rappels) : même principe que le 05/12 (script à saisie masquée).
- **Tout compromis** : faire aussi `app:user:disable` puis `--reactiver` sur les comptes concernés (ferme toutes leurs sessions).

### Sauvegarde et restauration (testée en local le 15/12/2026)

```bash
php bin/backup                     # → var/backups/planning-AAAA-MM-JJ-HHMM.sql.gz (droits 600)
php bin/restore var/backups/planning-….sql.gz            # remplace la base de DATABASE_URL (nom à retaper)
php bin/restore var/backups/planning-….sql.gz --base=essai   # ou une autre base, pour vérifier une sauvegarde
```

Essai du 15/12/2026 sur la base locale (données fictives) : comptes avant (255 jours, 4 cabinets, 6 pense-bêtes, zone A) →
modification volontaire (pense-bêtes effacés, zone C) → restauration → **identique** à avant. En production, le script
existant `~/sauvegarde-planning.sh` reste celui utilisé avant chaque migration.
