export function openSocket(id: string): Promise<{ send: (data: string) => void }> {
  return Promise.resolve({ send: (data: string) => void [id, data] });
}
