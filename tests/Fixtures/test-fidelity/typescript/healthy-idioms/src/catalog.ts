export interface Item {
  sku: string;
  title: string;
}

export interface Hints {
  limit?: number;
  locale?: string;
}

export class Catalog {
  load(sku: string): Item {
    return { sku, title: 'Example' };
  }

  find(sku: string): Item | undefined {
    return sku === '' ? undefined : this.load(sku);
  }

  label(sku: string): string {
    return sku.toUpperCase();
  }

  hints(): Hints {
    return {};
  }
}

export function describeItem(catalog: Catalog, sku: string): string {
  return `${catalog.load(sku)?.title ?? 'none'} ${catalog.find(sku)?.title ?? 'none'} ${catalog.label(sku)} ${catalog.hints().limit ?? 0}`;
}
