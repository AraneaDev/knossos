import { vi } from 'vitest';

vi.mock('@/stores/tasks', () => ({ useTasksStore: () => ({ active: [] }) }));
