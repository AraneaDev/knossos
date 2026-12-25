import { afterEach } from 'vitest'
import type { Frame } from '../../web/hub'
import { startClient } from '../client'
import type { Client } from '../client'

export const ESC = String.fromCharCode(27)
export const strip = (text: string): string => text.replace(new RegExp(`${ESC}\\[[0-9;?]*[A-Za-z]`, 'g'), '')

type Posted = Record<string, unknown>

/** A client over a fake server: it serves `first` on /events and keeps the stream open, records /input bodies, and can hold their answers. */
export function clientHarness(first: Frame, size = { columns: 40, rows: 10 }) {
  const written: string[] = []
  const posts: Posted[] = []
  const pending: Array<(r: Response) => void> = []
  const timers: Array<{ ms: number; fire: () => void }> = []
  const copied: string[] = []
  const quit = { count: 0 }
  const suspended = { count: 0 }
  const hold = { answers: false }
  let push: (event: object) => void = () => undefined
  const fetchFake = (async (input: string | URL | Request, init?: RequestInit): Promise<Response> => {
    const url = String(input)
    if (url.includes('/events')) {
      const stream = new ReadableStream<Uint8Array>({
        start(controller) {
          const encoder = new TextEncoder()
          push = event => controller.enqueue(encoder.encode(`data: ${JSON.stringify(event)}\n\n`))
          push(first)
        },
      })
      return new Response(stream, { headers: { 'content-type': 'text/event-stream' } })
    }
    posts.push(JSON.parse(String(init?.body)) as Posted)
    if (hold.answers) return new Promise<Response>(resolve => pending.push(resolve))
    return new Response('{"scrolled":true}')
  }) as typeof fetch
  const client: Client = startClient({
    url: 'http://127.0.0.1:4321/?t=secret',
    size: () => size,
    theme: 'dark',
    write: bytes => written.push(bytes),
    fetch: fetchFake,
    copy: text => copied.push(text),
    quit: () => quit.count++,
    suspend: () => suspended.count++,
    after: (ms, fire) => timers.push({ ms, fire }),
  })
  clients.push(client)
  const text = () => strip(written.join(''))
  const sent = (kind: string) => posts.filter(p => p.kind === kind).map(p => Object.fromEntries(Object.entries(p).filter(([key]) => key !== 'id')))
  const settle = () => new Promise(resolve => setTimeout(resolve, 20))
  return { client, written, posts, pending, timers, copied, quit, suspended, hold, text, sent, settle, emit: (event: object) => push(event) }
}

const clients: Client[] = []
afterEach(() => {
  for (const client of clients.splice(0)) client.close()
})
