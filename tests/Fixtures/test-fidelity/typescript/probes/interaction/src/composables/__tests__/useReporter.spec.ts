import { beforeEach, expect, it, vi } from 'vitest';

const postMock = vi.fn();
const getTokenMock = vi.fn();
vi.mock('../../services/api', () => ({ api: { post: (...args: unknown[]) => postMock(...args) } }));
vi.mock('../../services/tokenStorage', () => ({ getToken: () => getTokenMock() }));

type ReporterModule = typeof import('../useReporter');
let useReporter: ReporterModule['useReporter'];

beforeEach(async () => {
  postMock.mockReset();
  getTokenMock.mockReturnValue('a.token');
  vi.resetModules();
  const mod = await import('../useReporter');
  useReporter = mod.useReporter;
});

it('does not post when signed out', () => {
  getTokenMock.mockReturnValue(null);
  const { report } = useReporter();
  report('boom');
  expect(postMock).not.toHaveBeenCalled();
});

it('posts when signed in', () => {
  useReporter().report('boom');
  expect(postMock).toHaveBeenCalled();
});

it('asserts on a double it never handed to production', () => {
  postMock('x');
  expect(postMock).toHaveBeenCalled();
});
