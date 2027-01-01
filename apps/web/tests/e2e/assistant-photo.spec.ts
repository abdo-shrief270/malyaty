import { expect, type Page, test } from '@playwright/test'
import { AssistantApi } from '../../layers/assistant/tests/support/assistant-api'
import { stubApi } from './support'

/** What a phone held upright makes: a picture lying on its side, 3000 x 1500, with a note (EXIF) to turn it by a quarter. */
async function phonePhoto(page: Page): Promise<Buffer> {
  const picture = await page.evaluate(() => {
    const canvas = document.createElement('canvas')
    canvas.width = 3000
    canvas.height = 1500
    const context = canvas.getContext('2d')!
    context.fillStyle = '#cfd8e6'
    context.fillRect(0, 0, 3000, 1500)
    context.fillStyle = '#0f1b2d'
    for (let line = 0; line < 9; line++) context.fillRect(300 + line * 260, 200, 60, 1100)
    return canvas.toDataURL('image/jpeg').split(',')[1]!
  })
  const jpeg = Buffer.from(picture, 'base64')
  const exif = Buffer.from('ffe1002245786966000049492a0008000000010012010300010000000600000000000000', 'hex')
  return Buffer.concat([jpeg.subarray(0, 2), exif, jpeg.subarray(2)])
}

// From the camera button on the home page to something saved, on a phone and on a computer, in both languages.
for (const { name, prefix, width } of [
  { name: 'Arabic', prefix: '', width: 390 },
  { name: 'English', prefix: '/en', width: 1280 },
]) {
  test(`in ${name}: a photo of a receipt becomes an expense with one tap`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 })
    const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    const sent: { width: number; height: number; type: string; hasExif: boolean }[] = []
    await page.exposeFunction('noteSentPhoto', (photo: (typeof sent)[number]) => sent.push(photo))
    // A browser does not tell its driver what files a request carries, so the page itself looks.
    await page.addInitScript(() => {
      const send = window.fetch
      window.fetch = async (input, init) => {
        const photo = init?.body instanceof FormData ? init.body.get('photo') : null
        if (photo instanceof File) {
          const { width, height } = await createImageBitmap(photo)
          const hasExif = new TextDecoder('latin1').decode(await photo.arrayBuffer()).includes('Exif')
          await (window as unknown as { noteSentPhoto: (value: object) => Promise<void> }).noteSentPhoto({ width, height, type: photo.type, hasExif })
        }
        return send(input, init)
      }
    })
    const api = await stubApi(page, new AssistantApi({}))

    await page.goto(`${prefix}/app`)
    await expect(page.getByTestId('claude-photo')).toBeVisible()
    await expect(page.getByTestId('insight-ask')).toBeVisible()
    const photo = await phonePhoto(page)
    await page.route('**/assistant/messages/*/photo', (route) => route.fulfill({ contentType: 'image/jpeg', body: photo }))
    for (const button of ['claude-photo', 'claude-voice', 'claude-send']) {
      const box = await page.getByTestId(button).boundingBox()
      expect(Math.min(box!.width, box!.height), button).toBeGreaterThanOrEqual(44)
    }

    const chooser = page.waitForEvent('filechooser')
    await page.getByTestId('claude-photo').click()
    await (await chooser).setFiles({ name: 'IMG_1.jpg', mimeType: 'image/jpeg', buffer: photo })
    await expect(page.getByTestId('claude-photo-preview')).toBeVisible()
    expect(await overflow()).toBe(0)
    await page.getByTestId('claude-send').click()

    await expect(page.getByTestId('claude-consent')).toBeVisible()
    await expect(page.getByTestId('photo')).toBeVisible()
    expect(sent).toEqual([])
    await page.getByTestId('agree').click()
    await expect(page.getByTestId('card')).toBeVisible()
    // Smaller, upright, and without what the camera wrote into it.
    expect(sent).toEqual([{ width: 1000, height: 2000, type: 'image/jpeg', hasExif: false }])
    expect(await overflow()).toBe(0)
    expect(api.requests.some((request) => request.path.endsWith('/confirm'))).toBe(false)
    // Chosen for the next message meanwhile.
    await page.getByTestId('claude-photo-input').setInputFiles({ name: 'IMG_2.jpg', mimeType: 'image/jpeg', buffer: photo })
    await expect(page.getByTestId('claude-photo-preview')).toBeVisible()
    await page.getByTestId('card-confirm').click()
    await expect(page.getByTestId('card-done')).toBeVisible()

    // Saving takes neither photo off the page, and the chat goes on.
    const isDrawn = (testId: string) => page.getByTestId(testId).first().evaluate((image: HTMLImageElement) => image.decode().then(() => image.naturalHeight))
    expect(await isDrawn('photo')).toBe(2000)
    expect(await isDrawn('claude-photo-preview')).toBe(2000)
    await page.getByTestId('claude-photo-remove').click()
    await page.getByTestId('claude-text').fill('How much for food?')
    await page.getByTestId('claude-send').click()
    await expect(page.getByTestId('figure')).toBeVisible()
    await expect(page.getByTestId('photo')).toHaveCount(1)
    expect(await isDrawn('photo')).toBe(2000)

    // Opened again, the photo comes from the API.
    await page.reload()
    await expect(page.getByTestId('photo')).toBeVisible()
    expect(await page.getByTestId('photo').evaluate((image: HTMLImageElement) => image.naturalHeight)).toBe(3000)
  })
}

test('a file that is no picture is refused with a word about it', async ({ page }) => {
  await stubApi(page, new AssistantApi())
  await page.goto('/en/app')
  await page.getByTestId('claude-photo-input').setInputFiles({ name: 'IMG_1.HEIC', mimeType: 'image/heic', buffer: Buffer.from('not for this browser') })
  await expect(page.getByTestId('claude-photo-error')).toContainText('JPEG or PNG')
})
