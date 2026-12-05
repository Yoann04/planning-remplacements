/**
 * Instance de démonstration, servie sous /demo (npm run build:demo) : API sous /demo/api et clé de stockage à part,
 * pour que la démo et l'application ne partagent jamais une connexion, même dans le même navigateur.
 */
export const environment = { apiUrl: '/demo', storageKey: 'planning.demo.token' };
