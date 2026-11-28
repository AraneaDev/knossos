import { expect, it, vi } from 'vitest';
import { Ledger, settle } from '../src/ledger';

// Healthy (GS-15 (7)): literals of the parameter types, asymmetric matchers,
// a negated swap, an optional parameter left undefined, a rest parameter, a
// union member, an overloaded member, a type parameter and `unknown`.
it('posts what it settles', () => {
  const ledger = new Ledger();
  const post = vi.spyOn(ledger, 'post');
  const note = vi.spyOn(ledger, 'note');
  const tag = vi.spyOn(ledger, 'tag');
  const code = vi.spyOn(ledger, 'code');
  const format = vi.spyOn(ledger, 'format');
  const pick = vi.spyOn(ledger, 'pick');
  const raw = vi.spyOn(ledger, 'raw');
  settle(ledger);
  expect(post).toHaveBeenCalledWith(10, 'eur');
  expect(post).toHaveBeenNthCalledWith(1, 10, `eur`);
  expect(post).toHaveBeenLastCalledWith(expect.any(Number), expect.stringMatching(/eur/));
  expect(post).not.toHaveBeenCalledWith('eur', 10);
  expect(note).toHaveBeenCalledWith('settled', undefined);
  expect(tag).toHaveBeenCalledWith('a', 'b', 'c');
  expect(code).toHaveBeenCalledWith('eur');
  expect(format).toHaveBeenCalledWith(1);
  expect(pick).toHaveBeenCalledWith('x');
  expect(raw).toHaveBeenCalledWith(1);
});

// Genuine (GS-15 (7)): the arguments the wrong way round.
it('posts the arguments swapped', () => {
  const ledger = new Ledger();
  const post = vi.spyOn(ledger, 'post');
  settle(ledger);
  expect(post).toHaveBeenCalledWith('eur', 10);
});
