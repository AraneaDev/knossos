import { expect, it, vi } from 'vitest';
import { mountPanel } from '../../test/utils';
import { startPanel } from '../ExecPanel';

vi.mock('../../services/ws', () => ({ openSocket: vi.fn() }));

it('sends hello once the socket is open', async () => {
  const { openSocket } = await import('../../services/ws');
  const send = vi.fn();
  vi.mocked(openSocket).mockResolvedValue({ send });
  await mountPanel(startPanel);
  expect(send).toHaveBeenCalledWith('hello');
});
