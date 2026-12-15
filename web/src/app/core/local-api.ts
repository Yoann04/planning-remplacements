import { Injectable, inject } from '@angular/core';
import * as engine from './engine';
import { CabinetPayload } from './engine';
import { Mutation, NoteScope, Planning, Slot, Zone } from './models';
import { SyncService } from './sync.service';

/**
 * Mêmes méthodes que les modifications d'ApiService, mais appliquées sur l'appareil (mode hors connexion) :
 * le résultat est immédiat, l'envoi au serveur suit en arrière-plan. undoId = identifiant de la modification locale.
 */
@Injectable({ providedIn: 'root' })
export class LocalApi {
  private sync = inject(SyncService);

  private async run(cmd: (p: Planning) => engine.Outcome): Promise<Mutation> {
    const { result, actionId } = await this.sync.perform(cmd);
    return { ...result, planning: this.sync.view(), undoId: actionId };
  }

  setZone = (zone: Zone) => this.run(p => engine.setZone(p, zone));

  addDays = (dates: string[], cabinetId: string, nurseId: string | null, slot: Slot) => this.run(p => engine.addDays(p, dates, cabinetId, nurseId, slot));
  updateDay = (id: string, cabinetId: string, nurseId: string | null, slot: Slot) => this.run(p => engine.updateDay(p, id, cabinetId, nurseId, slot));
  deleteDay = (id: string) => this.run(p => engine.deleteDay(p, id));

  setRests = (dates: string[], slot: Slot, toggle: boolean) => this.run(p => engine.setRests(p, dates, slot, toggle));
  setRest = (date: string, slot: Slot) => this.run(p => engine.setRest(p, date, slot));
  deleteRest = (date: string) => this.run(p => engine.deleteRest(p, date));

  createCabinet = (c: CabinetPayload) => this.run(p => engine.saveCabinet(p, null, c));
  updateCabinet = (id: string, c: CabinetPayload) => this.run(p => engine.saveCabinet(p, id, c));
  deleteCabinet = (id: string) => this.run(p => engine.deleteCabinet(p, id));
  setCabinetActive = (id: string, active: boolean) => this.run(p => engine.setCabinetActive(p, id, active));

  addEvents = (dates: string[], slot: Slot, label: string) => this.run(p => engine.addEvents(p, dates, slot, label));
  updateEvent = (id: string, slot: Slot, label: string) => this.run(p => engine.updateEvent(p, id, slot, label));
  deleteEvent = (id: string) => this.run(p => engine.deleteEvent(p, id));

  setContract = (nurseId: string, end: string | null) => this.run(p => engine.setContract(p, nurseId, end));

  createNote = (n: { scope: NoteScope; text: string; date?: string; cabinetId?: string; nurseId?: string }) => this.run(p => engine.createNote(p, n));
  updateNote = (id: string, text: string) => this.run(p => engine.updateNote(p, id, text));
  deleteNote = (id: string) => this.run(p => engine.deleteNote(p, id));
}
