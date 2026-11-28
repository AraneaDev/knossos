import { vi } from 'vitest';

// Silent: every name the module exports, and nothing else.
export const sendEmail = vi.fn();
export const sendSms = vi.fn();

// Silent: a test-only helper, as Jest's docs write one, and types the mock declares for itself.
export function __setMockData(data: string[]): void {
  void data;
}
export type MailStub = { to: string };
export interface MailCall {
  to: string;
}
