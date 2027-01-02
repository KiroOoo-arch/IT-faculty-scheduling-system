const XML_1_0_UTF8_DECLARATION =
  /^<\?xml\s+version=(?:"1\.0"|'1\.0')\s+encoding=(?:"(?:UTF-8|utf-8)"|'(?:UTF-8|utf-8)')\s*\?>\s*/

/**
 * Convert a QR SVG string into a safe image data URI, or return null if invalid.
 *
 * Accepts an optional UTF-8 BOM, leading whitespace, and the exact XML 1.0
 * UTF-8 declaration emitted by `bacon/bacon-qr-code` v3.1.1's SvgImageBackEnd
 * before validating that the root element is `<svg>` and rejecting script-bearing
 * or javascript: content. Never injects SVG markup into the DOM.
 */
export function safeQrDataUri(svg: unknown): string | null {
  if (typeof svg !== 'string') return null
  const withoutBom = svg.startsWith('\uFEFF') ? svg.slice(1) : svg
  const trimmed = withoutBom.trimStart()
  const withoutXmlDeclaration = trimmed.replace(XML_1_0_UTF8_DECLARATION, '')
  if (!/^<svg[\s>]/i.test(withoutXmlDeclaration)) return null
  // Reject anything script-bearing before it is placed in an <img src>.
  if (/<script|onload\s*=|onerror\s*=|javascript:/i.test(withoutXmlDeclaration)) return null
  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(withoutXmlDeclaration)}`
}
