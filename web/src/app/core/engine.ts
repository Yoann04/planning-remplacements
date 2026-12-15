import { todayKey } from './dates';
import { Cabinet, Note, NoteScope, Nurse, PersonalEvent, Planning, Rest, Slot, WorkDay, Zone } from './models';
import { autoCode, overlaps, slotValue } from './rules';
import { uuidv7 } from './uuid';

/**
 * Moteur du mode hors connexion (fonctions pures, testées dans engine.spec.ts).
 *
 * L'écran affiche toujours la « vue » : la dernière copie reçue du serveur, plus les modifications de l'appareil
 * pas encore confirmées (la file d'envoi). Chaque modification de l'utilisatrice est traduite ici en opérations
 * sur UNE ligne (créer / modifier = put, supprimer = delete), avec les mêmes règles que le serveur
 * (api/src/Service/PlanningService.php, CabinetService.php) ; le serveur les revérifie à l'arrivée.
 */

export type EntityType = 'cabinet' | 'nurse' | 'workday' | 'rest' | 'note' | 'event';
export type OpType = EntityType | 'settings';

/** Une opération telle qu'elle part au serveur (POST /api/sync). */
export interface WireOp { opId: string; at: string; type: OpType; action: 'put' | 'delete'; id: string | null; data?: Record<string, unknown> | null }

/**
 * Opération dans la file d'envoi :
 *  - pending : pas encore partie ; sending : en route ; done : acceptée, en attente de la copie du serveur ;
 *  - dropped : inutile (le serveur avait plus récent, ou le même jour existait déjà) ;
 *  - rejected : refusée par le serveur (règle du planning) → « Modifications à revoir », jamais jetée en silence.
 */
export interface QueuedOp extends WireOp {
  actionId: string;
  status: 'pending' | 'sending' | 'done' | 'dropped' | 'rejected';
  error?: string;
  /** Description en français pour l'écran « Modifications à revoir ». */
  label: string;
  /** Jour concerné (pour « Voir le jour »). */
  date?: string;
}

export type Draft = Omit<WireOp, 'opId' | 'at'> & { label?: string; date?: string };

/** Erreur de saisie (même message que l'API) : rien n'est enregistré. */
export class RuleError extends Error {}

const KEY: Record<EntityType, keyof Omit<Planning, 'user' | 'rev'>> = {
  cabinet: 'cabinets', nurse: 'nurses', workday: 'days', rest: 'rests', note: 'notes', event: 'events',
};
/** Ordre de création (un parent avant ses enfants) ; les suppressions se font dans l'ordre inverse. */
const ORDER: EntityType[] = ['cabinet', 'nurse', 'workday', 'rest', 'note', 'event'];

export const EMPTY_PLANNING: Planning = { user: { email: '', zone: 'A' }, cabinets: [], nurses: [], days: [], rests: [], notes: [], events: [], rev: 0 };

type Row = { id: string };
const rows = (p: Planning, t: EntityType) => p[KEY[t]] as Row[];
const withRows = (p: Planning, t: EntityType, list: Row[]): Planning => ({ ...p, [KEY[t]]: list });

/** Applique une opération à un planning (sans le modifier : renvoie une copie). */
export function applyOp(p: Planning, op: Pick<WireOp, 'type' | 'action' | 'id' | 'data'>): Planning {
  if (op.type === 'settings') return op.data?.['zone'] ? { ...p, user: { ...p.user, zone: op.data['zone'] as Zone } } : p;
  const t = op.type, id = op.id!;
  if (op.action === 'put') {
    const row = { ...(op.data as object), id } as Row;
    let next = withRows(p, t, upsert(rows(p, t), row));
    // Un seul repos par jour (comme la contrainte du serveur).
    if (t === 'rest') next = withRows(next, 'rest', next.rests.filter(r => r.id === id || r.date !== (row as Rest).date));
    return next;
  }
  // Suppression, avec les mêmes conséquences que sur le serveur.
  let next = withRows(p, t, rows(p, t).filter(r => r.id !== id));
  if (t === 'cabinet') {
    const nurses = new Set(next.nurses.filter(n => n.cabinetId === id).map(n => n.id));
    next = {
      ...next,
      nurses: next.nurses.filter(n => n.cabinetId !== id),
      days: next.days.filter(d => d.cabinetId !== id),
      notes: next.notes.filter(n => n.cabinetId !== id && !(n.nurseId && nurses.has(n.nurseId))),
    };
  } else if (t === 'nurse') {
    next = { ...next, days: next.days.map(d => (d.nurseId === id ? { ...d, nurseId: null } : d)), notes: next.notes.filter(n => n.nurseId !== id) };
  }
  return next;
}

function upsert(list: Row[], row: Row): Row[] {
  const i = list.findIndex(r => r.id === row.id);
  if (i < 0) return [...list, row];
  const copy = list.slice();
  copy[i] = row;
  return copy;
}

/** Changement reçu du serveur (GET /api/sync/changes) : d = null pour une suppression. */
export interface Change { t: OpType; id?: string; d: Record<string, unknown> | null }

/** Applique les changements du serveur à sa copie locale (pas de cascade : le serveur envoie chaque ligne). */
export function applyChanges(p: Planning, changes: Change[], rev: number): Planning {
  let next = p;
  for (const c of changes) {
    if (c.t === 'settings') next = { ...next, user: { ...next.user, zone: c.d!['zone'] as Zone } };
    else if (c.d === null) next = withRows(next, c.t, rows(next, c.t).filter(r => r.id !== c.id));
    else next = withRows(next, c.t, upsert(rows(next, c.t), c.d as unknown as Row));
  }
  return { ...next, rev };
}

/** Ce que voit l'utilisatrice : la copie du serveur + ses modifications pas encore confirmées. */
export function buildView(server: Planning, queue: QueuedOp[]): Planning {
  return queue.filter(o => o.status !== 'rejected' && o.status !== 'dropped').reduce(applyOp, server);
}

/**
 * Opérations qui défont une modification (bouton « Annuler ») : chaque ligne touchée revient à son état d'avant.
 * Suppressions d'abord (enfants avant parents), puis remises en place (parents avant enfants).
 */
export function inverseOps(before: Planning, after: Planning): Draft[] {
  const dels: Draft[] = [], puts: Draft[] = [];
  for (const t of ORDER) {
    const b = new Map(rows(before, t).map(r => [r.id, r])), a = new Map(rows(after, t).map(r => [r.id, r]));
    for (const [id, row] of a) {
      const old = b.get(id);
      if (!old) dels.push({ type: t, action: 'delete', id });
      else if (JSON.stringify(old) !== JSON.stringify(row)) puts.push({ type: t, action: 'put', id, data: strip(old) });
    }
    for (const [id, old] of b) if (!a.has(id)) puts.push({ type: t, action: 'put', id, data: strip(old) });
  }
  if (before.user.zone !== after.user.zone) puts.push({ type: 'settings', action: 'put', id: null, data: { zone: before.user.zone } });
  return [...dels.reverse(), ...puts];
}

const strip = (r: Row): Record<string, unknown> => { const { id: _, ...rest } = r as Row & Record<string, unknown>; return rest; };

// ---------------------------------------------------------------------------------------------------------------
// Modifications de l'utilisatrice (mêmes noms, mêmes résultats et mêmes messages que les routes de l'API).

export interface Outcome { drafts: Draft[]; result: Record<string, unknown> }

const put = (type: EntityType, id: string, data: Record<string, unknown>, label: string, date?: string): Draft => ({ type, action: 'put', id, data, label, date });
const del = (type: EntityType, id: string, label: string, date?: string): Draft => ({ type, action: 'delete', id, label, date });
const dayData = (d: Omit<WorkDay, 'id'>) => ({ date: d.date, cabinetId: d.cabinetId, nurseId: d.nurseId, slot: d.slot });
const SLOT_WORD: Record<Slot, string> = { full: 'journée', am: 'matin', pm: 'après-midi' };

function cabinet(p: Planning, id: string): Cabinet {
  return p.cabinets.find(c => c.id === id) ?? fail('Cabinet introuvable.');
}
function fail(msg: string): never {
  throw new RuleError(msg);
}
function checkNurse(p: Planning, cab: Cabinet, nurseId: string | null): void {
  if (nurseId) {
    const n = p.nurses.find(x => x.id === nurseId) ?? fail('Infirmière introuvable.');
    if (n.cabinetId !== cab.id) fail("Cette infirmière n'appartient pas à ce cabinet.");
  } else if (p.nurses.some(n => n.cabinetId === cab.id)) fail("Choisissez l'infirmière remplacée.");
}
const checkActive = (c: Cabinet) => { if (!c.active) fail('Ce cabinet est en veille : réactivez-le dans sa fiche pour y ajouter des jours.'); };
const restClashes = (p: Planning, date: string, slot: Slot) => p.days.some(d => d.date === date && overlaps(d.slot, slot));
const restOn = (p: Planning, date: string) => p.rests.find(r => r.date === date);

/** Ajoute un cabinet sur plusieurs dates ; doublons exacts ignorés ; un repos qui chevauche est retiré. */
export function addDays(p: Planning, dates: string[], cabinetId: string, nurseId: string | null, slot: Slot): Outcome {
  if (!dates.length) fail('Choisissez au moins un jour.');
  const cab = cabinet(p, cabinetId);
  checkActive(cab);
  checkNurse(p, cab, nurseId);
  const drafts: Draft[] = [];
  let added = 0, duplicates = 0, restsRemoved = 0;
  for (const date of dates) {
    if (p.days.some(d => d.date === date && d.cabinetId === cabinetId && d.nurseId === nurseId && d.slot === slot)) { duplicates++; continue; }
    const r = restOn(p, date);
    if (r && overlaps(r.slot, slot)) { drafts.push(del('rest', r.id, 'Repos retiré', date)); restsRemoved++; }
    drafts.push(put('workday', uuidv7(), dayData({ date, cabinetId, nurseId, slot }), `${cab.name} (${SLOT_WORD[slot]})`, date));
    added++;
  }
  return { drafts, result: { added, duplicates, restsRemoved } };
}

export function updateDay(p: Planning, id: string, cabinetId: string, nurseId: string | null, slot: Slot): Outcome {
  const day = p.days.find(d => d.id === id) ?? fail('Jour introuvable.');
  const cab = cabinet(p, cabinetId);
  if (day.cabinetId !== cabinetId) checkActive(cab);
  checkNurse(p, cab, nurseId);
  const drafts: Draft[] = [put('workday', id, dayData({ ...day, cabinetId, nurseId, slot }), `${cab.name} (${SLOT_WORD[slot]})`, day.date)];
  const r = restOn(p, day.date);
  const restRemoved = !!r && overlaps(r.slot, slot);
  if (restRemoved) drafts.push(del('rest', r!.id, 'Repos retiré', day.date));
  return { drafts, result: { restRemoved } };
}

export function deleteDay(p: Planning, id: string): Outcome {
  const day = p.days.find(d => d.id === id) ?? fail('Jour introuvable.');
  return { drafts: [del('workday', id, `Suppression : ${cabinetName(p, day.cabinetId)}`, day.date)], result: {} };
}

/** Repos voulus sur plusieurs jours ; avec toggle (mode ajout), retirés si tous les jours libres les ont déjà. */
export function setRests(p: Planning, dates: string[], slot: Slot, toggle: boolean): Outcome {
  if (!dates.length) fail('Choisissez au moins un jour.');
  const free = dates.filter(d => !restClashes(p, d, slot));
  const skipped = dates.length - free.length;
  const current = free.map(d => restOn(p, d));
  const allSame = free.length > 0 && current.every(r => r?.slot === slot);
  const drafts: Draft[] = [];
  free.forEach((date, i) => {
    const r = current[i];
    if (toggle && allSame) drafts.push(del('rest', r!.id, 'Repos retiré', date));
    else drafts.push(put('rest', r?.id ?? uuidv7(), { date, slot }, `Repos voulu (${SLOT_WORD[slot]})`, date));
  });
  const removed = toggle && allSame ? free.length : 0;
  return { drafts, result: { set: free.length - removed, removed, skipped } };
}

export function setRest(p: Planning, date: string, slot: Slot): Outcome {
  if (restClashes(p, date, slot)) fail("Ce jour a déjà un cabinet sur cette période. Choisissez une autre durée ou supprimez d'abord le cabinet.");
  return setRests(p, [date], slot, false);
}

export function deleteRest(p: Planning, date: string): Outcome {
  const r = restOn(p, date) ?? fail('Aucun repos ce jour-là.');
  return { drafts: [del('rest', r.id, 'Repos retiré', date)], result: {} };
}

export interface CabinetPayload { name: string; code: string; color: string; nurses: { id?: string; name: string }[]; notes: { id?: string; text: string }[] }

/** Cabinet avec ses infirmières et ses pense-bêtes (écran « Modifier le cabinet »), comme CabinetService::save. */
export function saveCabinet(p: Planning, id: string | null, c: CabinetPayload): Outcome {
  const name = c.name.trim();
  if (!name) fail('Donnez un nom au cabinet.');
  if (name.length > 80) fail('Nom trop long (80 caractères au maximum).');
  const rawCode = (c.code ?? '').trim();
  if (rawCode && !/^\p{L}{1,3}$/u.test(rawCode)) fail('Les initiales doivent faire 1 à 3 lettres.');
  if (!/^#[0-9A-Fa-f]{6}$/.test(c.color)) fail('Couleur invalide.');
  const old = id ? cabinet(p, id) : null;
  const cabId = id ?? uuidv7();
  const code = (rawCode || autoCode(name) || name.slice(0, 2)).toUpperCase();
  const drafts: Draft[] = [put('cabinet', cabId, { name, code, color: c.color.toUpperCase(), active: old?.active ?? true }, `Cabinet ${name}`)];

  const existing = new Map(p.nurses.filter(n => n.cabinetId === cabId).map(n => [n.id, n]));
  for (const n of c.nurses) {
    const nm = n.name.trim();
    if (!nm) fail("Donnez un nom à l'infirmière.");
    if (nm.length > 80) fail('Nom trop long (80 caractères au maximum).');
    const ex = n.id ? existing.get(n.id) : undefined;
    if (ex) {
      existing.delete(ex.id);
      if (ex.name !== nm) drafts.push(put('nurse', ex.id, { cabinetId: cabId, name: nm, contractEnd: ex.contractEnd ?? null }, `Infirmière ${nm}`));
    } else {
      if (n.id && p.nurses.some(x => x.id === n.id)) fail('Cette infirmière appartient à un autre cabinet.');
      drafts.push(put('nurse', n.id ?? uuidv7(), { cabinetId: cabId, name: nm, contractEnd: null }, `Infirmière ${nm}`));
    }
  }
  for (const gone of existing.values()) drafts.push(del('nurse', gone.id, `Infirmière ${gone.name} retirée`));

  const notes = new Map(p.notes.filter(n => n.scope === 'cabinet' && n.cabinetId === cabId).map(n => [n.id, n]));
  for (const n of c.notes) {
    const text = n.text.trim();
    if (!text) fail("Écrivez d'abord le pense-bête.");
    if (text.length > 500) fail('Pense-bête trop long (500 caractères au maximum).');
    const ex = n.id ? notes.get(n.id) : undefined;
    if (ex) {
      notes.delete(ex.id);
      if (ex.text !== text) drafts.push(put('note', ex.id, noteData(ex, text), 'Pense-bête'));
    } else {
      drafts.push(put('note', uuidv7(), { scope: 'cabinet', date: null, cabinetId: cabId, nurseId: null, text }, 'Pense-bête'));
    }
  }
  for (const gone of notes.values()) drafts.push(del('note', gone.id, 'Pense-bête retiré'));
  return { drafts, result: { cabinetId: cabId } };
}

export function deleteCabinet(p: Planning, id: string): Outcome {
  const c = cabinet(p, id);
  return { drafts: [del('cabinet', id, `Suppression du cabinet ${c.name}`)], result: { days: p.days.filter(d => d.cabinetId === id).length } };
}

/** Mettre en veille / réactiver : rien n'est supprimé ; renvoie les jours encore prévus. */
export function setCabinetActive(p: Planning, id: string, active: boolean, today = todayKey()): Outcome {
  const c = cabinet(p, id);
  const futureDays = p.days.filter(d => d.cabinetId === id && d.date > today).reduce((s, d) => s + slotValue(d.slot), 0);
  const drafts = c.active === active ? [] : [put('cabinet', id, { name: c.name, code: c.code, color: c.color, active }, `${active ? 'Réactivation' : 'Mise en veille'} : ${c.name}`)];
  return { drafts, result: { active, futureDays } };
}

export function addEvents(p: Planning, dates: string[], slot: Slot, label: string): Outcome {
  if (!dates.length) fail('Choisissez au moins un jour.');
  const text = label.trim() || 'RDV perso';
  if (text.length > 80) fail('Texte trop long (80 caractères au maximum).');
  return { drafts: dates.map(date => put('event', uuidv7(), { date, slot, label: text }, `Rendez-vous perso : ${text}`, date)), result: { added: dates.length } };
}

export function updateEvent(p: Planning, id: string, slot: Slot, label: string): Outcome {
  const e = p.events.find(x => x.id === id) ?? fail('Rendez-vous introuvable.');
  const text = label.trim() || 'RDV perso';
  if (text.length > 80) fail('Texte trop long (80 caractères au maximum).');
  return { drafts: [put('event', id, { date: e.date, slot, label: text }, `Rendez-vous perso : ${text}`, e.date)], result: {} };
}

export function deleteEvent(p: Planning, id: string): Outcome {
  const e = p.events.find(x => x.id === id) ?? fail('Rendez-vous introuvable.');
  return { drafts: [del('event', id, `Rendez-vous perso supprimé : ${e.label}`, e.date)], result: {} };
}

export function setContract(p: Planning, nurseId: string, end: string | null): Outcome {
  const n = p.nurses.find(x => x.id === nurseId) ?? fail('Infirmière introuvable.');
  if (end !== null && !validDate(end)) fail('Date invalide.');
  return { drafts: [put('nurse', nurseId, { cabinetId: n.cabinetId, name: n.name, contractEnd: end }, `Fin de contrat : ${n.name}`)], result: {} };
}

export function createNote(p: Planning, n: { scope: NoteScope; text: string; date?: string; cabinetId?: string; nurseId?: string }): Outcome {
  const text = checkNoteText(n.text);
  if (n.scope === 'day' && !(n.date && validDate(n.date))) fail('Indiquez le jour.');
  if (n.scope === 'cabinet' && !p.cabinets.some(c => c.id === n.cabinetId)) fail('Choisissez un cabinet.');
  if (n.scope === 'nurse' && !p.nurses.some(x => x.id === n.nurseId)) fail('Choisissez une infirmière.');
  const data = { scope: n.scope, date: n.scope === 'day' ? n.date! : null, cabinetId: n.scope === 'cabinet' ? n.cabinetId! : null, nurseId: n.scope === 'nurse' ? n.nurseId! : null, text };
  return { drafts: [put('note', uuidv7(), data, 'Pense-bête', data.date ?? undefined)], result: {} };
}

export function updateNote(p: Planning, id: string, text: string): Outcome {
  const n = p.notes.find(x => x.id === id) ?? fail('Pense-bête introuvable.');
  return { drafts: [put('note', id, noteData(n, checkNoteText(text)), 'Pense-bête', n.date ?? undefined)], result: {} };
}

export function deleteNote(p: Planning, id: string): Outcome {
  const n = p.notes.find(x => x.id === id) ?? fail('Pense-bête introuvable.');
  return { drafts: [del('note', id, 'Pense-bête supprimé', n.date ?? undefined)], result: {} };
}

export function setZone(_p: Planning, zone: Zone): Outcome {
  return { drafts: [{ type: 'settings', action: 'put', id: null, data: { zone }, label: 'Zone de vacances' }], result: {} };
}

const noteData = (n: Note, text: string) => ({ scope: n.scope, date: n.date, cabinetId: n.cabinetId, nurseId: n.nurseId, text });
function checkNoteText(t: string): string {
  const text = t.trim();
  if (!text) fail("Écrivez d'abord le pense-bête.");
  if (text.length > 500) fail('Pense-bête trop long (500 caractères au maximum).');
  return text;
}
const cabinetName = (p: Planning, id: string) => p.cabinets.find(c => c.id === id)?.name ?? 'Cabinet';
function validDate(k: string): boolean {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(k);
  if (!m) return false;
  const y = +m[1], mo = +m[2], d = +m[3], dt = new Date(Date.UTC(y, mo - 1, d));
  return y >= 2000 && y <= 2100 && dt.getUTCMonth() === mo - 1 && dt.getUTCDate() === d;
}

// Types réexportés pour les tests.
export type { Nurse, PersonalEvent, Rest, WorkDay };
