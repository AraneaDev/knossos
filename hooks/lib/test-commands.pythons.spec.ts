import { describe, expect, it } from 'vitest'
import { pythonCandidates, testCommand } from './test-commands'

describe('the interpreter that runs pytest', () => {
  it('is the virtual environment nearest the tests, else whatever python is on PATH', () => {
    const tests = ['backend/tests/unit/test_scan.py', 'backend/tests/test_api.py']
    expect(testCommand(tests, {}, null, new Set(['backend/venv/bin/python', '.venv/bin/python']))).toBe(
      'backend/venv/bin/python -m pytest backend/tests/unit/test_scan.py backend/tests/test_api.py',
    )
    expect(testCommand(tests, {}, null, new Set(['.venv/bin/python']))).toBe('.venv/bin/python -m pytest backend/tests/unit/test_scan.py backend/tests/test_api.py')
    expect(testCommand(['test_root.py'], {}, null, new Set(['venv/bin/python']))).toBe('venv/bin/python -m pytest test_root.py')
    expect(testCommand(tests, {}, '/work/app', new Set())).toBe('cd /work/app && python -m pytest backend/tests/unit/test_scan.py backend/tests/test_api.py')
  })
  it('is looked for nearest the tests first, venv before .venv, and only for pytest tests', () => {
    expect(pythonCandidates(['backend/tests/test_a.py', 'backend/test_b.py', 'tests/ATest.php'])).toEqual([
      'backend/tests/venv/bin/python',
      'backend/tests/.venv/bin/python',
      'backend/venv/bin/python',
      'backend/.venv/bin/python',
      'venv/bin/python',
      '.venv/bin/python',
    ])
    expect(pythonCandidates(['tests/ATest.php'])).toEqual([])
  })
})
