/**
 * Version normale (l'application de l'utilisatrice).
 * apiUrl vide = même domaine que le front (en local, le serveur Angular relaie /api vers Symfony : proxy.conf.json).
 * storageKey = où le jeton de connexion est gardé dans le navigateur.
 */
export const environment = { apiUrl: '', storageKey: 'planning.token' };
