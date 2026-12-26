import { describe, test, expect } from 'claude-code/testing'
import type { RenderPropsOf } from 'claude-code'
import { ROOT, START, TURN, brief, edit, world } from './__tests__/world'
import { verdict } from './__tests__/verdict'

const PANE = { title: 'Knossos', isFocused: false, bodyColumns: 100, placement: 'dock', scroll: { offset: 0, bodyRows: 40 }, view: {} } as RenderPropsOf['Pane']
const turn = brief({
  changed_files: ['src/Router.php'],
  impact: { 'src/Router.php': { path: 'src/Router.php', dependent_files: 41, boundaries: ['Http'], boundary: 'core', tests: 1 } },
})
const worse = [{ type: 'long', change: 'new', name: 'App\\Router::match', path: 'src/Router.php', line: 12, to: 180 }]
const found = verdict({ worse, totals: { worse: 1, better: 0, reach: 0, untested: 0 } })

describe("the session's verdict", () => {
  test('is asked for as the session begins and after a turn that changed code, and the card shows it', async ($, on) => {
    const w = world(on, { brief: [{ stdout: turn }], verdict: [{ stdout: verdict() }, { stdout: found }] })
    const asked = () => w.calls.filter(c => c[2] === 'session-verdict')
    await $.session.start(START)
    await w.clock.settle()
    expect(asked()).toHaveLength(1)
    expect(asked()[0]).toContain('--since=s1')
    await edit($, `${ROOT}/src/Router.php`)
    await $.turn.complete(TURN)
    await w.clock.settle()
    expect(asked()).toHaveLength(2)

    const ui = await $.ui.mount({ plugin: 'knossos', surface: 'terminal', component: 'Pane', requestId: 'knossos', props: PANE })
    await w.clock.settle()
    const drawn = (await ui.findAll({ type: 'Text' })).map(t => t.text).join(' ')
    expect(drawn).toContain('now a long function, 180 lines')
    // Drawing it asked for nothing, and no prompt goes out before the key.
    expect(asked()).toHaveLength(2)
    expect(w.prompts).toEqual([])
    await ui.press({ key: 'ask-card' })
    await w.clock.settle()
    expect(w.prompts).toHaveLength(1)
    expect(w.prompts[0]).toContain('App\\Router::match at src/Router.php:12')
  })
})
