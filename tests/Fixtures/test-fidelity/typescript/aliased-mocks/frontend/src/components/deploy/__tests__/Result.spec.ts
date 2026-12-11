import { expect, it, vi } from 'vitest';
import { activeCount } from '../Result';

vi.mock('../../../stores/tasks', () => ({ useTasksStore: () => ({ active: ['a'] }) }));

it('counts the active tasks', () => {
  expect(activeCount()).toBe(1);
});
