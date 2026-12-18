import { buyCreditsHref } from './buyCredits.ts'

/**
 * "Buy AI credits", beside the words that say the AI allowance is used up. Opens Manage's AI
 * credits page in a new tab, and only for an https link the server sent.
 */
export function BuyCreditsLink({ href }: { href: string | null | undefined }) {
  const safe = buyCreditsHref(href)
  if (!safe) return null
  return (
    <a className="aic-link" href={safe} target="_blank" rel="noopener noreferrer">
      Buy AI credits
    </a>
  )
}
