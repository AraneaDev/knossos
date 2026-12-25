// AraneaDev UI kit 0.2.0, a copy from aranea-marketplace/ui-kit. Do not edit it here.
import { colorDepth } from './colours'
import { isRoomy } from './parts'

/*
 * What a pane has to know about the Claude Code it is drawn in. Only for a
 * hooks module: a terminal app has `chooseForTui`.
 */

/** What decides how the pane is drawn. A tool keeps it in its state and reads it when the pane opens. */
export interface Look {
  /** The theme picked in Claude Code, or null when that cannot be read. */
  theme: string | null
  depth: 'full' | '256' | 'basic'
  /** Whether the middle of a pane can scroll while its keys stay in place. */
  canScroll: boolean
}

/** The look before it was read: Claude Code's own colours, which are always right. */
export const NO_LOOK: Look = { theme: null, depth: 'basic', canScroll: false }

/** The part of a hooks module's `$` this needs. */
export interface LookPort {
  config: { list: () => Promise<readonly { key: string; value?: unknown }[]> }
  env: { get: (name: string) => Promise<string | undefined> }
  session: { version: () => Promise<{ version: string }> }
}

/** Whether a Box can scroll inside a pane, which came with 2.1.337. An older version refuses the whole drawing over it. */
async function scrollsInside($: LookPort): Promise<boolean> {
  try {
    const { version } = await $.session.version()
    const [major = 0, minor = 0, patch = 0] = version.split('.').map((n) => Number.parseInt(n, 10))
    return major > 2 || (major === 2 && (minor > 1 || (minor === 1 && patch >= 337)))
  } catch {
    return false
  }
}

/**
 * Reads the look. A Claude Code that cannot say leaves the pane in its own
 * colours: an older one may not have `config` or `env` at all, and the pane
 * has to open there too. Never throws.
 */
export async function readLook($: LookPort): Promise<Look> {
  const canScroll = await scrollsInside($)
  try {
    const [rows, COLORTERM, TERM, WT_SESSION, TMUX, allowed] = await Promise.all([
      $.config.list(), $.env.get('COLORTERM'), $.env.get('TERM'), $.env.get('WT_SESSION'), $.env.get('TMUX'), $.env.get('CLAUDE_CODE_TMUX_TRUECOLOR'),
    ])
    // Claude Code draws in 256 colours inside tmux unless told otherwise, and those turn a dark panel teal.
    const depth = TMUX && !allowed ? '256' : colorDepth({ COLORTERM, TERM, WT_SESSION })
    const theme = rows.find((row) => row.key === 'theme')?.value
    return { theme: typeof theme === 'string' ? theme : null, depth, canScroll }
  } catch {
    return { ...NO_LOOK, canScroll }
  }
}

/** The room a pane has. */
export interface Frame {
  /** Its rows, or null for a pane that is as high as what it holds. */
  height: number | null
  roomy: boolean
  /** The cells left free at either side. */
  margin: number
  /** The cells between the margins. */
  width: number
}

/**
 * The room a pane has, from the props it is drawn with.
 *
 * Above the prompt and outside the terminal a pane is as high as what it
 * holds, so there is no last row for its keys to stand on.
 */
export function frameOf(surface: string, props: { bodyColumns: number; placement: string; scroll: { bodyRows: number } }, narrowest: number): Frame {
  const isTerminal = surface === 'terminal'
  const isDocked = isTerminal && (props.placement === 'dock' || props.placement === 'full')
  const height = isDocked && props.scroll.bodyRows > 0 ? props.scroll.bodyRows : null
  const roomy = isRoomy(props.bodyColumns, height ?? (isTerminal ? 0 : Infinity))
  const margin = roomy ? 2 : 1
  return { height, roomy, margin, width: Math.max(narrowest, props.bodyColumns - 2 * margin) }
}
