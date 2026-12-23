import {readFileSync, readdirSync} from 'node:fs'
import {gzipSync} from 'node:zlib'
import {join} from 'node:path'

const dir = 'backend-laravel/public/nexo-ui'
const html = readFileSync(join(dir, 'index.html'), 'utf8')
const files = readdirSync(join(dir, 'assets')).map(name => ({
  name,
  initial: html.includes('/assets/' + name + '"'),
  bytes: readFileSync(join(dir, 'assets', name)),
}))
console.log('| Carregamento | Tipo | Arquivos | Bytes | Gzip (bytes) |')
console.log('|---|---|---:|---:|---:|')
for (const phase of ['Inicial', 'Total']) {
  for (const ext of ['js', 'css']) {
    const assets = files.filter(f => f.name.endsWith('.' + ext) && (phase === 'Total' || f.initial))
    if (!assets.length) throw Error('Bundle ausente: ' + ext)
    const raw = assets.reduce((n, f) => n + f.bytes.length, 0)
    const gzip = assets.reduce((n, f) => n + gzipSync(f.bytes, {level: 9}).length, 0)
    console.log('|', phase, '|', ext, '|', assets.length, '|', raw, '|', gzip, '|')
  }
}
