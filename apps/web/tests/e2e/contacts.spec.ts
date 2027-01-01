import { expect, test, type Page } from '@playwright/test'
import { attachment } from '../../layers/attachments/tests/fixtures/attachments'
import * as data from '../../layers/contacts/tests/fixtures/contacts'
import { ContactsApi } from '../../layers/contacts/tests/support/contacts-api'
import { stubApi } from './support'

const { ids } = data
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const picker = (page: Page) => page.getByTestId('contact-picker')

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${data.today}T09:00:00Z`)))

for (const { name, prefix, dir, contacts, search, dues, who, owes, late, added } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', contacts: 'جهات الاتصال', search: 'احمد', dues: 'لك وعليك', who: 'أحمد سمير', owes: 'لك', late: 'متأخر', added: '120.50' },
  { name: 'English', prefix: '/en', dir: 'ltr', contacts: 'Contacts', search: 'احمد', dues: 'Money owed', who: 'أحمد سمير', owes: 'Owes you', late: 'Late', added: '120.50' },
]) {
  test(`in ${name}: a contact is found, an amount is noted with them, and it is in the list`, async ({ page }) => {
    const api = await stubApi(page, new ContactsApi())
    await page.goto(`${prefix}/app`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await page.getByRole('link', { name: contacts, exact: true }).first().click()
    await page.locator('input[name="search"]').fill(search)
    await expect(page.locator('[data-contact-id]')).toHaveCount(1)
    await expect(page.locator(`[data-contact-id="${ids.ahmed}"]`)).toContainText(owes)
    await page.getByRole('link', { name: who }).click()
    await expect(page.getByRole('heading', { level: 1, name: who })).toBeVisible()

    await page.getByTestId('add-due').click()
    await expect(picker(page)).toHaveValue(who)
    await page.locator('input[value="receivable"]').check()
    await page.locator('input[name="title"]').fill('Lunch')
    await page.locator('input[name="amount"]').fill('١٢٠٫٥٠')
    await page.getByTestId('due-save').click()
    await expect(page.getByTestId('due-remaining')).toContainText(added)
    expect(api.calls('POST', '/dues')).toHaveLength(1)
    expect(api.calls('POST', '/dues')[0]?.body?.amount).toEqual({ amount: 12050, currency: 'EGP' })

    await page.getByRole('link', { name: dues, exact: true }).first().click()
    await expect(page.locator('[data-due-id]').first()).toContainText(late)
    await expect(page.getByTestId('dues')).toContainText('Lunch')
  })
}

test('the form of an amount works with the keyboard alone, with a new contact on the way', async ({ page }) => {
  const api = await stubApi(page, new ContactsApi())
  await page.goto('/en/app/dues/new')
  await page.locator('input[value="receivable"]').focus()
  await page.keyboard.press('Space')
  await page.keyboard.press('Tab')
  await expect(picker(page)).toBeFocused()
  await page.keyboard.type('Karim')
  await expect(page.getByTestId('contact-options')).toBeInViewport()
  await expect(page.locator('[data-option]')).toHaveCount(1)
  await expect(picker(page)).toHaveAttribute('aria-activedescendant', (await page.locator('[data-option="new"]').getAttribute('id'))!)
  await page.keyboard.press('Enter')
  await expect(page.locator('dialog[open] input[name="name"]')).toHaveValue('Karim')
  await page.locator('dialog[open] input[name="is_person"]').check()
  await page.locator('dialog[open]').getByTestId('contact-save').press('Enter')
  await expect(page.locator('dialog[open]')).toHaveCount(0)
  await expect(picker(page)).toHaveValue('Karim')
  await expect(picker(page)).toBeFocused()
  await page.keyboard.press('Tab')
  await page.keyboard.type('Lunch')
  await page.keyboard.press('Tab')
  await page.keyboard.type('50')
  await page.keyboard.press('Enter')
  await expect(page.getByRole('heading', { level: 1, name: 'Lunch' })).toBeVisible()
  expect(api.calls('POST', '/dues')).toHaveLength(1)
})

test('what is typed is asked about before it goes away', async ({ page }) => {
  await stubApi(page, new ContactsApi())
  await page.goto('/en/app/contacts')
  await page.getByTestId('add-contact').click()
  await page.keyboard.type('Karim')
  await page.keyboard.press('Escape')
  await expect(page.getByTestId('unsaved')).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(page.getByTestId('unsaved')).toBeHidden()
  await expect(page.locator('dialog[open] input[name="name"]')).toHaveValue('Karim')
  await page.keyboard.press('Escape')
  await page.getByTestId('unsaved').getByTestId('confirm').click()
  await expect(page.locator('dialog[open]')).toHaveCount(0)
  await expect(page.getByTestId('add-contact')).toBeFocused()

  await page.goto('/en/app/dues')
  await page.getByTestId('add-due').click()
  await page.locator('input[name="title"]').fill('Lunch')
  await page.getByTestId('back').click()
  await page.getByTestId('unsaved').getByTestId('cancel').click()
  await expect(page.locator('input[name="title"]')).toHaveValue('Lunch')
  await page.goBack()
  await expect(page.getByTestId('unsaved')).toBeVisible()
  await page.getByTestId('unsaved').getByTestId('confirm').click()
  await expect(page.getByTestId('dues')).toBeVisible()
})

test('a file goes on the amount after it is saved, and the amount is saved once', async ({ page }) => {
  const api = new ContactsApi()
  await stubApi(page, api)
  let sent = 0
  await page.route(/\/api\/v1\/attachments$/, async (route) => {
    sent += 1
    if (sent === 1) return route.abort()
    const due = api.dues.at(-1)!
    const file = attachment('01jfile0000000000000000001', 'receipt.png', { attachable_id: due.id, mime: 'image/png' })
    api.dues = [...api.dues.slice(0, -1), { ...due, attachments: [file] }]
    await route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: file }) })
  })
  await page.goto(`/en/app/dues/new?contact=${ids.mona}&direction=payable`)
  await page.locator('input[name="title"]').fill('Printing')
  await page.locator('input[name="amount"]').fill('80')
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64')
  await page.getByTestId('file-input').setInputFiles({ name: 'receipt.png', mimeType: 'image/png', buffer: png })
  await page.getByTestId('due-save').click()
  await expect(page.getByTestId('due-files')).toBeVisible()
  await expect(page.getByTestId('due-form')).toHaveCount(0)
  await page.getByTestId('retry-upload').click()
  await expect(page.getByTestId('due')).toContainText('receipt.png')
  expect(api.calls('POST', '/dues')).toHaveLength(1)
})

test('an end date that is typed half is asked for, not left out', async ({ page }) => {
  const api = new ContactsApi()
  await stubApi(page, api)
  const sent: string[] = []
  await page.route(/\/api\/v1\/attachments$/, async (route) => {
    sent.push(route.request().postData() ?? '')
    await route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: attachment('01jfile0000000000000000001', 'contract.pdf', { attachable_id: api.dues.at(-1)!.id }) }) })
  })
  await page.goto(`/en/app/dues/new?contact=${ids.mona}&direction=payable`)
  await page.locator('input[name="title"]').fill('Printing')
  await page.locator('input[name="amount"]').fill('80')
  await page.getByTestId('file-input').setInputFiles({ name: 'contract.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') })
  await page.getByTestId('drafts').locator('select').selectOption('contract')
  await page.locator('input[name="expires_on"]').pressSequentially('12')
  await page.getByTestId('due-save').click()
  const files = page.getByTestId('due-files')
  await expect(files).toContainText('Type the whole date, or leave it empty.')
  expect(sent).toHaveLength(0)
  await files.locator('input[name="expires_on"]').fill('2028-01-31')
  await files.getByTestId('upload').click()
  await expect.poll(() => sent.length).toBe(1)
  expect(sent[0]).toContain('2028-01-31')
})

test('nothing of the pages is wider than a phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  const api = new ContactsApi()
  const long = 'A very long name of a company without any end to it and then some more of it'
  api.contacts = api.contacts.map((item) => (item.id === ids.delta ? { ...item, name: long, email: `${'accounts.of.the.company'.repeat(3)}@example.com` } : item))
  api.dues = [...api.dues, data.due('01jbig00000000000000000001', ids.delta, 'Amount'.repeat(20), { amount: data.egp(Number.MAX_SAFE_INTEGER) })]
  await stubApi(page, api)
  for (const prefix of ['', '/en']) {
    for (const path of ['contacts', `contacts/${ids.delta}`, 'dues', 'dues/new', 'dues/01jbig00000000000000000001', `dues/${ids.kitchen}/edit`]) {
      await page.goto(`${prefix}/app/${path}`, { waitUntil: 'networkidle' })
      expect(await overflow(page), `${prefix}/app/${path}`).toBe(0)
    }
    await page.goto(`${prefix}/app/contacts`, { waitUntil: 'networkidle' })
    // The amounts leave room for the name.
    expect((await page.locator(`[data-contact-id="${ids.delta}"] a`).boundingBox())!.width).toBeGreaterThan(75)
    await page.getByTestId('add-contact').click()
    expect(await page.locator('dialog[open]').evaluate((dialog) => dialog.scrollWidth - dialog.clientWidth)).toBe(0)
  }
})
