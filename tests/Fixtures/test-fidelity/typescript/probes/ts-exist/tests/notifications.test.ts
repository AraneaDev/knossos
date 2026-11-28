import { expect, it, vi } from 'vitest';
import { sendEmail } from '../src/notifications';
import { Repo } from '../src/repo';

vi.mock('../src/notifications', () => ({
  sendEmail: vi.fn(),
}));

it('asserts only that a module mock exists', () => {
  expect(sendEmail).toBeDefined();
});

it('asserts only that a mocked instance exists', () => {
  const repo = vi.mocked(new Repo());
  const fake = { find: vi.fn().mockReturnValue(1) } as unknown as Repo;
  expect(fake).not.toBeNull();
  expect(repo).toBeDefined();
});
