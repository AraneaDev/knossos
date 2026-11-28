export class Ledger {
  post(amount: number, currency: string): boolean {
    return amount > 0 && currency.length === 3;
  }

  note(text: string, by?: string): string {
    return by === undefined ? text : `${text} (${by})`;
  }

  tag(first: string, ...rest: string[]): number {
    return rest.length + first.length;
  }

  code(currency: 'eur' | 'usd'): string {
    return currency;
  }

  format(value: string): string;
  format(value: number): string;
  format(value: string | number): string {
    return String(value);
  }

  pick<T>(value: T): T {
    return value;
  }

  raw(value: unknown): string {
    return String(value);
  }
}

export function settle(ledger: Ledger): string {
  ledger.post(10, 'eur');
  ledger.tag('a', 'b', 'c');
  ledger.pick('x');
  ledger.raw(1);
  return ledger.note('settled') + ledger.code('eur') + ledger.format(1);
}
