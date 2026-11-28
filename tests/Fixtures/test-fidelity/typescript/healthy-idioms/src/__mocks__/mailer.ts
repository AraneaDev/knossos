import { vi } from 'vitest';

// Silent: every name the module exports, and nothing else.
export const sendEmail = vi.fn();
export const sendSms = vi.fn();
