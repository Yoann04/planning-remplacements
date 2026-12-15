# Journal des décisions

Format : date — décision — pourquoi. Les règles fonctionnelles validées sont résumées dans `ARCHITECTURE.md` et visibles dans `prototype/planning-v5.html`.

## 13/11/2026 — démarrage de la production

- **Symfony 7.4 LTS** (et non 8.x, pourtant disponible) : le brief demande 6.4 ou 7.x ; 7.4 est la version à support long, la plus durable dans cette fourchette.
- **Angular 22** (dernière stable), composants autonomes et signaux, sans zone.js (défaut des nouveaux projets).
- **PHP cible 8.4** (`config.platform.php` dans `composer.json`) : certaines dépendances exigent 8.4 ; l'hébergeur devra le proposer (à vérifier chez AlwaysData).
- **Composer lancé via `composer.sh`** : sur ce Mac, Composer plante (segfault) dès qu'il télécharge, parce que la libcurl Homebrew tente HTTP/3 et que la combinaison ngtcp2 + OpenSSL 4.1 plante dans `SSL_set_quic_tls_cbs`. Le script désactive `curl_multi_exec`, ce qui fait passer Composer par les flux PHP (sans HTTP/3). À retirer quand Homebrew aura corrigé curl / ngtcp2.
- **Tests de l'API sur SQLite** (rapides, jetables). Au démarrage, la base de dev était aussi en SQLite car MySQL local ne démarrait plus (`mysqld` cherchait `libprotobuf-lite.35.1.0.dylib`, supprimée par une mise à jour Homebrew de protobuf) : voir la réparation ci-dessous.
- **13/11/2026, réparation de MySQL local** (accord de Yoann) : plutôt que `brew reinstall mysql` (qui aurait installé MySQL 26.10, montée de version majeure du dossier de données partagé avec EcoRide et GameZone), installation de `mysql@9.7` (9.7.4, même série, compilée contre le protobuf actuel) et `brew link` de cette version. Sauvegarde préalable : `/opt/homebrew/var/mysql-sauvegarde-2026-11-13`. MySQL a fait seul la mise à niveau 9.7.1 → 9.7.4 ; EcoRide et GameZone intacts. Base `planning` + utilisateur dédié `planning` (mot de passe dans `api/.env.local`). La base de dev est désormais MySQL ; les tests restent sur SQLite. Pas de démarrage automatique : `mysql.server start` après un redémarrage du Mac.
- **Identifiants UUID v7** générés par le serveur : permettent l'annulation à l'identique et ne révèlent pas le nombre de lignes.
- **Annulation côté serveur** (`UndoLog` + opérations inverses) plutôt qu'un instantané côté front : le serveur reste la seule source de vérité, et l'annulation est testable.
- **Chaque modification renvoie le planning complet** : un seul appel, zéro désynchronisation ; acceptable vu le volume.
- **Doublons exacts ignorés** (même jour, cabinet, infirmière, durée) aussi depuis la fenêtre « Ajouter N jours » (le prototype ne le faisait qu'en mode glisser).
- **Infirmière obligatoire si le cabinet en a** : vérifié côté serveur, comme dans le prototype côté écran.
- **Pense-bêtes** : une seule table `Note` avec une portée (jour, cabinet, infirmière) au lieu de listes dans chaque objet.
- **Vacances scolaires** : table `school_holiday` alimentée par `data/vacances-scolaires.json` (`app:holidays:import`), une mise à jour par an. Jours fériés calculés (Pâques), rien à mettre à jour.
- **Pas de « données d'exemple » ni « Repartir de zéro » dans l'application** : c'était propre au prototype (données locales). Les données de démonstration passent par les fixtures Doctrine (`doctrine:fixtures:load`, compte `demo@planning.test`, mot de passe dans `.env.local`).
- **« Mot de passe oublié ? »** : affiche « Demandez à Yoann de vous créer un nouveau mot de passe » (`app:user:create` change le mot de passe d'un compte existant). Pas d'envoi d'e-mail pour l'instant.
- **Jeton JWT valable 30 jours** : l'application reste ouverte sur le téléphone. « Rester connectée » décoché → jeton oublié à la fermeture.
- **Déploiement visé : front et API sur le même domaine** (build Angular copié dans `api/public`) : pas de CORS en production, un seul HTTPS.
- **13/11/2026, mise en ligne sur AlwaysData** : site `projetplanning.alwaysdata.net`, PHP 8.4, MariaDB 11.8. Racine du site = lien `~/www` → `~/planning/api/public` (l'ancien dossier est gardé dans `~/www-origine`). Front compilé sur le Mac et envoyé par `rsync` (le build n'est pas dans git) ; API installée par `git clone` + `composer install --no-dev`. Accès SSH par clé dédiée (`~/.ssh/id_ed25519_alwaysdata`), aucun mot de passe dans le chat ni dans git : `.env.local` est écrit sur le serveur par un script qui demande le mot de passe de la base en masqué et génère les autres secrets.

## 16/11/2026 — premiers retours de l'utilisatrice

Trois demandes après les premiers jours d'utilisation, traitées dans l'ordre demandé.

- **1. Pense-bêtes dans la fiche d'un cabinet.** Constat : on ne créait un pense-bête de cabinet que depuis la vue jour (« Rattacher à : un cabinet ») ou dans « Modifier le cabinet », et la fiche (Mon activité → un cabinet) n'en montrait aucun. Ajout d'une section « Pense-bêtes » juste sous les compteurs : ceux du cabinet, puis ceux de ses infirmières avec leur nom (fonction pure `cabinetNotes()`), bouton « Ajouter un pense-bête » qui crée un pense-bête déjà rattaché au cabinet (la fenêtre pense-bête sait maintenant créer). Pas de changement d'API : le planning renvoyait déjà tous les pense-bêtes ; tests ajoutés (contenu, isolation entre comptes).
- **Modifier un pense-bête est maintenant annulable** (c'était le seul « Enregistrer » sans « Annuler » avec la fiche cabinet), pour respecter la règle « annulation après chaque modification ». Reste non annulable : « Enregistrer le cabinet » (envoyé en bloc), à revoir si besoin.
- **2. Balayer pour changer de période.** Gestes `touch*` sur la zone qui défile plutôt qu'une bibliothèque : peu de code, et la décision (seuils 60 px et 1,5 × le vertical, bords de 20 px, mode ajout, fenêtre ouverte, onglet « Mon activité ») est une fonction pure testée. Petite animation (Web Animations, 180 ms), coupée si l'appareil demande moins d'animations. La sélection de jours vides est gardée d'un mois à l'autre. **Non testé sur un vrai iPhone** (vérifié avec des touchers simulés dans le navigateur).
- **3. Cabinets actifs / en veille.** Booléen `active` sur `Cabinet` (vrai par défaut) plutôt qu'une date de fin : c'est ce que l'utilisatrice décrit (« activer / désactiver »), et l'historique reste entier puisque rien n'est supprimé ni déplacé. Route dédiée `PUT /api/cabinets/{id}/active` (annulable) plutôt qu'un champ de plus dans « Enregistrer le cabinet », qui n'est pas annulable. L'interrupteur du formulaire appelle cette route après l'enregistrement. Le serveur refuse un nouveau jour dans un cabinet en veille, y compris en déplaçant un jour existant vers lui ; modifier ou supprimer un jour déjà placé reste possible. Le front garde le cabinet d'un jour qu'on modifie dans les choix, même en veille. Confirmation seulement s'il reste des jours prévus, sans bloquer. La légende ne montre plus que les cabinets ayant des jours dans la période visible (actifs ou non).
- **Non fait, en attente de l'accord de Yoann** : proposer automatiquement la mise en veille quand le dernier jour prévu est passé.
- **Correctif d'affichage trouvé en route** : les boutons placés directement dans un écran rétrécissaient (jusqu'à 25 px de haut) dès que la page défilait, parce que les écrans sont des composants en `display: contents`. Règle `#main>*>*{flex-shrink:0}`.
- **Migration `Version20261116000000`** (`ALTER TABLE cabinet ADD active TINYINT(1) DEFAULT 1 NOT NULL`) : les cabinets existants deviennent actifs, rien d'autre ne change. Vérifiée sur la base MySQL locale (4 cabinets, tous actifs, schéma en phase). En production, la base est **sauvegardée avant** la migration (données réelles), et la migration passe **avant** l'envoi du nouveau front.
- `docs/retours-utilisatrice.md` reste hors du dépôt public (comme `BRIEF.md`) : il cite l'utilisatrice.
- **Déployé le 16/11 à 9 h 20.** Sauvegarde préalable sur le serveur : `~/sauvegardes/planning-2026-11-16-0920.sql.gz` (script `~/sauvegarde-planning.sh`, qui lit `DATABASE_URL` sans l'afficher ; 9 tables, dump complet). Puis `git pull`, `composer install --no-dev`, migration, vidage du cache, et seulement ensuite le nouveau front. Après coup : 4 cabinets, tous actifs, 126 jours inchangés, schéma en phase.
- À faire plus tard : `composer.lock` n'est plus à jour par rapport à `composer.json` depuis le premier commit (avertissement de Composer ; les versions installées ne changent pas). `composer update --lock` le régénère.

## 16/11/2026 — rendez-vous perso

Besoin réel : **ne pas accepter un remplacement le jour d'un rendez-vous perso**. Discuté avec Yoann avant de coder.

- **Pas de synchronisation avec l'agenda de l'iPhone.** Une page web (PWA) ne peut pas lire l'app Calendrier. La seule voie aurait été un lien d'abonnement lu par le serveur : sur iCloud il faut rendre l'agenda public, et ses rendez-vous perso (médicaux compris) seraient passés par notre serveur, contre la règle « aucune donnée de santé ». Choix de Yoann : une **note perso saisie à la main**, sans aucune connexion extérieure.
- **Modèle séparé** (`PersonalEvent` : date, durée, texte) plutôt qu'un pense-bête de plus : il lui faut une durée (matin / après-midi) pour le repère, et il ne doit jamais se mélanger aux pense-bêtes ni aux repos. Plusieurs par jour, jamais bloquant (on peut travailler le même jour), hors compteurs, modifiable et supprimable sans toucher au reste de la journée, toujours avec « Annuler ». Texte facultatif (« RDV perso » par défaut) et rappel « pas de détail médical ».
- **Saisie** : un choix « RDV perso » de plus à côté de « Repos voulu », là où l'on ajoute déjà des jours (le fonctionnement existant ne change pas). Pas de bouton supplémentaire dans la vue jour : « Ajouter un cabinet » y propose aussi « RDV perso ».
- **Avertissement** : seulement quand on **touche une case** qui a un rendez-vous (vue mois, avec ou sans mode ajout) ; « OK » le ferme et le geste continue (sélection, ajout ou ouverture du jour). Choix fait en plus de la demande : **en glissant sur plusieurs jours** en mode ajout, un seul avertissement liste les jours concernés avant la sélection (sinon un rendez-vous au milieu de la plage passerait inaperçu). Pas d'avertissement dans les vues semaine / année (on y ouvre le jour, où le rendez-vous est affiché en carte).
- **Repère** : ligne fuchsia (`--perso`) en haut de la case, distincte du vert des vacances (en bas) et du rouge des fériés ; moitié gauche = matin, droite = après-midi, toute la largeur = journée ou matin + après-midi. Aussi dans les vues semaine et année, et dans la légende.
- **Migration `Version20261116120000`** : nouvelle table `personal_event` seulement, aucune donnée existante modifiée. Nom d'index corrigé après comparaison avec le schéma attendu par Doctrine (vérifié sur MySQL local : schéma en phase).
- **Corrigé le jour même (retour de l'utilisatrice)** : (1) avec un texte, « RDV perso » était perdu à l'enregistrement. La sortie du composant de choix s'appelait `change`, comme l'évènement natif `change` du champ texte, qui remontait en quittant le champ et remplaçait le choix par l'objet de l'évènement. Sortie renommée `picked` ; la touche Retour du clavier valide maintenant l'ajout. (2) Un jour qui n'a qu'un rendez-vous perso était traité comme vide : après « OK », il était sélectionné au lieu d'ouvrir la vue jour, donc impossible à modifier. Il ouvre maintenant la vue jour, comme un jour rempli.

## 16/11/2026 — « Nouvelle version disponible »

- **Constat** : après une mise en ligne, l'application installée sur l'iPhone gardait l'ancienne version jusqu'à la deuxième ouverture (le service worker télécharge la nouvelle en arrière-plan sans le dire). Accord de Yoann pour corriger.
- **Choix** : un bandeau « Nouvelle version disponible » avec « Mettre à jour », plutôt qu'un rechargement automatique qui pourrait couper une saisie en cours. Vérification à l'ouverture (faite par le service worker), au retour au premier plan (`visibilitychange` : sur iPhone, l'application reste ouverte en arrière-plan) et toutes les 30 minutes. Copie locale abîmée (`unrecoverable`) : rechargement direct.
- **Test** : le navigateur intégré de l'outil n'accepte pas de service worker ; test fait dans un Chrome sans interface (profil temporaire) avec deux versions successives servies en local : bandeau affiché en 1 s au retour au premier plan et en 4 s à la réouverture, puis plus de bandeau après « Mettre à jour » (3 essais + 2 essais). La toute première mise à jour ne profitera pas du bandeau : il faut encore fermer et rouvrir l'application une ou deux fois pour recevoir cette version.

## 16/11/2026 — animation « cube qui roule »

- Six animations proposées à Yoann sur une maquette interactive (glissement, glissement qui suit le doigt, page qui tourne, cube, pile de cartes, fondu). **Choix de Yoann : le cube**, pour les vues année, mois, semaine et jour, au balayage comme aux flèches.
- Réalisation : au changement de période, copie figée (clone du DOM) de la page actuelle posée par-dessus, puis les deux faces tournent de 90° autour de l'axe du cube (`perspective · translateZ(-l/2) · rotateY · translateZ(l/2)`). 380 ms, pour ne pas ralentir la consultation. Remplace le petit glissement du 16/11.
- Pas d'animation : dans « Mon activité » (flèches du mois / de l'année), si l'iPhone demande moins d'animations (changement direct), ou si un cube tourne déjà (le geste suivant change de période sans animation, rien n'est perdu).
- Sécurité : si l'animation est suspendue (application passée en arrière-plan en plein mouvement, page masquée), la copie est retirée au bout de 680 ms quoi qu'il arrive.
- Vérifié dans le navigateur (mi-parcours figé, quatre vues, double clic, balayage, « Mon activité », réglage « réduire les animations »). Fluidité à confirmer sur l'iPhone.

## 05/12/2026 — instance de démonstration

- **Préalable** : les trois évolutions de `docs/retours-utilisatrice.md` étaient déjà faites et en ligne depuis le 16/11. Leurs migrations sont donc déjà en production : la règle « migration sur la démo d'abord » s'applique à partir de maintenant.
- **Un second site AlwaysData avec sa propre base** plutôt qu'un compte de démo dans la base de production : aucune donnée réelle ne peut être vue ni effacée depuis la démo, et la démo sert de banc d'essai pour les migrations. La documentation d'AlwaysData confirme : plusieurs sites par compte, chacun avec sa racine et PHP, base supplémentaire sans limite annoncée. Création du site et de la base : depuis l'admin (pas en SSH), donc par Yoann.
- **Même code, réglage d'instance** `APP_DEMO=1` (dans le `.env.local` de la démo) plutôt qu'une version à part : bandeau « Démo : données fictives » (front, d'après `/api/health`, public pour s'afficher dès la connexion) et commandes de démo autorisées.
- **`app:demo:seed` / `app:demo:reset`** (`DemoSeeder`) : données calculées à partir d'aujourd'hui (3 mois passés → 3 mois à venir), déterministes, conformes aux règles (aucun repos sur une période occupée, cabinet en veille sans jour à venir). Garde-fous : refus hors démo (`APP_DEMO`), seul le compte `DEMO_EMAIL` est touché, mot de passe dans `DEMO_PASSWORD` (jamais dans git, 10 caractères minimum). Les fixtures de développement utilisent le même générateur (plus de doublon).
- **Vérifié en local** sur une base MySQL `planning_demo` séparée : les 3 migrations sur base vierge, schéma en phase, seed, refus du second seed, reset ; la base de développement inchangée ; bandeau visible. 4 tests ajoutés (données, refus, isolation d'un autre compte, refus hors démo, `/api/health`).
- **Mise en ligne de la démo (05/12, suite)** : un second site AlwaysData avec sa propre adresse s'est révélé impossible gratuitement. `demo-projetplanning.alwaysdata.net` et `demo.projetplanning.alwaysdata.net` sont refusées (« Le domaine alwaysdata.net ne vous appartient pas »), et un second compte Free est refusé (un seul par profil). Yoann ne voulait ni payer ni prendre le moindre risque pour l'application de sa femme : **démo sous `/demo` du même compte**, avec un site AlwaysData à part (`Alias /demo` vers `~/demo/api/public`), le site de l'application restant inchangé. Écartés : un compte de démo dans la base de l'application (données réelles à côté), un domaine payant, un sous-domaine gratuit extérieur (validation de plusieurs jours ou semaines).
- **Isolation malgré l'adresse partagée** : build `demo` (base `/demo/`, API `/demo/api`, jeton sous `planning.demo.token`, service worker limité à `/demo/`) ; `.htaccess` qui détecte son préfixe (méthode Symfony), identique à la racine ; **utilisateur MySQL dédié** `projetplanning_demo`, sans aucun droit sur la base de l'application (vérifié : accès refusé). L'utilisateur `projetplanning` de l'application n'a pas été modifié (son mot de passe n'était plus connu : on ne l'a pas changé pour ne pas casser l'application).
- **Vérifié** : relevé de l'application (6 adresses, contenu à l'octet) identique avant et après la création du site et l'installation de la démo ; démo : bandeau dès la connexion, `/api/health` → `demo: true`, connexion, planning fictif affiché, aucun secret servi en HTTP, `app:demo:reset` sur la démo. **Règle « démo d'abord » appliquée** : les 3 migrations passées sur la base de démo, schéma en phase. La production n'a pas été mise à jour (toujours à la version du 16/11).
- **Reste** : la base de démo est aussi accessible à l'utilisateur `projetplanning` (droit donné à la création, sans risque pour l'application) ; on pourra le retirer dans l'admin. La commande `app:demo:reset` n'a pas été lancée dans le dossier de production pour vérifier son refus (bloquée par précaution) : ce refus est couvert par un test.
- **Correctif du 05/12 (accord de Yoann) : la copie hors ligne de l'application captait `/demo`.** Dans un navigateur où l'application avait déjà été ouverte, son service worker (portée `/`) répondait aussi pour `/demo/` et affichait la vraie application au lieu de la démo. Correction : `!/demo/**` dans `navigationUrls` de `web/ngsw-config.json` (application seulement ; la démo garde sa propre configuration). Déploiement minimal : **la version déjà en ligne (`165599d`) recompilée avec cette seule ligne**. Vérifié avant envoi : code de l'écran, styles et `index.html` identiques à l'octet (hors noms de fichiers) ; scénario rejoué deux fois dans un Chrome sans interface (problème reproduit, bandeau « Nouvelle version disponible », puis `/demo/` → démo, l'application toujours disponible hors ligne). Après envoi : seul `ngsw.json` diffère, tout le reste (écran, API, manifeste, démo) répond à l'identique. Aucune donnée ni migration. L'utilisatrice verra « Nouvelle version disponible ».
- **Compte de démo affiché sur l'écran de connexion (05/12, demande de Yoann)** : encadré « Compte de démonstration » avec l'adresse, un bouton « Copier » et le champ e-mail pré-rempli. L'adresse vient de `DEMO_EMAIL` via `/api/health`, envoyée **sur une démo seulement** ; le mot de passe n'est jamais affiché (« celui fourni avec le lien de la démo »). Service `Instance` partagé avec le bandeau ; test : rien ne s'affiche hors démo, même si le serveur envoyait une adresse. Déployé sur la démo seulement (API et écran) ; l'application n'a pas été touchée (`/api/health` identique, toujours `165599d`).
- **Simplifié à la demande de Yoann** : l'encadré avec « Copier » faisait double emploi avec le champ déjà pré-rempli. Gardé : le champ e-mail pré-rempli et une ligne de rappel (« Compte de démonstration déjà rempli ci-dessous… »).
- **Identifiants de démo pré-remplis (05/12)** : Yoann n'arrivait pas à se connecter, alors que le mot de passe fonctionnait (connexion vérifiée depuis le serveur, sans afficher la valeur) : saisie ou mauvais écran. Plutôt que de faire passer le mot de passe par la conversation, le serveur de démo le fournit lui-même (`demoPassword` dans `/api/health`, démo seulement) et l'écran pré-remplit les deux champs. Contrepartie acceptée : n'importe qui peut entrer dans la démo et modifier les données fictives ; `app:demo:reset` les remet en place. Compteur d'essais ratés de la démo vidé au passage.

## 05/12/2026 — fins de contrat des infirmières

Demande de l'utilisatrice : noter la date de fin de contrat de chaque infirmière pour ne pas rater le renouvellement, dans une section « Contrats » à ouvrir d'un toucher dans la fiche du cabinet, avec un rappel 5 jours avant.

- **Aperçu cliquable d'abord** (`prototype/contrats-apercu.html`, publié en privé) pour qu'elle essaie avant tout développement. Rappel choisi par Yoann parmi trois : **dans l'application + par e-mail** (la notification iPhone a été écartée : nettement plus lourde et moins fiable sur iOS).
- **Modèle** : `contractEnd` (facultatif) sur `Nurse`, plutôt qu'une table de contrats : un contrat en cours par infirmière, la date est simplement mise à jour au renouvellement (annulable). `contractRemindedFor` garde la date pour laquelle l'e-mail est parti : **un seul e-mail par date de fin**, une nouvelle date redéclenche un rappel. Migration `Version20261205000000` (deux colonnes, rien d'existant modifié), **passée d'abord sur la démo** puis vérifiée (schéma en phase).
- **Rappel dans l'application** : badge « N contrat(s) à renouveler » dans Mon activité, pastilles d'état dans la section, fenêtre à l'ouverture **une fois par jour et par appareil** pour les contrats terminés ou qui finissent dans les 5 jours (ils restent signalés tant que la date n'est pas mise à jour).
- **E-mail** : commande `app:contracts:remind` lancée chaque jour (tâche planifiée), un e-mail par compte, à l'adresse du compte, sans donnée de santé (prénom, cabinet, date). `--dry-run` pour vérifier. Envoi par le SMTP d'AlwaysData, réglé dans le `.env.local` du serveur.
- **Dépendances** (même jour) : `symfony/mailer` ; correctifs de sécurité Symfony 7.4 (`composer audit` : 11 alertes, toutes corrigées, aucune n'avait d'effet visible sur l'application) ; plateforme PHP déclarée 8.4.1 : `composer.lock` de nouveau valide (point ouvert depuis le 16/11 réglé).
- **Déployé sur la démo seulement** pour que l'utilisatrice essaie la vraie fonction (données fictives : un contrat dans 4 jours, un terminé). La démo n'envoie aucun e-mail (`null://null`). **Production non mise à jour** : il faudra une boîte d'envoi AlwaysData, la tâche planifiée, la sauvegarde de la base, et relancer `composer dump-env prod` (le `.env.local.php` de production ne connaît pas encore les nouvelles variables).
- **Production mise à jour le même jour**, après accord de Yoann : base sauvegardée avant (`~/sauvegardes/planning-2026-12-05-1346.sql.gz`), migration passée, données vérifiées intactes. Envoi par la boîte `projetplanning@alwaysdata.net` (seule adresse de l'offre gratuite) : mot de passe choisi par Yoann dans l'admin puis saisi masqué dans un script serveur, jamais dans le chat ni dans git ; `.env.local` et `.env.local.php` en droits 600. E-mail de test bien reçu. Tâche planifiée AlwaysData « Rappels fin de contrat (Planning) » : `app:contracts:remind --env=prod` **tous les jours à 7 h**.

## 07/12/2026 — une demi-journée compte 1

Demande de Yoann pour l'utilisatrice : une demi-journée (matin ou après-midi) compte désormais **1**, comme une journée entière, et non plus 0,5. Raison : les compteurs doivent donner le nombre de présences en cabinet, et non une durée ; une demi-journée est une venue au cabinet à part entière.

- **Règle** : journée, matin ou après-midi = 1. Deux demi-journées le même jour dans deux cabinets = 2. S'applique à tout : tuiles de « Mon activité » (jours au total, faits, prévus), fiches par cabinet, filtre par infirmière, repos en demi-journée (faits / prévus), jours prévus restants à la mise en veille d'un cabinet, totaux du calendrier (jour, semaine, mois).
- **Seul le calcul change** : `Slot::value()` renvoie 1 (entier) et `slotValue()` côté front aussi. Le créneau `full` / `am` / `pm` reste enregistré tel quel (chevauchements, repos, affichage) : **pas de migration**, les jours déjà saisis sont recomptés automatiquement.
- **Affichage** : plus aucun « 0,5 » : « Matin · 1 jour » dans la vue Jour, le détail « (0,5 + 0,5) » est retiré, l'aide du repos dit « chacun compte 1 jour de repos ». Le « ½ » des puces du calendrier est gardé : il indique un matin ou un après-midi, pas une quantité.
- **Tests** : comptage mis à jour (API et front), plus un test « deux demi-journées dans deux cabinets = 2 » ; les compteurs de l'API sont vérifiés comme entiers.


## 15/12/2026 — mode hors connexion (partie A)

Décision de Yoann : priorité n°1 de l'utilisatrice, pouvoir consulter ET modifier son planning sans réseau (cabinets,
trajets) et tout retrouver synchronisé au retour du réseau. Pas d'App Store : l'application reste une PWA.
Spécification : `docs/offline-et-securite.md` (hors dépôt public, comme `BRIEF.md`).

- **Local d'abord** plutôt qu'un cache des réponses de l'API : l'écran lit et écrit toujours la copie de l'appareil
  (IndexedDB) et la synchronisation se fait en arrière-plan. L'utilisatrice n'a pas à savoir si elle a du réseau.
  Tout le planning est gardé sur l'appareil (quelques centaines de lignes : pas besoin de fenêtre de dates).
- **Le serveur reste l'autorité** : le front applique les mêmes règles (moteur `engine.ts`, pour répondre tout de suite et
  avec les mêmes messages), le serveur les revérifie toutes (`Sync\SyncService`). Les compteurs de Mon activité sont calculés
  sur l'appareil ; pour garantir qu'ils restent identiques à ceux de l'API, les deux suites de tests vérifient les mêmes cas
  (`shared/regles-cas.json`) plutôt que de partager du code entre PHP et TypeScript.
- **Opérations sur une ligne** (put / delete) plutôt que de rejouer les routes existantes : chaque opération est simple à
  rendre idempotente (`opId`, table `sync_op`), à comparer (dernière modification) et à refuser précisément.
- **Numéro d'ordre `rev` par compte** plutôt qu'une date comme curseur de synchronisation : des centaines de lignes peuvent
  changer dans la même milliseconde (un cabinet supprimé), une date ferait manquer ou doubler des lignes entre deux pages.
  `updated_at` (heure de l'appareil) sert seulement à décider quelle modification gagne.
- **Conflits : la dernière modification gagne**, ligne par ligne, à la seconde près (égalité : la plus récemment reçue gagne).
  Une heure d'appareil dans le futur (horloge déréglée) est ramenée à celle du serveur, pour qu'elle ne gagne pas pour toujours.
  Les règles du planning priment : une opération qui ne les respecte plus est refusée et **gardée « à revoir »** sur
  l'appareil (jamais jetée en silence), avec « Voir le jour », « Réessayer », « Abandonner » (confirmation).
- **Suppressions : traces séparées** (table `tombstone`, type + identifiant) plutôt qu'un champ `deleted_at` sur chaque table :
  les lignes restent vraiment supprimées (aucune requête existante à modifier, aucun risque d'afficher une ligne supprimée),
  la trace ne contient aucune donnée. Purge après 180 jours, sans tâche planifiée (faite au passage lors d'un envoi) ;
  un appareil resté hors ligne plus longtemps recharge tout. Les opérations traitées sont gardées 30 jours.
- **« Annuler »** : la modification qui n'est pas encore partie est retirée de la file ; si une partie est déjà partie,
  l'appareil envoie l'opération inverse (état d'avant de chaque ligne touchée, cascade comprise : un cabinet supprimé revient
  avec ses infirmières, ses jours et ses pense-bêtes, mêmes identifiants). Une annulation n'est possible qu'une fois, depuis
  le message qui suit la modification, comme avant. L'annulation côté serveur (`UndoLog`) reste pour les anciennes routes.
- **Compteur « en attente »** en modifications et non en opérations (ajouter un cabinet qui retire un repos = 1 modification).
- **Connexion** : une coupure ou un jeton expiré ne déconnecte plus et n'efface rien (avant : déconnexion au premier 401).
  La session expirée se signale (« Reconnectez-vous pour envoyer… », même compte uniquement) ; la file attend.
  La déconnexion volontaire efface la copie locale, avec un avertissement s'il reste des modifications non envoyées.
  Les sessions déjà ouvertes avant cette version restent ouvertes (l'adresse du compte est lue dans le jeton).
- **Un autre compte sur le même appareil** : la copie locale du compte précédent est effacée avant d'ouvrir la sienne.
- **Coupure ≠ erreur** : pas de réseau (0) ou réponse « passerelle » (502, 503, 504, ce que renvoie le service worker sans
  réseau) = « Hors connexion ». Nouvel essai 5 s, 10 s, 20 s… jusqu'à 5 min, envoi immédiat au retour du réseau.
- **Heures en UTC** en base, quel que soit le réglage de PHP (`Kernel::boot`) : trouvé en testant, une heure enregistrée
  sans fuseau puis relue dans un autre faussait la comparaison des modifications.
- **Polices** gardées par le service worker (sinon l'application hors ligne s'affichait avec la police du système).
- Les **routes classiques restent** (avec leurs tests) : la version de l'application encore en cache sur l'iPhone continue de
  fonctionner jusqu'au toucher sur « Nouvelle version disponible ».
- **Migration `Version20261215000000`** : colonnes `rev` et `updated_at` sur les six tables du planning, `sync_rev`,
  `sync_floor`, `settings_rev`, `settings_updated_at` sur le compte, tables `tombstone` et `sync_op`. Aucune donnée existante
  modifiée (leur `updated_at` prend l'heure de la migration). Vérifiée sur la base MySQL locale (253 jours intacts, schéma en
  phase). En production : **sauvegarde de la base avant**, et seulement sur ordre de Yoann.
- **Testé** : 15 tests API de synchronisation, 24 tests front du moteur et de la file (faux serveur : sans réseau, relance,
  coupure pendant l'envoi, refus, Annuler, deux appareils, session expirée) et essais dans le navigateur, serveur arrêté
  (`docs/tests-hors-connexion.md`). **Pas encore testé sur un vrai iPhone** (mode avion, application installée) : à faire
  avec Yoann avant le déploiement ; c'est aussi là qu'on vérifiera la durée de conservation des données sur iOS.

## 15/12/2026 — sécurité et préparation à l'ouverture (partie B)

Décision de Yoann : préparer l'ouverture à d'autres utilisatrices **dans le code et les règles seulement** ; ne rien changer
à l'hébergement AlwaysData, aucun envoi d'e-mails de compte en production. État point par point : `docs/SECURITE.md`.

- **Jetons : accès court + cookie de renouvellement**, plutôt que garder le jeton de 30 jours dans `localStorage`.
  - Avant : un jeton volé (par exemple par un script injecté) valait 30 jours et ne pouvait pas être révoqué.
  - Maintenant : jeton d'accès de 15 minutes **en mémoire** (jamais écrit sur le disque) ; la session tient par un cookie
    **HttpOnly** (illisible par le JavaScript), **SameSite=Strict** (jamais envoyé par un autre site), limité à `/api/auth`,
    haché en base, **renouvelé à chaque usage** ; un ancien cookie rejoué alors que son remplaçant a servi ferme toutes les
    sessions de l'appareil (vol probable). Front et API étant sur le même domaine, le cookie ne pose aucun problème de CORS.
  - **Compatible hors connexion** : sans réseau, rien n'expire côté appareil (l'application lit sa copie locale) ; au retour
    du réseau, le cookie redonne un jeton. Une réponse perdue pendant un renouvellement (réseau mobile) ne déconnecte pas :
    si le cookie de remplacement n'a jamais servi, l'appareil peut recommencer.
  - **Révocation** : version des jetons par compte, écrite dans chaque jeton et vérifiée à chaque appel (une requête par
    appel, négligeable ici). « Se déconnecter de tous les appareils », changement ou réinitialisation du mot de passe et
    désactivation l'augmentent.
  - Compromis assumés : un jeton d'accès volé reste valable 15 minutes au plus (sauf déconnexion générale, immédiate) ;
    sans « Rester connectée », la session dure jusqu'à la fermeture du navigateur (24 h au plus).
  - **Transition sans reconnexion** : les jetons de 30 jours déjà émis (sans version) restent acceptés jusqu'à leur
    expiration ; la nouvelle version de l'application les échange une fois contre un cookie, puis les efface. L'ancienne
    version encore en cache sur l'iPhone, elle, ne sait pas renouveler : après 15 minutes elle redemanderait le mot de passe.
    **Toucher « Mettre à jour » dès l'affichage de « Nouvelle version disponible »** évite ce cas.
- **Inscription par invitation seulement** (`app:invite`), jamais publique. Une invitation adressée à une adresse précise
  vaut vérification de l'adresse (l'administrateur l'a choisie) ; une invitation ouverte demande la vérification par e-mail.
- **E-mails de compte désactivés** (`ACCOUNT_EMAILS=0`) avec un transport séparé (`ACCOUNT_MAILER_DSN`) : le SMTP des
  rappels de fin de contrat, déjà configuré en production, ne sert donc **pas** pour ces e-mails. « Mot de passe oublié »
  dit alors de demander à l'administrateur, et le changement d'adresse est masqué. En local, transport « fichier » maison.
- **Liens de compte avec le jeton après « # »** : jamais envoyé au serveur dans l'adresse, donc jamais dans un journal ;
  retiré de la barre d'adresse dès son utilisation.
- **Mots de passe** : 12 caractères, pas de règle de composition, liste locale de mots de passe courants plutôt que
  l'API « Have I Been Pwned » (aucun appel extérieur, fonctionne sans réseau côté serveur). Mots de passe existants non revérifiés.
- **Filtre Doctrine de propriétaire** en plus des contrôles de chaque route (défense en profondeur), actif seulement pendant
  une requête HTTP authentifiée et coupé à sa fin (trouvé en testant : sinon il restait actif pour une commande lancée dans
  le même processus). Littéral hexadécimal pour MySQL / MariaDB, converti en texte pour SQLite (tests).
- **Corrigé en route** : les anciennes routes reprenaient l'identifiant envoyé pour une nouvelle infirmière (« Enregistrer
  le cabinet ») ; un identifiant d'un autre compte provoquait une erreur 500. L'identifiant est maintenant toujours créé par
  le serveur.
- **Politique de contenu stricte** (pas de script en ligne) : l'optimisation d'Angular qui injectait un petit script pour
  charger la feuille de style est désactivée (`inlineCritical: false`). Les en-têtes ont une seule source (`SecurityHeaders`),
  recopiée dans `.htaccess` et vérifiée par un test. Redirection HTTPS et en-têtes dans `.htaccess` : **à vérifier d'abord
  sur la démo** après déploiement (même serveur).
- **Journaux** : Monolog ajouté (sécurité 180 jours, erreurs 30 jours, fichiers dans `var/log/` du serveur) ; requêtes SQL
  jamais journalisées (elles contiendraient les pense-bêtes).
- **Sauvegarde** : `bin/backup` / `bin/restore` en PHP (lisent `DATABASE_URL`, mot de passe passé par un fichier temporaire).
  Restauration testée en local dans la base elle-même (le compte local n'a pas le droit de créer une autre base).
- **Dépendances** : `lcobucci/jwt` 5.7.0 (alerte ECDSA sans effet ici, RS256), `css-what` (outil de compilation) ; vérification
  GitHub (tests, `composer audit`, `npm audit`, gitleaks) et Dependabot (Symfony limité à la LTS 7.4).
- **Migration `Version20261215120000`** : `token_version`, `email_verified_at` (rempli pour les comptes existants),
  `pending_email`, `disabled_at` sur le compte ; tables `refresh_token` et `account_token`. Vérifiée sur la base MySQL locale.
- **Pas fait / à décider** : durées de conservation, compte inactif, double authentification, polices hébergées sur le
  serveur (Google Fonts reçoit l'adresse IP), avis juridique (voir `docs/SECURITE.md`).
- **Testé** : 102 tests API, 66 tests front ; dans le navigateur : reprise d'une ancienne session, invitation, mot de passe
  trop courant refusé, rechargement sans reconnexion, politique de contenu sans violation, suppression du compte en trois
  temps. **Pas encore sur un vrai iPhone.**
- **Déployé le 15/12/2026** (accord de Yoann), d'abord sur la démo puis en production. Sauvegardes avant les migrations :
  `~/sauvegardes/demo/planning-2026-12-15-1242.sql.gz` (démo), `~/sauvegardes/planning-2026-12-15-1243.sql.gz`
  (`~/sauvegarde-planning.sh`) et `~/sauvegardes/bin-backup/planning-2026-12-15-1243.sql.gz` (`bin/backup`, première
  utilisation réelle). Puis `git pull`, `composer install --no-dev`, `composer dump-env prod` (nouvelles variables :
  jeton de 15 minutes, `ACCOUNT_EMAILS=0`), les deux migrations, vidage du cache, nouveau front.
  Vérifié : HTTP → HTTPS en une redirection (pas de boucle), HSTS et politique de contenu sur la page, politique stricte
  sur l'API (corrigé pendant l'essai sur la démo : `.htaccess` lisait l'adresse après réécriture, d'où `THE_REQUEST`),
  cookie de session Secure / HttpOnly / SameSite=Strict limité à `/demo/api/auth` sur la démo, renouvellement et
  synchronisation sur la démo ; en production : données identiques (1 compte, 4 cabinets, 8 infirmières, 122 jours,
  51 repos, 5 pense-bêtes, 2 rendez-vous), rappels de fin de contrat toujours configurés, e-mails de compte désactivés.
  Le navigateur intégré utilisé pour vérifier refuse les service workers des sites distants (même erreur sur l'ancienne
  version) : le mode hors connexion en ligne reste **à vérifier sur l'iPhone**.
- **15/12/2026, soir** : essais sur l'iPhone de l'utilisatrice (mode avion, application installée) validés par Yoann
  (`docs/tests-hors-connexion.md`). Reste à observer la conservation des données sur plusieurs jours.
