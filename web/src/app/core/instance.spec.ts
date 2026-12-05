import { TestBed } from '@angular/core/testing';
import { describe, expect, it } from 'vitest';
import { ApiService } from './api.service';
import { Instance } from './instance';

const withHealth = async (h: { status: string; demo?: boolean; demoEmail?: string }) => {
  TestBed.resetTestingModule();
  TestBed.configureTestingModule({ providers: [{ provide: ApiService, useValue: { health: () => Promise.resolve(h) } }] });
  const i = TestBed.inject(Instance);
  await new Promise(r => setTimeout(r));
  return i;
};

describe('type d\'instance (démo ou application)', () => {
  it('démo : bandeau et adresse du compte de démo', async () => {
    const i = await withHealth({ status: 'ok', demo: true, demoEmail: 'demo@planning.test' });
    expect(i.demo()).toBe(true);
    expect(i.demoEmail()).toBe('demo@planning.test');
  });

  it("application : ni bandeau ni adresse, même si le serveur en envoyait une", async () => {
    const i = await withHealth({ status: 'ok', demo: false, demoEmail: 'x@y.fr' });
    expect(i.demo()).toBe(false);
    expect(i.demoEmail()).toBeNull();
    const old = await withHealth({ status: 'ok' }); // réponse de l'API actuellement en production
    expect(old.demo()).toBe(false);
    expect(old.demoEmail()).toBeNull();
  });
});
