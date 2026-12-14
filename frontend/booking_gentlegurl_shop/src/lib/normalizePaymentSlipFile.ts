// Backend validates max 5MB, but some PHP installs still ship upload_max_filesize=2M.
// Stay safely under 2MB so iPhone camera photos don't silently fail before Laravel runs.
const MAX_BYTES = 5 * 1024 * 1024
const TARGET_BYTES = 1800 * 1024
const MAX_EDGE = 1800
const JPEG_QUALITY = 0.8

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

const guessImageMime = (file: File): string | null => {
  const type = (file.type || "").toLowerCase()
  if (type === "image/jpeg" || type === "image/jpg") return "image/jpeg"
  if (type === "image/png") return "image/png"
  if (type === "image/webp") return "image/webp"
  const name = file.name.toLowerCase()
  if (name.endsWith(".jpg") || name.endsWith(".jpeg")) return "image/jpeg"
  if (name.endsWith(".png")) return "image/png"
  if (name.endsWith(".webp")) return "image/webp"
  return null
}

const withMime = (file: File, mime: string, ext: string): File => {
  const base = file.name.replace(/\.[^.]+$/, "") || "payment-slip"
  if (file.type === mime && file.name.toLowerCase().endsWith(`.${ext}`)) return file
  return new File([file], `${base}.${ext}`, { type: mime, lastModified: file.lastModified || Date.now() })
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
  quality = JPEG_QUALITY,
): Promise<File> => {
  const scale = Math.min(1, MAX_EDGE / Math.max(width, height, 1))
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

  let blob = await new Promise<Blob | null>((resolve) => {
    canvas.toBlob((value) => resolve(value), "image/jpeg", quality)
  })

  for (const nextQuality of [0.7, 0.55, 0.42]) {
    if (!blob || blob.size <= TARGET_BYTES) break
    blob = await new Promise<Blob | null>((resolve) => {
      canvas.toBlob((value) => resolve(value), "image/jpeg", nextQuality)
    })
  }

  if (!blob) {
    throw new Error("Unable to convert this photo. Please try JPG or PNG.")
  }
  if (blob.size > MAX_BYTES) {
    throw new Error("Photo is still too large after compression. Please choose a smaller image or take a screenshot of the receipt.")
  }

  const safeName = fileName.replace(/\.(heic|heif|png|webp|jpeg|jpg)$/i, "") || "payment-slip"
  return new File([blob], `${safeName}.jpg`, { type: "image/jpeg", lastModified: Date.now() })
}

const decodeToJpeg = async (file: File): Promise<File> => {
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
    // Fall through to <img> decode.
  }

  const objectUrl = URL.createObjectURL(file)
  try {
    const img = await loadImageElement(objectUrl)
    return await canvasToJpegFile(img, img.naturalWidth || img.width, img.naturalHeight || img.height, file.name)
  } finally {
    URL.revokeObjectURL(objectUrl)
  }
}

/**
 * iPhone Photos often pick HEIC / huge camera files. Backend only accepts
 * jpg/jpeg/png/webp/pdf ≤ 5MB — convert/compress images before upload.
 *
 * Important: keep accept= without HEIC / image/* so iOS Safari auto-transcodes
 * Photos library picks to JPEG (Instagram / in-app browsers included).
 */
export async function normalizePaymentSlipFile(file: File): Promise<File> {
  if (isPdfFile(file)) {
    if (file.size > MAX_BYTES) {
      throw new Error("File is too large. Maximum payment proof size is 5MB.")
    }
    return withMime(file, "application/pdf", "pdf")
  }

  const knownMime = guessImageMime(file)
  if (knownMime && file.size <= TARGET_BYTES && !isHeicLike(file)) {
    const ext = knownMime === "image/png" ? "png" : knownMime === "image/webp" ? "webp" : "jpg"
    // Always set an explicit MIME — empty File.type on iPhone becomes octet-stream in FormData.
    return withMime(file, knownMime === "image/jpg" ? "image/jpeg" : knownMime, ext)
  }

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
    return await decodeToJpeg(file)
  } catch {
    throw new Error(
      isHeicLike(file)
        ? "This iPhone photo format (HEIC) could not be converted here. Please take a Screenshot of the receipt and upload that, or choose JPG in Settings → Camera → Formats → Most Compatible."
        : "Unable to process this photo. Please upload a JPG/PNG screenshot of your receipt (max 5MB).",
    )
  }
}

// Do NOT include image/* or .heic — that stops iOS from auto-converting Photos to JPEG.
export const PAYMENT_SLIP_ACCEPT =
  "image/jpeg,image/png,image/webp,application/pdf,.jpg,.jpeg,.png,.webp,.pdf"
export const PAYMENT_SLIP_HINT =
  "Accepted: JPG, PNG, WEBP, PDF (max 5MB). On iPhone, prefer a Screenshot of the receipt if Photos upload fails."
