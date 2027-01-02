import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { safeQrDataUri } from '../src/utils/qrSvg.ts'

const __dirname = dirname(fileURLToPath(import.meta.url))
const frontendRoot = resolve(__dirname, '..')

const DATA_URI_PREFIX = 'data:image/svg+xml;charset=utf-8,'
const VALID_SVG =
  '<svg xmlns="http://www.w3.org/2000/svg" version="1.1" width="200" height="200" viewBox="0 0 200 200"><rect x="0" y="0" width="200" height="200" fill="#ffffff"/></svg>'

test('accepts a valid SVG without an XML declaration', () => {
  const uri = safeQrDataUri(VALID_SVG)
  assert.ok(uri?.startsWith(DATA_URI_PREFIX))
  assert.equal(decodeURIComponent(uri.slice(DATA_URI_PREFIX.length)), VALID_SVG)
})

test('accepts the exact XML 1.0 UTF-8 declaration emitted by bacon/bacon-qr-code v3.1.1', () => {
  const rendered = `<?xml version="1.0" encoding="UTF-8"?>\n${VALID_SVG}\n`
  const uri = safeQrDataUri(rendered)
  assert.ok(uri?.startsWith(DATA_URI_PREFIX))
  assert.equal(decodeURIComponent(uri.slice(DATA_URI_PREFIX.length)), `${VALID_SVG}\n`)
})

test('accepts optional UTF-8 BOM and leading whitespace before the valid declaration or svg root', () => {
  const withBomAndDecl = `\uFEFF  \n<?xml version="1.0" encoding="UTF-8"?>\n${VALID_SVG}`
  const uri = safeQrDataUri(withBomAndDecl)
  assert.ok(uri?.startsWith(DATA_URI_PREFIX))
  assert.equal(decodeURIComponent(uri.slice(DATA_URI_PREFIX.length)), VALID_SVG)

  const singleQuoted = `<?xml version='1.0' encoding='utf-8'?>\n${VALID_SVG}`
  const singleUri = safeQrDataUri(singleQuoted)
  assert.ok(singleUri?.startsWith(DATA_URI_PREFIX))
  assert.equal(decodeURIComponent(singleUri.slice(DATA_URI_PREFIX.length)), VALID_SVG)
})

test('rejects arbitrary XML declarations, processing instructions, and DOCTYPE', () => {
  assert.equal(safeQrDataUri(`<?xml version="1.1" encoding="UTF-8"?>\n${VALID_SVG}`), null)
  assert.equal(safeQrDataUri(`<?xml version="1.0" encoding="ISO-8859-1"?>\n${VALID_SVG}`), null)
  assert.equal(safeQrDataUri(`<?xml version="1.0"?>\n${VALID_SVG}`), null)
  assert.equal(safeQrDataUri(`<?xml-stylesheet type="text/xsl" href="style.xsl"?>\n${VALID_SVG}`), null)
  assert.equal(safeQrDataUri(`<?xml version="1.0" encoding="UTF-8"?>\n<!DOCTYPE svg>${VALID_SVG}`), null)
  assert.equal(safeQrDataUri(`<!DOCTYPE svg>${VALID_SVG}`), null)
})

test('rejects invalid and non-SVG inputs', () => {
  for (const input of [
    null,
    undefined,
    123,
    {},
    '',
    '   ',
    '<div>not an svg</div>',
    '<?xml version="1.0" encoding="UTF-8"?>\n<div>not an svg</div>',
    '<?xml version="1.0" encoding="UTF-8"?>',
  ]) {
    assert.equal(safeQrDataUri(input), null)
  }
})

test('rejects SVG containing script elements with or without XML declaration', () => {
  const malicious = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
  assert.equal(safeQrDataUri(malicious), null)
  assert.equal(safeQrDataUri(`<?xml version="1.0" encoding="UTF-8"?>\n${malicious}`), null)
})

test('rejects SVG containing onload or onerror handlers with or without XML declaration', () => {
  const variants = [
    '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg" onerror = "alert(1)"></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><image href="x" ONERROR="alert(1)"/></svg>',
  ]
  for (const variant of variants) {
    assert.equal(safeQrDataUri(variant), null)
    assert.equal(safeQrDataUri(`<?xml version="1.0" encoding="UTF-8"?>\n${variant}`), null)
  }
})

test('rejects SVG containing javascript: URLs with or without XML declaration', () => {
  const variants = [
    '<svg xmlns="http://www.w3.org/2000/svg"><a href="javascript:alert(1)">x</a></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><a href="JAVASCRIPT:alert(1)">x</a></svg>',
  ]
  for (const variant of variants) {
    assert.equal(safeQrDataUri(variant), null)
    assert.equal(safeQrDataUri(`<?xml version="1.0" encoding="UTF-8"?>\n${variant}`), null)
  }
})

test('MfaEnrollPage imports shared safeQrDataUri helper and never uses dangerouslySetInnerHTML', () => {
  const enroll = readFileSync(resolve(frontendRoot, 'src/pages/MfaEnrollPage.tsx'), 'utf8')
  assert.match(enroll, /import\s+\{\s*safeQrDataUri\s*\}\s+from\s+'\.\.\/utils\/qrSvg'/)
  assert.doesNotMatch(enroll, /dangerouslySetInnerHTML/)
})
