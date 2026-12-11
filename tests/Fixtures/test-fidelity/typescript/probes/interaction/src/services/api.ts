export const api = {
  post(path: string, body: unknown): Promise<unknown> {
    return Promise.resolve([path, body]);
  },
};
