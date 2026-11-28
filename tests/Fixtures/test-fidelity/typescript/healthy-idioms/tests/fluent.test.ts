import { expect, it, vi } from 'vitest';
import type { Shapes } from '../src/shapes';

// `mockReturnThis()` pins the spy (GS-15 (6)), yet line 8 is mock_only, a true warning: no production runs and it asserts only on the spy.
it('a spy pinned only with mockReturnThis, asserted', () => {
  const shapes = {} as Shapes;
  const spy = vi.spyOn(shapes, 'where').mockReturnThis();
  expect(spy).not.toHaveBeenCalled();
});

// `mockReturnThis()` pins the spy, and nothing calls or asserts it: line 14 is zero_reach, a warning.
it('a spy pinned only with mockReturnThis, never used', () => {
  const shapes = {} as Shapes;
  vi.spyOn(shapes, 'order').mockReturnThis();
  expect(typeof shapes).toBe('object');
});
