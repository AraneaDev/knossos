import { expect, it, vi } from 'vitest';
import { Rows } from '../src/rows';

async function total(rows: Rows): Promise<number> {
  return (await rows.query<number[]>('select')).length + (await rows.count());
}

// Healthy (Momus ledger.test.ts:10): the caller picks `T`, so no value is held to `Promise<T>`.
it('a spied generic method resolves rows', async () => {
  const rows = new Rows();
  vi.spyOn(rows, 'query').mockResolvedValue([1, 2]);
  vi.spyOn(rows, 'first').mockResolvedValue({ id: 1 });
  expect(await total(rows)).toBe(2);
});

// Genuine: a string for a promise of a number.
it('a spied count resolves a string', async () => {
  const rows = new Rows();
  vi.spyOn(rows, 'count').mockResolvedValue('x');
  expect(await total(rows)).toBe(0);
});
