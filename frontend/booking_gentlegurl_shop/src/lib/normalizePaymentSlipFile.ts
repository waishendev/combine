const MAX_BYTES = 5 * 1024 * 1024
const MAX_EDGE = 2000
const JPEG_QUALITY = 0.85

const isPdfFile = (file: File) => {
  const type = (file.type || "").toLowerCase()
  const name = file.name.toLowerCase()
  return type === "application/pdf" || name.endsWith(".pdf")
}

const isHeicLike = (file: File) => {
  const type = (file.type || "").toLowerCase()
  const name = file.name.toLowerCase()
  return (
    type.includes("heic")
    || type.includes("heif")
    || name.endsWith(".heic")
    || name.endsWith(".heif")
  )
}

const isAlreadyAllowedImage = (file: File) => {
  const type = (file.type || "").toLowerCase()
  return type === "image/jpeg" || type === "image/jpg" || type === "image/png" || type === "image/webp"
}

const loadImageElement = (url: string) =>
  new Promise<HTMLImageElement>((resolve, reject) => {
    const img = new Image()
    img.onload = () => resolve(img)
    img.onerror = () => reject(new Error("Unable to read this image on your device."))
    img.src = url
  })

const canvasToJpegFile = async (
  source: CanvasImageSource,
  width: number,
  height: number,
  fileName: string,
): Promise<File> => {
  const scale = Math.min(1, MAX_EDGE / Math.max(width, height))
  const targetW = Math.max(1, Math.round(width * scale))
  const targetH = Math.max(1, Math.round(height * scale))

  const canvas = document.createElement("canvas")
  canvas.width = targetW
  canvas.height = targetH
  const ctx = canvas.getContext("2d")
  if (!ctx) {
    throw new Error("Unable to process this image. Please try JPG or PNG.")
  }
  ctx.drawImage(source, 0, 0, targetW, targetH)

  const blob = await new Promise<Blob | null>((resolve) => {
    canvas.toBlob((value) => resolve(value), "image/jpeg", JPEG_QUALITY)
  })
  if (!blob) {
    throw new Error("Unable to convert this photo. Please try JPG or PNG.")
  }
  if (blob.size > MAX_BYTES) {
    throw new Error("Photo is still too large after compression. Please choose a smaller image.")
  }

  const safeName = fileName.replace(/\.(heic|heif|png|webp|jpeg|jpg)$/i, "") || "payment-slip"
  return new File([blob], `${safeName}.jpg`, { type: "image/jpeg", lastModified: Date.now() })
}

/**
 * iPhone Photos often pick HEIC / huge camera files. Backend only accepts
 * jpg/jpeg/png/webp/pdf ≤ 5MB — convert/compress images before upload.
 */
export async function normalizePaymentSlipFile(file: File): Promise<File> {
  if (isPdfFile(file)) {
    if (file.size > MAX_BYTES) {
      throw new Error("File is too large. Maximum payment proof size is 5MB.")
    }
    return file
  }

  if (isAlreadyAllowedImage(file) && file.size <= MAX_BYTES && !isHeicLike(file)) {
    return file
  }

  // Empty MIME on some iPhones — still try image conversion if extension looks like a photo.
  const name = file.name.toLowerCase()
  const looksLikeImage =
    (file.type || "").startsWith("image/")
    || isHeicLike(file)
    || /\.(jpe?g|png|webp|heic|heif)$/i.test(name)
    || !file.type

  if (!looksLikeImage) {
    throw new Error("Invalid file type. Please upload JPG, PNG, WEBP, or PDF.")
  }

  try {
    if (typeof createImageBitmap === "function") {
      const bitmap = await createImageBitmap(file)
      try {
        return await canvasToJpegFile(bitmap, bitmap.width, bitmap.height, file.name)
      } finally {
        bitmap.close()
      }
    }
  } catch {
    // Fall through to <img> decode (Safari HEIC often works this way).
  }

  const objectUrl = URL.createObjectURL(file)
  try {
    const img = await loadImageElement(objectUrl)
    return await canvasToJpegFile(img, img.naturalWidth || img.width, img.naturalHeight || img.height, file.name)
  } catch {
    throw new Error(
      isHeicLike(file)
        ? "iPhone HEIC photos are not supported directly. Please choose “Most Compatible” / JPG in Photos, or export as JPG/PNG/PDF."
        : "Unable to process this photo. Please upload JPG, PNG, WEBP, or PDF (max 5MB).",
    )
  } finally {
    URL.revokeObjectURL(objectUrl)
  }
}

export const PAYMENT_SLIP_ACCEPT = "image/*,application/pdf,.pdf,.jpg,.jpeg,.png,.webp,.heic,.heif"
export const PAYMENT_SLIP_HINT =
  "Accepted: JPG, PNG, WEBP, PDF (max 5MB). iPhone photos are converted to JPG automatically when possible."
