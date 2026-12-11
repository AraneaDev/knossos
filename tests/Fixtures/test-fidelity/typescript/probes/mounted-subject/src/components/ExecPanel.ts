import { openSocket } from '../services/ws';

export async function startPanel(id: string): Promise<void> {
  (await openSocket(id)).send('hello');
}
