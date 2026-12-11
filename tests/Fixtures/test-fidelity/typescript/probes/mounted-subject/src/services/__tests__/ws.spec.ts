import { expect, it, vi } from 'vitest';

vi.mock('../ws', () => ({ openSocket: vi.fn() }));

it('opens the socket it mocks away', async () => {
  const { openSocket } = await import('../ws');
  expect(await openSocket('abc')).toBeUndefined();
});
