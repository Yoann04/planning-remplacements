/**
 * Identifiant UUID v7 (RFC 9562) créé sur l'appareil : horodaté (les lignes restent rangées dans l'ordre de création)
 * et aléatoire (crypto.getRandomValues). Le serveur accepte l'identifiant proposé et refuse celui d'un autre compte.
 */
export function uuidv7(now = Date.now()): string {
  const b = new Uint8Array(16);
  crypto.getRandomValues(b);
  let ms = now;
  for (let i = 5; i >= 0; i--) { b[i] = ms % 256; ms = Math.floor(ms / 256); }
  b[6] = (b[6] & 0x0f) | 0x70; // version 7
  b[8] = (b[8] & 0x3f) | 0x80; // variante RFC
  const h = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}
