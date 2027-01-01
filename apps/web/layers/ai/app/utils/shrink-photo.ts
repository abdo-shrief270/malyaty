// What a photo is made into before it is sent: big enough for Claude to read a receipt, small enough for a phone's connection.
const LONGEST_SIDE = 2000

/**
 * The photo as a JPEG of at most 2,000 pixels, the right way up. Drawing it anew also leaves behind what the camera wrote
 * into the file, such as the place. Rejects when the browser cannot read it: HEIC opens in Safari only.
 */
export async function shrinkPhoto(file: Blob): Promise<File> {
  const url = URL.createObjectURL(file)
  try {
    const image = new Image()
    image.src = url
    await image.decode()
    const share = Math.min(1, LONGEST_SIDE / Math.max(image.naturalWidth, image.naturalHeight))
    const canvas = document.createElement('canvas')
    canvas.width = Math.max(1, Math.round(image.naturalWidth * share))
    canvas.height = Math.max(1, Math.round(image.naturalHeight * share))
    const context = canvas.getContext('2d')
    if (!context) throw new Error('This browser cannot draw.')
    // A JPEG has no see-through parts: they would turn black.
    context.fillStyle = '#ffffff'
    context.fillRect(0, 0, canvas.width, canvas.height)
    context.imageSmoothingQuality = 'high'
    context.drawImage(image, 0, 0, canvas.width, canvas.height)
    const small = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85))
    if (!small) throw new Error('The photo could not be made smaller.')
    return new File([small], 'photo.jpg', { type: 'image/jpeg' })
  } finally {
    URL.revokeObjectURL(url)
  }
}
