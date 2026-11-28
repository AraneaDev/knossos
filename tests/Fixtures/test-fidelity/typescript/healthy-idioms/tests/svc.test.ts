import { expect, it, vi } from 'vitest';
import { Svc } from '../src/svc';

// Silent: the read is a promise, never 'x', so the assertion fails every run; it is no echo.
it('un-awaited promise compared with the resolved pin', () => {
  const svc = new Svc();
  vi.spyOn(svc, 'load').mockResolvedValue('x');
  expect(svc.load()).toBe('x');
});

// Genuine: the awaited read is the pinned 'x'.
it('awaited echo of a resolved pin', async () => {
  const svc = new Svc();
  vi.spyOn(svc, 'load').mockResolvedValue('x');
  expect(await svc.load()).toBe('x');
});

// Genuine: `.resolves` reads the pinned 'x'.
it('resolves matcher on a resolved pin', async () => {
  const svc = new Svc();
  vi.spyOn(svc, 'load').mockResolvedValue('x');
  await expect(svc.load()).resolves.toBe('x');
});
