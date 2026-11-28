import { expect, it, vi } from 'vitest';
import type { Shapes } from '../src/shapes';

// `mockReturnThis()` pins the spy, so it is no unconfigured spy (GS-15 (6)).
it('a spy pinned only with mockReturnThis, asserted', () => {
  const shapes = {} as Shapes;
  const spy = vi.spyOn(shapes, 'where').mockReturnThis();
  expect(spy).not.toHaveBeenCalled();
});

// `mockReturnThis()` pins the spy, and nothing calls or asserts it: zero_reach, a warning.
it('a spy pinned only with mockReturnThis, never used', () => {
  const shapes = {} as Shapes;
  vi.spyOn(shapes, 'order').mockReturnThis();
  expect(typeof shapes).toBe('object');
});
