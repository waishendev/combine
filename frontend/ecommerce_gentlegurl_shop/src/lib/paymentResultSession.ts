export type PaymentResultSession = {
  order_no?: string | null
  order_id?: number | null
  payment_method?: string | null
}

const STORAGE_KEY = "ecommerce_payment_result_v1"

export function savePaymentResultSession(payload: PaymentResultSession) {
  if (typeof window === "undefined") return
  try {
    const next: PaymentResultSession = {
      order_no: payload.order_no ?? null,
      order_id: payload.order_id ?? null,
      payment_method: payload.payment_method ?? null,
    }
    if (!next.order_no && !(next.order_id && next.order_id > 0)) return
    window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(next))
  } catch {
    // ignore quota / private mode
  }
}

export function readPaymentResultSession(): PaymentResultSession | null {
  if (typeof window === "undefined") return null
  try {
    const raw = window.sessionStorage.getItem(STORAGE_KEY)
    if (!raw) return null
    const parsed = JSON.parse(raw) as PaymentResultSession
    if (!parsed || typeof parsed !== "object") return null
    return {
      order_no: typeof parsed.order_no === "string" ? parsed.order_no : null,
      order_id: typeof parsed.order_id === "number" ? parsed.order_id : Number(parsed.order_id) || null,
      payment_method: typeof parsed.payment_method === "string" ? parsed.payment_method : null,
    }
  } catch {
    return null
  }
}
