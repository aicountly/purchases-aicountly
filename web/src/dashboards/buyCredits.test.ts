import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { buyCreditsHref } from './buyCredits.ts'

describe('buyCreditsHref', () => {
  it('keeps an https link as sent', () => {
    assert.equal(buyCreditsHref('https://manage.aicountly.com/billing?tab=credits'), 'https://manage.aicountly.com/billing?tab=credits')
  })

  it('drops anything that is not a plain https link', () => {
    for (const value of [
      'http://manage.aicountly.com/billing?tab=credits',
      'javascript:alert(1)',
      'data:text/html,hi',
      '//manage.aicountly.com/billing',
      '/billing?tab=credits',
      'https://user:pass@manage.aicountly.com/billing',
      `https://manage.aicountly.com/${'a'.repeat(300)}`,
      '',
      null,
      undefined,
      42,
    ]) {
      assert.equal(buyCreditsHref(value), null, String(value))
    }
  })
})
