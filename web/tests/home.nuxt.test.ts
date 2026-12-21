import { mountSuspended } from '@nuxt/test-utils/runtime'
import { describe, expect, it } from 'vitest'
import Home from '~/pages/index.vue'

describe('home page', () => {
  it('shows the product name from the app.name key', async () => {
    const page = await mountSuspended(Home)
    expect(page.get('[data-testid="app-name"]').text()).toBe('ماليّاتي')
  })
})
