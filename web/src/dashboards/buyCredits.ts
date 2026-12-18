/**
 * Where AI credits are bought, when the server sent a page for it (`buy_url`, when AI Pulse
 * refused because the AI allowance is used up and buying credits would let the person carry on).
 *
 * An https link only, with no user name or password in it. Anything else is no link at all.
 */
export function buyCreditsHref(value: unknown): string | null {
  if (typeof value !== 'string' || value.length > 300) return null
  try {
    const url = new URL(value)
    return url.protocol === 'https:' && url.username === '' && url.password === '' ? value : null
  } catch {
    return null
  }
}
