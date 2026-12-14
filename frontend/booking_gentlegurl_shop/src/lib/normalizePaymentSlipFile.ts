const MAX_BYTES = 5 * 1024 * 1024
// Keep under common PHP/Cloudflare limits and Instagram WebView memory.
const TARGET_BYTES = 1800 * 1024
const MAX_EDGE = 1280
const JPEG_QUALITY = 0.72

const HEIC_HELP =
  "Instagram browser cannot upload this iPhone photo format. Please take a Screenshot of the receipt, then upload the screenshot. Or open this page in Safari."

const isPdfFile = (file: File) => {
  const type = (file.type || "").toLowerCase()
  const name = file.name.toLowerCase()
  return type === "application/pdf" || name.endsWith(".pdf")
}

const isHeicNameOrType = (file: File) => {
  const type = (file.type || "").toLowerCase()
  const name = file.name.toLowerCase()
  return (
    type.includes("heic")
    || type.includes("heif")
    || name.endsWith(".heic")
    || name.endsWith(".heif")
  )
}

const withMime = (file: File, mime: string, ext: string): File => {
  const base = file.name.replace(/\.[^.]+$/, "") || "payment-slip"
  if (file.type === mime && file.name.toLowerCase().endsWith(`.${ext}`)) return file
  return new File([file], `${base}.${ext}`, { type: mime, lastModified: file.lastModified || Date.now() })
}

const readHeader = async (file: File, length = 64): Promise<Uint8Array> => {
  const buffer = await file.slice(0, length).arrayBuffer()
  return new Uint8Array(buffer)
}

const headerAscii = (bytes: Uint8Array, start: number, size: number) =>
  String.fromCharCode(...bytes.slice(start, start + size))

type SniffedKind = "jpeg" | "png" | "webp" | "pdf" | "heic" | "unknown"

const sniffKind = (bytes: Uint8Array): SniffedKind => {
  if (bytes.length >= 3 && bytes[0] === 0xff && bytes[1] === 0xd8 && bytes[2] === 0xff) return "jpeg"
  if (
    bytes.length >= 8
    && bytes[0] === 0x89
    && bytes[1] === 0x50
    && bytes[2] === 0x4e
    && bytes[3] === 0x47
  ) {
    return "png"
  }
  if (bytes.length >= 12 && headerAscii(bytes, 0, 4) === "RIFF" && headerAscii(bytes, 8, 4) === "WEBP") {
    return "webp"
  }
  if (bytes.length >= 5 && headerAscii(bytes, 0, 5) === "%PDF-") return "pdf"
  // HEIF/HEIC: ....ftyp + brand heic/heif/mif1/msf1/heix/...
  if (bytes.length >= 12 && headerAscii(bytes, 4, 4) === "ftyp") {
    const brand = headerAscii(bytes, 8, 4).toLowerCase()
    if (["heic", "heix", "heif", "hevc", "hevx", "mif1", "msf1"].includes(brand)) return "heic"
    // Some HEIC use other brands later; treat unknown ftyp from Photos as heic-risk on iPhone.
    if (isLikelyHeifBrand(brand)) return "heic"
  }
  return "unknown"
}

const isLikelyHeifBrand = (brand: string) =>
  brand.includes("hei") || brand.includes("mif") || brand.includes("msf")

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
  const scale = Math.min(1, MAX_EDGE / Math.max(width, height, 1))
  const targetW = Math.max(1, Math.round(width * scale))
  const targetH = Math.max(1, Math.round(height * scale))

  const canvas = document.createElement("canvas")
  canvas.width = targetW
  canvas.height = targetH
  const ctx = canvas.getContext("2d")
  if (!ctx) throw new Error("Unable to process this image. Please upload a Screenshot instead.")
  ctx.drawImage(source, 0, 0, targetW, targetH)

  let blob: Blob | null = null
  for (const quality of [JPEG_QUALITY, 0.6, 0.45]) {
    blob = await new Promise<Blob | null>((resolve) => {
      canvas.toBlob((value) => resolve(value), "image/jpeg", quality)
    })
    if (blob && blob.size <= TARGET_BYTES) break
  }

  if (!blob) throw new Error("Unable to convert this photo. Please upload a Screenshot instead.")
  if (blob.size > MAX_BYTES) {
    throw new Error("Photo is still too large. Please upload a Screenshot of the receipt.")
  }

  const safeName = fileName.replace(/\.(heic|heif|png|webp|jpeg|jpg)$/i, "") || "payment-slip"
  return new File([blob], `${safeName}.jpg`, { type: "image/jpeg", lastModified: Date.now() })
}

const decodeToJpeg = async (file: File): Promise<File> => {
  // Prefer <img> over createImageBitmap — safer in Instagram / WKWebView.
  const objectUrl = URL.createObjectURL(file)
  try {
    const img = await loadImageElement(objectUrl)
    return await canvasToJpegFile(img, img.naturalWidth || img.width, img.naturalHeight || img.height, file.name)
  } finally {
    URL.revokeObjectURL(objectUrl)
  }
}

/**
 * Prepare payment-slip file for Instagram / iPhone.
 * Never canvas-decode HEIC in-app browsers (crashes → "Something went wrong").
 * JPEG/PNG under size: only fix MIME, then upload.
 */
export async function normalizePaymentSlipFile(file: File): Promise<File> {
  if (!file || file.size <= 0) {
    throw new Error("No file selected. Please choose your payment screenshot again.")
  }
  if (file.size > MAX_BYTES) {
    throw new Error("File is too large (max 5MB). Please upload a Screenshot of the receipt.")
  }

  if (isPdfFile(file)) {
    return withMime(file, "application/pdf", "pdf")
  }

  if (isHeicNameOrType(file)) {
    throw new Error(HEIC_HELP)
  }

  let kind: SniffedKind = "unknown"
  try {
    kind = sniffKind(await readHeader(file))
  } catch {
    kind = "unknown"
  }

  if (kind === "heic") {
    throw new Error(HEIC_HELP)
  }
  if (kind === "pdf") {
    return withMime(file, "application/pdf", "pdf")
  }
  if (kind === "jpeg" && file.size <= TARGET_BYTES) {
    return withMime(file, "image/jpeg", "jpg")
  }
  if (kind === "png" && file.size <= TARGET_BYTES) {
    return withMime(file, "image/png", "png")
  }
  if (kind === "webp" && file.size <= TARGET_BYTES) {
    return withMime(file, "image/webp", "webp")
  }

  // Oversized JPEG/PNG/WebP → downscale. Unknown type under size → try mild decode once.
  try {
    return await decodeToJpeg(file)
  } catch {
    throw new Error(
      "Unable to process this photo in Instagram. Please take a Screenshot of the receipt and upload that, or open this page in Safari.",
    )
  }
}

// No image/* / .heic — helps Safari/iOS auto-convert Photos to JPEG when possible.
export const PAYMENT_SLIP_ACCEPT =
  "image/jpeg,image/png,image/webp,application/pdf,.jpg,.jpeg,.png,.webp,.pdf"
export const PAYMENT_SLIP_HINT =
  "On iPhone (especially Instagram): take a Screenshot of your receipt, then upload the screenshot."
