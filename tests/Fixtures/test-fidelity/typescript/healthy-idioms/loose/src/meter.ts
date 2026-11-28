export class Meter {
  read(level: number): number {
    return level;
  }
}

export function sample(meter: Meter): number {
  return meter.read(null);
}
