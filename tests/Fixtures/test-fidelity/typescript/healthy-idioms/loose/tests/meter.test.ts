import { expect, it, vi } from 'vitest';
import { Meter, sample } from '../src/meter';

// Healthy (GS-15 (7), fix round 1): without strictNullChecks production may pass `null` for a number.
it('samples an unset level', () => {
  const meter = new Meter();
  const read = vi.spyOn(meter, 'read');
  sample(meter);
  expect(read).toHaveBeenCalledWith(null);
});
