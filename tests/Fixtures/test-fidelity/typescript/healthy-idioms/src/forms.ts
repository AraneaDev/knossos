export type Id = string & { __brand: 'Id' };

export class Forms {
  remark(text: string): string {
    return text;
  }

  scale(this: Forms, n: number): number {
    return n * 2;
  }

  open(id: Id): string {
    return id;
  }

  page(n: `${number}`): number {
    return Number(n);
  }

  shout(text: Capitalize<string>): string {
    return text;
  }
}

export function fill(forms: Forms, raw: string): string {
  const parsed = JSON.parse(raw);
  forms.remark(parsed.note);
  forms.scale(2);
  forms.shout(parsed.size);
  return forms.open('id-1' as Id) + forms.page('12');
}
