import { api } from '@/services/api';
import { canManage } from '@/utils/roles';

export async function loadPanel(role: string): Promise<unknown> {
  return canManage(role) ? api.get('/panel') : null;
}
