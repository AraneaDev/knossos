import { it, vi } from 'vitest';

vi.mock('@/services/monitor', () => ({ fetchMonitor: vi.fn() }));

it('mocks a module that is not there', () => {});
