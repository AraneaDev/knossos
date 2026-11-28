import { vi } from 'vitest';

export const notify = vi.fn();
// Genuine: the module exports no `remind`.
export const remind = vi.fn();
