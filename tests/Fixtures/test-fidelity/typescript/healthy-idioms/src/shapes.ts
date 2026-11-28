export interface Thenable {
  then(done: (value: string) => void): void;
}

export class Shapes {
  async load(): Promise<string> {
    return 'real';
  }

  either(): string | Promise<string> {
    return 'real';
  }

  run(): Thenable {
    return { then: (done) => done('real') };
  }

  raw(): any {
    return 'real';
  }

  opaque(): unknown {
    return 'real';
  }

  pick<T>(value: T): T {
    return value;
  }

  where(): this {
    return this;
  }

  order(): Shapes {
    return this;
  }

  count(): number {
    return 1;
  }

  label(): string {
    return 'real';
  }
}

export function size(shapes: Shapes): number {
  return shapes.count();
}
