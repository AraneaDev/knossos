export async function mountPanel(start: (id: string) => Promise<void>): Promise<void> {
  await start('abc');
}
