# Mon planning — planning de remplacements (SaaS)

Application de planning très simple, pensée pour l'iPhone, destinée à une infirmière libérale remplaçante
(3 à 5 cabinets par mois, plusieurs infirmières remplacées par cabinet). Elle remplace le calendrier papier.

- **Front** : Angular 22 (composants autonomes, signaux, sans zone.js), installable sur l'écran d'accueil (PWA).
- **API** : Symfony 7.4 LTS, Doctrine ORM, authentification JWT (LexikJWT), MySQL / MariaDB.
- **Aucune donnée de santé** : seulement des jours travaillés, des noms de cabinets et d'infirmières remplacées, des compteurs et des pense-bêtes libres.

Captures : [`docs/captures/`](docs/captures/) · Architecture : [`ARCHITECTURE.md`](ARCHITECTURE.md) · Décisions : [`DECISIONS.md`](DECISIONS.md) · Prototype validé : [`prototype/planning-v5.html`](prototype/planning-v5.html)

| Mois | Jour | Mon activité | Ajout par glisser |
|---|---|---|---|
| ![](docs/captures/02-mois.jpg) | ![](docs/captures/03-jour.jpg) | ![](docs/captures/04-activite.jpg) | ![](docs/captures/05-ajout-glisser.jpg) |

| Fiche d'un cabinet (pense-bêtes) | Cabinets en veille | Rendez-vous perso : avertissement | Rendez-vous perso : vue jour |
|---|---|---|---|
| ![](docs/captures/09-fiche-cabinet.jpg) | ![](docs/captures/10-cabinets-en-veille.jpg) | ![](docs/captures/11-rdv-perso-avertissement.jpg) | ![](docs/captures/12-rdv-perso-jour.jpg) |

| Instance de démonstration | Hors connexion | Modifications à revoir | Invitation | Mon compte |
|---|---|---|---|---|
| ![](docs/captures/14-demo.jpg) | ![](docs/captures/15-hors-connexion.png) | ![](docs/captures/16-modifications-a-revoir.jpg) | ![](docs/captures/18-invitation.jpg) | ![](docs/captures/17-reglages-compte.jpg) |

## Arborescence

```
api/        API Symfony (src/, tests/, migrations/, data/vacances-scolaires.json)
web/        Front Angular (src/app/core = règles et services, calendar/, activity/, sheets/, shell/)
shared/     Cas de calcul communs à l'API et au front (vérifiés par les deux suites de tests)
scripts/    Serveur local qui imite la production (essais hors connexion), configuration de la démo
prototype/  Prototype HTML cliquable qui fait foi pour les écrans et les textes
docs/       Captures, journal des essais hors connexion, SECURITE.md, gabarits de conformité (provisoires)
.github/    Vérification à chaque envoi (tests, audits, secrets) et Dependabot
composer.sh Lanceur Composer (contournement d'un bug de libcurl Homebrew, voir DECISIONS.md)
```

## Prérequis

PHP 8.4+ (extensions `pdo_mysql`, `intl`, `sodium`), Composer 2, Node 22+ et npm, MySQL 8 ou MariaDB 10.6+.

## Installation locale

```bash
cd api
../composer.sh install
```

Créer `api/.env.local` (jamais commité) :

```dotenv
APP_SECRET=<32 caractères hexadécimaux aléatoires>
JWT_PASSPHRASE=<phrase longue aléatoire>
DATABASE_URL="mysql://planning:<mot de passe>@127.0.0.1:3306/planning?serverVersion=8.0.32&charset=utf8mb4"
# Facultatif, pour les données de démonstration :
DEMO_PASSWORD=<mot de passe du compte demo@planning.test>
```

Puis :

```bash
php bin/console lexik:jwt:generate-keypair          # clés JWT dans config/jwt/ (ignorées par git)
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
php bin/console app:holidays:import                  # vacances scolaires depuis data/vacances-scolaires.json
php bin/console app:user:create prenom@exemple.fr    # le mot de passe est demandé de façon masquée
php bin/console doctrine:fixtures:load               # facultatif : données fictives (efface la base !), les mêmes que la démo
```

Front :

```bash
cd web
npm ci
```

## Lancement en local

```bash
php -S 127.0.0.1:8000 -t api/public
```

```bash
npm --prefix web start
```

Ouvrir http://localhost:4200. Le serveur Angular relaie `/api` vers `http://127.0.0.1:8000` (`web/proxy.conf.json`) :
front et API sont vus sur la même origine, comme en production.

## Tests

```bash
cd api && php bin/phpunit
```

102 tests : connexion, sessions et jetons (renouvellement, réutilisation, révocation), comptes (invitation, mot de passe
oublié, vérification, export, suppression), isolation de chaque route entre comptes, validation, en-têtes de sécurité,
journaux, règles repos / cabinet, annulation, suppression en cascade, compteurs, pense-bêtes d'un cabinet, cabinets en
veille, rendez-vous perso, fins de contrat et e-mails de rappel, commandes de démo et d'administration, synchronisation
hors connexion. Base SQLite jetable (`.env.test`).

```bash
npm --prefix web test -- --watch=false
```

66 tests Vitest : demi-journées, chevauchements, jours faits / prévus, jours fériés (Pâques), vacances par zone,
dates en français, regroupement des pense-bêtes d'un cabinet, choix d'ajout sans les cabinets en veille, légende, balayage
(seuils, bords, mode ajout), repère et texte des rendez-vous perso, moteur et file d'envoi du mode hors connexion,
session (jeton en mémoire, renouvellement, reprise des anciennes sessions).

Tout vérifier d'un coup (tests, audits des dépendances, recherche de secrets avec gitleaks) — la même vérification tourne
sur GitHub à chaque envoi (`.github/workflows/verification.yml`) :

```bash
scripts/verifier.sh
```

## Mode hors connexion

L'application fonctionne **sans réseau** (cabinets, trajets) : elle s'ouvre depuis l'écran d'accueil, affiche tout le
planning, et permet d'ajouter, modifier ou supprimer jours, repos, pense-bêtes, rendez-vous perso, cabinets et infirmières.
Tout est enregistré sur l'appareil et envoyé au serveur dès que le réseau revient. Ce que voit l'utilisatrice :

- « Hors connexion » en haut de l'écran quand le serveur est injoignable ;
- « N modifications en attente d'envoi », puis « Tout est enregistré » quand tout est parti ;
- « N modifications à revoir » si le serveur en a refusé une au retour du réseau (par exemple un repos sur un jour où un
  cabinet a été ajouté depuis un autre appareil) : écran simple pour voir le jour, réessayer ou abandonner ;
- dans Mon activité et les réglages : la dernière synchronisation.

Restent impossibles sans réseau : la première connexion sur un appareil, et ce qui touche au compte (mot de passe…).
Fonctionnement détaillé : [`ARCHITECTURE.md`](ARCHITECTURE.md) (« Hors connexion »). Essais : [`docs/tests-hors-connexion.md`](docs/tests-hors-connexion.md).

Pour essayer en local avec le service worker (comme en production), compiler l'application puis lancer le serveur qui
imite la production ; l'arrêter revient à couper le réseau :

```bash
npm --prefix web run build
```

```bash
php -S 127.0.0.1:8080 -t web/dist/web/browser scripts/serveur-local.php
```

## Sécurité et comptes

État détaillé, point par point (isolation, connexion, comptes, validation, en-têtes, secrets, dépendances, journaux,
sauvegardes, administration, RGPD), avec ce qui n'est pas couvert : [`docs/SECURITE.md`](docs/SECURITE.md).

- **Connexion** : jeton d'accès de 15 minutes gardé en mémoire, session tenue par un cookie HttpOnly renouvelé à chaque
  usage ; « Se déconnecter de tous les appareils » dans les réglages.
- **Comptes sur invitation seulement**, créée par l'administrateur ; le lien (à usage unique, 7 jours) est à transmettre
  à la personne :

```bash
php bin/console app:invite prenom.nom@exemple.fr
```

- **Administration** (jamais le contenu des plannings) : `app:user:list`, `app:user:disable <adresse>` (`--reactiver`),
  `app:user:delete <adresse>`, `app:user:create <adresse>` (mot de passe en saisie masquée).
- **Dans l'application** (réglages) : changer de mot de passe, télécharger ses données, supprimer son compte.
- **E-mails de compte** (mot de passe oublié, vérification et changement d'adresse) : **désactivés** (`ACCOUNT_EMAILS=0`,
  décision du 15/12/2026) ; l'application dit alors de demander à l'administrateur. En local, pour les essayer :
  `ACCOUNT_EMAILS=1` et `ACCOUNT_MAILER_DSN=fichier://defaut` dans `api/.env.local` (messages écrits dans `api/var/mails/`).
- **Sauvegarde / restauration** : `php bin/backup`, `php bin/restore <fichier>` (voir `docs/SECURITE.md`).
- **Mises à jour** : Symfony reste sur la version LTS 7.4 (correctifs seulement, proposés par Dependabot chaque semaine) ;
  Angular suit les versions mineures, un changement de version majeure se fait à la main avec les tests.
  `composer audit` et `npm audit` font partie de la vérification (et tournent chaque lundi sur GitHub).
- Gabarits **provisoires** (confidentialité, conditions, mentions légales), à compléter et faire valider, non publiés :
  [`docs/conformite/`](docs/conformite/).

## Rappels de fin de contrat

Chaque infirmière peut avoir une date de fin de contrat (fiche d'un cabinet → section « Contrats »). Le rappel se fait
**5 jours avant** (`ContractRemindCommand::REMIND_DAYS`, `CONTRACT_REMIND_DAYS` côté front) :

- **dans l'application** : badge « à renouveler » dans Mon activité et fenêtre à l'ouverture (une fois par jour) ;
- **par e-mail** : `php bin/console app:contracts:remind`, à lancer chaque jour (tâche planifiée AlwaysData). Un e-mail par
  compte, à l'adresse du compte, un seul par date de fin (une nouvelle date redéclenche un rappel). `--dry-run` affiche sans envoyer.

Réglages dans le `.env.local` du serveur (jamais dans git) : `MAILER_DSN` (SMTP AlwaysData, par ex.
`smtp://<boîte>:<mot de passe>@smtp-<compte>.alwaysdata.net:587`) et `MAILER_FROM` (adresse d'envoi). Sans eux, aucun e-mail
ne part (`null://null` par défaut). La démo n'envoie rien.

En production : boîte d'envoi `projetplanning@alwaysdata.net`, tâche planifiée AlwaysData quotidienne à 7 h. Après tout
changement du `.env.local`, relancer `composer dump-env prod` puis `php bin/console cache:clear --env=prod`.

## Instance de démonstration

Une copie de l'application avec **sa propre base** et des **données fictives**, pour montrer le projet sans exposer
les vraies données. Même code que la production ; elle s'en distingue par `APP_DEMO=1` dans son `.env.local` :

- un bandeau « **Démo : données fictives** » est affiché sur tous les écrans, connexion comprise (`/api/health` renvoie `"demo": true`) ;
- l'écran de connexion pré-remplit l'adresse **et le mot de passe** du compte de démo : le visiteur touche « Se connecter » (`/api/health` renvoie `demoEmail` et `demoPassword`, lus dans le `.env.local` de la démo, sur une démo seulement) ;
- les commandes de démo sont autorisées (elles refusent de tourner ailleurs, donc jamais en production).

Compte de démo : `DEMO_EMAIL` (`demo@planning.test` par défaut), mot de passe dans `DEMO_PASSWORD` du `.env.local` de la
démo (10 caractères minimum, **jamais dans git**).

```bash
php bin/console app:demo:seed     # crée le compte de démo et ses données (refuse s'il en a déjà)
php bin/console app:demo:reset    # efface les données du compte de démo et les recrée
```

Les données sont calculées à partir d'aujourd'hui : 3 mois passés, le mois en cours et 3 mois à venir, donc toujours
des jours faits et des jours prévus. 4 cabinets fictifs (dont 1 en veille, avec son historique), 6 infirmières,
journées et demi-journées, repos (journée et demi-journée), pense-bêtes (cabinet, infirmière, jour) et 3 rendez-vous perso.
Elles ne touchent qu'au compte de démo. Lancer `app:demo:reset` de temps en temps (ou par une tâche planifiée) remet
une démo propre et des dates à jour.

**Migrations : toujours sur la démo d'abord.** Une nouvelle migration est appliquée et vérifiée sur la base de démo
(`doctrine:migrations:migrate`, `doctrine:schema:validate`, `app:demo:reset`), puis seulement sur la production,
après la sauvegarde de sa base.

En ligne : **https://projetplanning.alwaysdata.net/demo/** (identifiants pré-remplis : toucher « Se connecter »).

Mise en place sur AlwaysData (faite le 05/12/2026). Un second site sous `/demo` du même compte : l'offre gratuite
n'autorise qu'un compte et aucune autre adresse `alwaysdata.net`. Rien n'est partagé avec l'application à part le début
de l'adresse :

1. Admin : base `projetplanning_demo` et **utilisateur de base dédié** `projetplanning_demo`, droits sur cette base
   seulement (aucun accès à la base de l'application, vérifié : MySQL refuse).
2. Admin : **Web → Sites → Ajouter un site**, PHP, adresse `projetplanning.alwaysdata.net/demo`, racine
   `/home/projetplanning/demo/api/public`, HTTPS forcé. Le site de l'application n'est pas modifié.
3. SSH : `git clone` dans `~/demo`, `composer install --no-dev -o` dans `~/demo/api`, écran compilé avec
   `npm --prefix web run build:demo` (base `/demo/`, API `/demo/api`, jeton gardé sous une autre clé que l'application)
   et copié dans `~/demo/api/public`.
4. `scripts/configurer-demo.sh` (copié sur le serveur, lancé par Yoann) écrit `~/demo/api/.env.local` : mots de passe
   demandés en masqué, autres secrets générés, `APP_DEMO=1`.
5. Dans `~/demo/api` : `doctrine:migrations:migrate`, `lexik:jwt:generate-keypair`, `app:holidays:import`, `app:demo:seed`.

Mise à jour de la démo (l'application n'est pas touchée) :

```bash
npm --prefix web run build:demo
rsync -az --delete --exclude index.php --exclude .htaccess web/dist/web-demo/browser/ <compte>@ssh-<compte>.alwaysdata.net:demo/api/public/
ssh <compte>@ssh-<compte>.alwaysdata.net 'cd demo && git pull && cd api && composer install --no-dev -o && php bin/console doctrine:migrations:migrate -n && php bin/console cache:clear'
```

## Mise à jour annuelle des vacances scolaires

Compléter `api/data/vacances-scolaires.json` avec les dates officielles (education.gouv.fr), puis :

```bash
php bin/console app:holidays:import
```

## Déploiement (AlwaysData)

En ligne : https://projetplanning.alwaysdata.net — front et API **sur le même domaine** (pas de CORS en production, un seul HTTPS).
Serveur : PHP 8.4, MariaDB 11.8. Le code est cloné depuis GitHub dans `~/planning`, et `~/www` (racine du site) est un lien vers `~/planning/api/public`.
`api/public/.htaccess` envoie `/api/*` à Symfony, sert les fichiers existants et renvoie tout le reste vers `index.html`.

Première installation (déjà faite) :

1. `git clone` dans `~/planning`, puis `composer install --no-dev --optimize-autoloader` dans `api/`.
2. `api/.env.local` écrit sur le serveur par un petit script qui demande le mot de passe de la base en masqué et génère `APP_SECRET` / `JWT_PASSPHRASE` (rien ne transite ailleurs), puis `composer dump-env prod`.
3. `lexik:jwt:generate-keypair`, `doctrine:migrations:migrate`, `app:holidays:import`.
4. Comptes : `php bin/console app:user:create <e-mail>` en SSH (mot de passe tapé en masqué).
5. Sur l'iPhone : ouvrir le site dans Safari → Partager → « Sur l'écran d'accueil ».

Mise à jour (s'il y a une nouvelle migration : sauvegarder la base d'abord, voir `DECISIONS.md` du 16/11 ; si
`api/.env` a de nouvelles variables : relancer `composer dump-env prod` sur le serveur) :

```bash
npm --prefix web run build
rsync -az web/dist/web/browser/ <compte>@ssh-<compte>.alwaysdata.net:planning/api/public/
ssh <compte>@ssh-<compte>.alwaysdata.net 'cd planning && git pull && cd api && composer install --no-dev -o && composer dump-env prod && php bin/console doctrine:migrations:migrate -n && php bin/console cache:clear'
```

Modèle de `api/.env.local` (sans valeur réelle) : [`api/.env.example`](api/.env.example).
