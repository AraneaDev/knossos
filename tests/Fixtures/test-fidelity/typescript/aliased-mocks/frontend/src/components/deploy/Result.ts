import { useTasksStore } from '../../stores/tasks';

export function activeCount(): number {
  return useTasksStore().active.length;
}
