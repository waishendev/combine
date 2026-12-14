const MAX_BYTES = 5 * 1024 * 1024
const TARGET_BYTES = 5 * 1024 * 1024
const MAX_EDGE = 2000
const JPEG_QUALITY_STEPS = [0.85, 0.72, 0.6]

const HEIC_FAIL =
  "Unable to convert this HEIC photo to JPG. Please try another photo or upload JPG / PNG / PDF."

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
  if (bytes.length >= 8 && bytes[0] === 0x89 && bytes[1] === 0x50 && bytes[2] === 0x4e && bytes[3] === 0x47) {
    return "png"
  }
  if (bytes.length >= 12 && headerAscii(bytes, 0, 4) === "RIFF" && headerAscii(bytes, 8, 4) === "WEBP") {
    return "webp"
  }
  if (bytes.length >= 5 && headerAscii(bytes, 0, 5) === "%PDF-") return "pdf"
  if (bytes.length >= 12 && headerAscii(bytes, 4, 4) === "ftyp") {
    const brand = headerAscii(bytes, 8, 4).toLowerCase()
    if (["heic", "heix", "heif", "hevc", "hevx", "mif1", "msf1"].includes(brand)) return "heic"
    if (brand.includes("hei") || brand.includes("mif") || brand.includes("msf")) return "heic"
  }
  return "unknown"
}

const jpegFileFromBlob = (blob: Blob, fileName: string) => {
  const safeName = fileName.replace(/\.(heic|heif|png|webp|jpeg|jpg)$/i, "") || "payment-slip"
  return new File([blob], `${safeName}.jpg`, { type: "image/jpeg", lastModified: Date.now() })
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
  maxEdge: number,
): Promise<File> => {
  const scale = Math.min(1, maxEdge / Math.max(width, height, 1))
  const targetW = Math.max(1, Math.round(width * scale))
  const targetH = Math.max(1, Math.round(height * scale))

  const canvas = document.createElement("canvas")
  canvas.width = targetW
  canvas.height = targetH
  const ctx = canvas.getContext("2d")
  if (!ctx) throw new Error("Unable to process this image. Please try JPG or PNG.")
  ctx.drawImage(source, 0, 0, targetW, targetH)

  let blob: Blob | null = null
  for (const quality of JPEG_QUALITY_STEPS) {
    blob = await new Promise<Blob | null>((resolve) => {
      canvas.toBlob((value) => resolve(value), "image/jpeg", quality)
    })
    if (blob && blob.size <= TARGET_BYTES) break
  }

  if (!blob) throw new Error("Unable to convert this photo. Please try JPG or PNG.")
  if (blob.size > MAX_BYTES) {
    throw new Error("Photo is still too large (max 5MB). Please choose a smaller file.")
  }

  return jpegFileFromBlob(blob, fileName)
}

const decodeToJpeg = async (file: File): Promise<File> => {
  const objectUrl = URL.createObjectURL(file)
  try {
    const img = await loadImageElement(objectUrl)
    const w = img.naturalWidth || img.width
    const h = img.naturalHeight || img.height
    return await canvasToJpegFile(img, w, h, file.name, MAX_EDGE)
  } finally {
    URL.revokeObjectURL(objectUrl)
  }
}

/** Convert HEIC/HEIF → JPEG via heic2any (dynamic import, browser only). */
const convertHeicToJpeg = async (file: File): Promise<File> => {
  // 1) Native decode works on some Safari builds without a library.
  try {
    return await decodeToJpeg(file)
  } catch {
    // continue to heic2any
  }

  try {
    const heic2anyModule = await import("heic2any")
    const heic2any = heic2anyModule.default
    const converted = await heic2any({
      blob: file,
      toType: "image/jpeg",
      quality: 0.85,
    })
    const blob = Array.isArray(converted) ? converted[0] : converted
    if (!(blob instanceof Blob)) {
      throw new Error("HEIC conversion returned an empty result.")
    }
    const jpeg = jpegFileFromBlob(blob, file.name)
    if (jpeg.size <= TARGET_BYTES) return jpeg
    // Downscale if the converted JPEG is still huge.
    return await decodeToJpeg(jpeg)
  } catch {
    throw new Error(HEIC_FAIL)
  }
}

/**
 * Normalize payment-slip MIME / HEIC / oversized images before upload.
 * Size ceiling matches backend (5MB). HEIC is converted to JPG automatically.
 */
export async function normalizePaymentSlipFile(file: File): Promise<File> {
  if (!file || file.size <= 0) {
    throw new Error("No file selected. Please choose a file again.")
  }
  if (file.size > MAX_BYTES) {
    throw new Error("File is too large. Maximum payment proof size is 5MB.")
  }

  if (isPdfFile(file)) {
    return withMime(file, "application/pdf", "pdf")
  }

  let kind: SniffedKind = "unknown"
  try {
    kind = sniffKind(await readHeader(file))
  } catch {
    kind = "unknown"
  }

  const isHeic = kind === "heic" || isHeicNameOrType(file)
  if (isHeic) {
    return await convertHeicToJpeg(file)
  }

  if (kind === "pdf") {
    return withMime(file, "application/pdf", "pdf")
  }
  if ((kind === "jpeg" || kind === "png" || kind === "webp") && file.size <= TARGET_BYTES) {
    const mime = kind === "png" ? "image/png" : kind === "webp" ? "image/webp" : "image/jpeg"
    const ext = kind === "png" ? "png" : kind === "webp" ? "webp" : "jpg"
    return withMime(file, mime, ext)
  }

  try {
    return await decodeToJpeg(file)
  } catch {
    throw new Error("Unable to process this photo. Please upload JPG, PNG, WEBP, HEIC, or PDF (max 5MB).")
  }
}

export const PAYMENT_SLIP_ACCEPT =
  "image/jpeg,image/png,image/webp,image/heic,image/heif,application/pdf,.jpg,.jpeg,.png,.webp,.heic,.heif,.pdf"
export const PAYMENT_SLIP_HINT = "Accepted: jpg, jpeg, png, webp, heic, pdf (max 5MB). HEIC is converted to JPG automatically."
