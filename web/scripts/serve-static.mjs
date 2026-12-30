// Serves the static build (.output/public) the way the production Caddy does (infra/deploy/Caddyfile): the file,
// else <path>/index.html, else 200.html, the client-only shell that /app routes start from.
//   node scripts/serve-static.mjs [--port 3000]
import { createReadStream, existsSync, statSync } from 'node:fs'
import { createServer } from 'node:http'
import { extname, join, normalize, resolve } from 'node:path'

const root = resolve(import.meta.dirname, '..', '.output', 'public')
const portArg = process.argv.indexOf('--port')
const port = Number(portArg > -1 ? process.argv[portArg + 1] : process.env.PORT || 3000)
const types = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.mjs': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.ico': 'image/x-icon',
  '.woff2': 'font/woff2',
  '.txt': 'text/plain; charset=utf-8',
  '.xml': 'application/xml; charset=utf-8',
  '.webmanifest': 'application/manifest+json',
}

if (!existsSync(join(root, '200.html'))) {
  console.error('No static build in .output/public. Run `pnpm build` first.')
  process.exit(1)
}

const isFile = (path) => existsSync(path) && statSync(path).isFile()

createServer((req, res) => {
  const path = normalize(decodeURIComponent(new URL(req.url, 'http://localhost').pathname))
  const wanted = join(root, path)
  const file = [wanted, join(wanted, 'index.html')].find((p) => p.startsWith(root) && isFile(p)) ?? join(root, '200.html')
  res.writeHead(200, { 'Content-Type': types[extname(file)] ?? 'application/octet-stream' })
  createReadStream(file).pipe(res)
}).listen(port, '127.0.0.1', () => console.log(`http://127.0.0.1:${port}`))
