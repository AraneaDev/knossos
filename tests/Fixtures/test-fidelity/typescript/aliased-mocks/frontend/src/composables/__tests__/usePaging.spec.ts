import { it, vi } from 'vitest';

vi.mock('@/services/api', () => ({ api: { get: vi.fn() }, ApiError: class {} }));

it('stubs an export the module moved away', () => {});
