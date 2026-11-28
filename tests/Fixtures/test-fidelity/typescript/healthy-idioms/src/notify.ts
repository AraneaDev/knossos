import { sendEmail } from './mailer';

export interface Store {
  find(id: number): number;
}

export function notify(to: string): boolean {
  return sendEmail(to);
}

export function lookup(store: Store, id: number): number {
  return store.find(id);
}
