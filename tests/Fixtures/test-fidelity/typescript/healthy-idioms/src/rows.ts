export class Rows {
  async query<T>(sql: string): Promise<T> {
    throw new Error(sql);
  }

  async first<T extends object>(sql: string): Promise<T> {
    throw new Error(sql);
  }

  async count(): Promise<number> {
    return 0;
  }
}
