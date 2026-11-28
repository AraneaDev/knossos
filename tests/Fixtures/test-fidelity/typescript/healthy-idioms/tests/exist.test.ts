import { expect, it, vi } from 'vitest';
import { sendEmail, sendSms } from '../src/mailer';
import { lookup, notify, Store } from '../src/notify';

vi.mock('../src/mailer', () => ({
  sendEmail: vi.fn(),
  sendSms: vi.fn(),
}));

// Genuine (GS-15 (3)): a module-mocked import checked only for existence, and no production runs.
it('a module mock checked only for existence', () => {
  expect(sendEmail).toBeDefined();
});

// Genuine (GS-15 (3)): an object-literal fake checked only for existence, and no production runs.
it('an object-literal fake checked only for existence', () => {
  const fake = { find: vi.fn().mockReturnValue(1) } as unknown as Store;
  expect(fake).not.toBeNull();
});

// Silent: the test runs production code through the fake.
it('a fake handed to production', () => {
  const store = { find: vi.fn().mockReturnValue(1) } as unknown as Store;
  expect(store).toBeDefined();
  expect(lookup(store, 1)).toBe(1);
});

// Silent: production reaches the module mock before the existence check.
it('a module mock production reaches', () => {
  notify('ada');
  expect(sendEmail).toBeTruthy();
});

// Silent: a real object checked for existence.
it('a real object checked for existence', () => {
  const calls = new Map<string, number>();
  expect(calls).toBeDefined();
});

// Silent: a call record is an interaction check, not an existence check.
it('a call record on a module mock', () => {
  expect(sendSms).not.toHaveBeenCalled();
});
