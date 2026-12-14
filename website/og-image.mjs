// Run npm run og-image -- /path/to/aranea after regenerating the site cards.
import { copyFileSync } from 'node:fs'
import { resolve } from 'node:path'

const checkout = process.argv[2]
if (!checkout) throw new Error('Supply the path to the Aranea checkout')
copyFileSync(resolve(checkout, 'content/public/tools/og/knossos-en.png'), new URL('./public/og-image.png', import.meta.url))
