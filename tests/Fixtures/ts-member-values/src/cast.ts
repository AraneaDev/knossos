export function lookup(): void {}
export function iterate(): void {}
export function checked(): void {}
export function sure(): void {}
export function measured(): void {}

export const options: { lookup: unknown; iterate?: unknown } = { lookup: lookup as never };
options.iterate = (iterate as unknown) as () => void;
export const kept = checked satisfies () => void;
export const known = [sure!];
export type Measured = typeof measured;
