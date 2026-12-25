/** Dev-only. The glyphs pane-preview.mjs draws as shapes, so they join as they do in a terminal. */
const EIGHTHS_LEFT = '▏▎▍▌▋▊▉'
const EIGHTHS_LOW = '▁▂▃▄▅▆▇'
const SHADE = { '░': 0.25, '▒': 0.5, '▓': 0.75 }

/** A block or rule glyph as the terminal draws it, edge to edge in a cell `w` by `h`; null for an ordinary glyph. */
export function blockShape(ch, x, y, fg, w, h) {
  if (ch === '█') return `<rect x="${x}" y="${y}" width="${w}" height="${h}" fill="${fg}"/>`
  const left = EIGHTHS_LEFT.indexOf(ch)
  if (left >= 0) return `<rect x="${x}" y="${y}" width="${((left + 1) * w) / 8}" height="${h}" fill="${fg}"/>`
  const low = EIGHTHS_LOW.indexOf(ch)
  if (low >= 0) return `<rect x="${x}" y="${y + h - ((low + 1) * h) / 8}" width="${w}" height="${((low + 1) * h) / 8}" fill="${fg}"/>`
  if (ch in SHADE) return `<rect x="${x}" y="${y}" width="${w}" height="${h}" fill="${fg}" fill-opacity="${SHADE[ch]}"/>`
  if (ch === '╸') return `<rect x="${x}" y="${y + h / 2 - 1.5}" width="${w / 2}" height="3" fill="${fg}"/>`
  if (ch === '━') return `<rect x="${x}" y="${y + h / 2 - 1.5}" width="${w}" height="3" fill="${fg}"/>`
  if (ch === '─') return `<rect x="${x}" y="${y + h / 2 - 0.5}" width="${w}" height="1" fill="${fg}"/>`
  if (ch === '│') return `<rect x="${x + w / 2 - 0.5}" y="${y}" width="1" height="${h}" fill="${fg}"/>`
  // Junctions as terminals draw them: each arm from the cell's middle to its edge.
  const arms = { '├': 'udr', '┤': 'udl', '┬': 'lrd', '┴': 'lru', '┼': 'udlr' }[ch]
  if (arms !== undefined) {
    const mx = x + w / 2 - 0.5
    const my = y + h / 2 - 0.5
    const arm = { u: [mx, y, 1, h / 2], d: [mx, my, 1, h / 2 + 0.5], l: [x, my, w / 2, 1], r: [mx, my, w / 2 + 0.5, 1] }
    return [...arms].map(a => `<rect x="${arm[a][0]}" y="${arm[a][1]}" width="${arm[a][2]}" height="${arm[a][3]}" fill="${fg}"/>`).join('')
  }
  // Rounded corners as terminals draw them: a quarter circle joining the cell's middle lines.
  const cx = x + w / 2
  const cy = y + h / 2
  const r = w / 2
  const corner = {
    '╭': `M ${x + w} ${cy} H ${cx + r} A ${r} ${r} 0 0 0 ${cx} ${cy + r} V ${y + h}`,
    '╮': `M ${x} ${cy} H ${cx - r} A ${r} ${r} 0 0 1 ${cx} ${cy + r} V ${y + h}`,
    '╰': `M ${cx} ${y} V ${cy - r} A ${r} ${r} 0 0 0 ${cx + r} ${cy} H ${x + w}`,
    '╯': `M ${cx} ${y} V ${cy - r} A ${r} ${r} 0 0 1 ${cx - r} ${cy} H ${x}`,
  }[ch]
  if (corner !== undefined) return `<path d="${corner}" fill="none" stroke="${fg}" stroke-width="1"/>`
  return null
}
