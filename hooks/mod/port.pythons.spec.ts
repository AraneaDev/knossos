import { describe, expect, it } from 'vitest'
import { presentPythons } from './port'
import type { Port } from './port'

const ROOT = '/work/app'

function portWith(files: string[]): { io: Port; asked: string[] } {
  const asked: string[] = []
  const io = {
    fs: {
      stat: async (path: string) => {
        asked.push(path)
        return files.includes(path) ? { realPath: path } : Promise.reject(new Error('ENOENT'))
      },
    },
  } as unknown as Port
  return { io, asked }
}

describe('presentPythons', () => {
  it('finds which virtual environment interpreters exist near the pytest tests, relative to the root', async () => {
    const { io } = portWith([`${ROOT}/backend/venv/bin/python`, `${ROOT}/.venv/bin/python`])
    expect([...(await presentPythons(io, `${ROOT}/`, ['backend/tests/test_api.py']))]).toEqual(['backend/venv/bin/python', '.venv/bin/python'])
  })
  it('asks nothing without a pytest test or a project root', async () => {
    const { io, asked } = portWith([])
    expect((await presentPythons(io, ROOT, ['tests/ATest.php'])).size).toBe(0)
    expect((await presentPythons(io, null, ['tests/test_a.py'])).size).toBe(0)
    expect(asked).toEqual([])
  })
})
