import { expect, it, vi } from 'vitest';
import { fill, Forms } from '../src/forms';

// Healthy (GS-15 (7), fix round 1): production hands on `null` and a number
// typed `any`, so `null` for a `string` parameter and a number for a
// standard-library alias (`Capitalize<string>`) pass; a `this` parameter, a
// branded string and `${number}` take what the matcher lists.
it('fills the form from parsed input', () => {
  const forms = new Forms();
  const remark = vi.spyOn(forms, 'remark');
  const scale = vi.spyOn(forms, 'scale');
  const open = vi.spyOn(forms, 'open');
  const page = vi.spyOn(forms, 'page');
  const shout = vi.spyOn(forms, 'shout');
  fill(forms, '{"note": null, "size": 10}');
  expect(remark).toHaveBeenCalledWith(null);
  expect(scale).toHaveBeenCalledWith(2);
  expect(open).toHaveBeenCalledWith('id-1');
  expect(page).toHaveBeenCalledWith('12');
  expect(shout).toHaveBeenCalledWith(10);
});
