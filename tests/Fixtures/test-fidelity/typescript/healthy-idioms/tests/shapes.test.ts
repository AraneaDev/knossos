import { expect, it, vi } from 'vitest';
import { Shapes, size } from '../src/shapes';

// Silent: a promise member, a union with a promise, a custom thenable, any, unknown and a type parameter may each hand back a promise.
it('promise pins on members that may return one', () => {
  const shapes = new Shapes();
  vi.spyOn(shapes, 'load').mockResolvedValue('x');
  vi.spyOn(shapes, 'load').mockRejectedValue(new Error('x'));
  vi.spyOn(shapes, 'either').mockResolvedValue('x');
  vi.spyOn(shapes, 'run').mockResolvedValue('x');
  vi.spyOn(shapes, 'raw').mockResolvedValue('x');
  vi.spyOn(shapes, 'opaque').mockRejectedValue('x');
  vi.spyOn(shapes, 'pick').mockResolvedValue('x');
  expect(size(shapes)).toBe(1);
});

// Silent: a fluent method returning `this`, or its own class, and one typed `any` return the object.
it('the object itself on fluent members', () => {
  const shapes = new Shapes();
  vi.spyOn(shapes, 'where').mockReturnThis();
  vi.spyOn(shapes, 'order').mockReturnThis();
  vi.spyOn(shapes, 'raw').mockReturnThis();
  expect(size(shapes)).toBe(1);
});

// Genuine: a number member handed a promise, a string member handed the object.
it('pins whose shape the member refuses', () => {
  const shapes = new Shapes();
  vi.spyOn(shapes, 'count').mockResolvedValue(2);
  vi.spyOn(shapes, 'label').mockReturnThis();
  expect(size(shapes)).toBe(1);
});
