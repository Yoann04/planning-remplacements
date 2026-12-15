import { Planning, Stats } from './models';
import { overlaps, slotValue } from './rules';

/**
 * Compteurs de « Mon activité », calculés sur l'appareil (fonctionne sans réseau).
 * Même calcul que l'API (api/src/Service/StatsService.php) ; les deux sont vérifiés sur les mêmes cas
 * (shared/regles-cas.json, testés par stats.spec.ts et RulesParityTest.php).
 */
export function computeStats(p: Planning, from: string, to: string, today: string): Stats {
  let total = 0, done = 0;
  const byDate = new Map<string, Planning['days']>();
  const cabinets: Stats['cabinets'] = {};
  const months: Record<string, number> = {};
  const days = p.days.filter(d => d.date >= from && d.date <= to).sort((a, b) => a.date.localeCompare(b.date));
  for (const w of days) {
    const v = slotValue(w.slot), isDone = w.date <= today;
    total += v;
    if (isDone) done += v;
    byDate.set(w.date, [...(byDate.get(w.date) ?? []), w]);
    const c = (cabinets[w.cabinetId] ??= { total: 0, done: 0, todo: 0, nurses: {} });
    c.total += v;
    c[isDone ? 'done' : 'todo'] += v;
    const nid = w.nurseId ?? '-';
    c.nurses[nid] = (c.nurses[nid] ?? 0) + v;
    const m = w.date.slice(0, 7);
    months[m] = (months[m] ?? 0) + v;
  }
  let restDone = 0, restTodo = 0;
  for (const r of p.rests) {
    if (r.date < from || r.date > to) continue;
    if ((byDate.get(r.date) ?? []).some(w => overlaps(w.slot, r.slot))) continue; // repos qui chevauche un cabinet : non compté
    if (r.date <= today) restDone += slotValue(r.slot); else restTodo += slotValue(r.slot);
  }
  const sorted = Object.fromEntries(Object.keys(months).sort().map(k => [k, months[k]]));
  return { from, to, today, days: { total, done, todo: total - done }, rests: { done: restDone, todo: restTodo }, cabinets, months: sorted };
}
