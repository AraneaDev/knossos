import { expect, it, vi } from 'vitest';
import { Catalog, describeItem, type Item } from '../src/catalog';

// Healthy (GS-15 (9)): `null` and `undefined` cast away stand for "nothing
// found", an object cast away is judged as written, and a partial fake cast
// through `unknown` says nothing a scalar would.
it('describes what the catalog holds', () => {
  const catalog = new Catalog();
  const partial = { sku: 'a' };
  vi.spyOn(catalog, 'load').mockReturnValueOnce(null as any);
  vi.spyOn(catalog, 'load').mockReturnValueOnce(undefined as unknown as Item);
  vi.spyOn(catalog, 'load').mockReturnValueOnce({ sku: 'a', title: 'A' } as any);
  vi.spyOn(catalog, 'load').mockReturnValueOnce(partial as unknown as Item);
  vi.spyOn(catalog, 'find').mockReturnValue(undefined);
  expect(describeItem(catalog, 'a')).toContain('none');
});

// Genuine (GS-15 (9)): a string cast away where the member returns an object.
it('describes a sku pinned in place of the item', () => {
  const catalog = new Catalog();
  vi.spyOn(catalog, 'load').mockReturnValue('A-1' as any);
  expect(describeItem(catalog, 'a')).toContain('A');
});

// Healthy: a scalar cast away for a weak type, every property optional,
// which a caller reading `limit ?? 0` tolerates.
it('describes an item whatever hints the catalog holds', () => {
  const catalog = new Catalog();
  vi.spyOn(catalog, 'hints').mockReturnValue('none' as any);
  expect(describeItem(catalog, 'a')).toContain('0');
});
