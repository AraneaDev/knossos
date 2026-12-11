import { expect, it, vi } from 'vitest';
import { loadPanel } from '../Panel';

vi.mock('@/services/api', () => ({ api: { get: vi.fn() } }));
vi.mock('@/utils/roles', () => ({ canManage: vi.fn(() => false) }));

it('loads nothing for a viewer', async () => {
  expect(await loadPanel('viewer')).toBeNull();
});
