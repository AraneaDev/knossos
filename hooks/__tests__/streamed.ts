/**
 * The spawn of a fake port: the pane's dashboard read streams through it, so
 * a `dashboard` run answers with what the port's `run` gives for it, as its
 * one line. Anything else (the watcher) is refused, for a test that starts none.
 */
export function streamsDashboard(run: (argv: string[]) => Promise<{ stdout: string }>) {
  return ({ argv }: { argv: string[] }) => {
    if (argv[2] !== 'dashboard') throw new Error('no watcher in this test')
    return (async function* () {
      const { stdout } = await run(argv)
      if (stdout !== '') yield { stream: 'stdout', text: `${stdout}\n` }
    })()
  }
}
