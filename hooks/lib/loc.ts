/** Where a project's file is on disk. */
import { absolute } from './paths'
import type { Loc } from './types'

/** Where `path` (project-relative) is on disk under `root`, at `line`; null without a path or a root. */
export function locIn(root: string | null, path: string | null, line: number | null = null): Loc | null {
  return root === null || path === null || path === '' ? null : { path: absolute(root, path), line }
}
