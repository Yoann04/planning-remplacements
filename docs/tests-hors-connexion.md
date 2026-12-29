# Journal des essais — mode hors connexion

## Tests automatiques (15/12/2026)

| Suite | Ce qui est vérifié | Résultat |
|---|---|---|
| `api/tests/Api/SyncTest.php` (15 tests) | Identifiants créés sur l'appareil ; renvoi d'une même opération sans effet ; la dernière modification gagne (modification et suppression) ; traces de suppression et retour d'une ligne (Annuler) ; suppression d'un cabinet hors ligne avec tout ce qui en dépend ; infirmière supprimée (jours gardés) ; règles revérifiées avec messages (repos sur un cabinet, infirmière manquante, durée, dates, couleur, longueur, opération illisible, cabinet passé en veille) ; refus non mémorisé (Réessayer) ; repos retiré par un cabinet ; même jour ajouté sur deux appareils ; un seul repos par jour ; réglages et anciennes routes visibles dans les changements ; heure d'appareil dans le futur ; pages ; purge et rechargement complet ; isolation entre comptes (identifiants étrangers, opId d'un autre compte) ; requêtes invalides. | ✅ |
| `api/tests/Unit/RulesParityTest.php` + `web/src/app/core/stats.spec.ts` | Mêmes compteurs côté serveur et côté appareil sur les cas de `shared/regles-cas.json`. | ✅ |
| `web/src/app/core/engine.spec.ts` (9 tests) | Règles du moteur identiques au serveur ; cascade des suppressions ; « Annuler » remet exactement l'état d'avant ; vue = copie + file ; changements reçus. | ✅ |
| `web/src/app/core/sync.service.spec.ts` (12 tests, faux serveur) | Ajouter / modifier / supprimer sans réseau puis envoi au retour ; réponse 504 = hors connexion ; application relancée sans réseau (file et planning gardés) ; coupure pendant l'envoi (réponse perdue, pas de doublon) ; coupure avant l'envoi (nouvel essai automatique) ; refus gardé « à revoir », Réessayer, Abandonner ; Annuler avant et après envoi ; Annuler une suppression (même identifiant) ; deux appareils sur le même jour ; session expirée (rien d'effacé, envoi après reconnexion) ; première ouverture sans réseau ; autre compte sur le même appareil. | ✅ |

## Essais dans le navigateur (15/12/2026)

Application compilée, servie par `scripts/serveur-local.php` (comme en production, service worker actif), base MySQL
locale, compte de démonstration (données fictives). « Sans réseau » = serveur arrêté.

| Essai | Résultat |
|---|---|
| Ouvrir l'application, serveur arrêté, rechargement de la page | ✅ planning complet affiché, pastille « Hors connexion » |
| Ajouter un cabinet sur un jour de repos, sans réseau | ✅ « Cabinet ajouté · repos retiré » avec Annuler ; pastille « Hors connexion · 1 en attente d'envoi » |
| Relancer l'application, toujours sans réseau | ✅ le jour ajouté est toujours là, toujours en attente |
| Remettre le serveur | ✅ envoi automatique, « Tout est enregistré » ; en base : le jour avec l'heure de l'appareil, le repos supprimé avec sa trace |
| Repos noté hors ligne, cabinet ajouté entre-temps sur le même après-midi par un autre appareil | ✅ au retour : « 1 modification à revoir », écran avec le motif, « Voir le jour », « Réessayer », « Abandonner » (confirmation) |
| Pense-bête ajouté hors ligne, Mon activité hors ligne | ✅ compteurs calculés sur l'appareil, « 1 modification en attente d'envoi (hors connexion) », dernière synchronisation |

Captures : `docs/captures/15-hors-connexion.png`, `docs/captures/16-modifications-a-revoir.jpg`.

Non couvert ici : pas de navigateur automatisé dans le dépôt (Playwright demanderait de télécharger des navigateurs) ;
les essais ci-dessus ont été faits à la main avec le navigateur intégré.

## À faire sur un vrai iPhone, avec Yoann (avant le déploiement)

Application installée sur l'écran d'accueil, **jamais fait jusqu'ici** :

1. Ouvrir l'application une fois avec réseau (la nouvelle version se charge), puis passer en **mode avion**.
2. Fermer complètement l'application (balayer vers le haut), la rouvrir : elle doit s'ouvrir avec le planning.
3. Ajouter un jour, modifier un repos, écrire un pense-bête : pastille « Hors connexion · N en attente d'envoi ».
4. Fermer et rouvrir l'application, toujours en mode avion : tout doit être là.
5. Couper le mode avion, revenir dans l'application : « Tout est enregistré » en quelques secondes ; vérifier sur un autre
   appareil (ou dans Mon activité après rechargement) que les modifications sont arrivées.
6. Toucher « Annuler » juste après une modification faite en mode avion : elle doit disparaître.
7. Après une **mise à jour** de l'application (« Nouvelle version disponible »), en mode avion : les données et la file
   doivent toujours être là.
8. Conservation des données : laisser l'application plusieurs jours sans l'ouvrir, puis l'ouvrir en mode avion.
   (Safari peut effacer les données d'un **site** non utilisé pendant 7 jours ; une application **installée sur l'écran
   d'accueil** n'est pas concernée d'après la documentation de WebKit. L'application demande aussi au navigateur de garder
   ses données, `navigator.storage.persist()`. À confirmer sur l'appareil.)

| Date | Essai | Résultat | Remarques |
|---|---|---|---|
| 15/12/2026 | Essais 1 à 7 sur l'iPhone de l'utilisatrice, application installée, avec Yoann | ✅ | Compte rendu de Yoann : « tous les tests sont validés ». |
| | Essai 8 (conservation des données après plusieurs jours sans ouvrir l'application) | à confirmer | Demande plusieurs jours : à noter ici au prochain constat. |
