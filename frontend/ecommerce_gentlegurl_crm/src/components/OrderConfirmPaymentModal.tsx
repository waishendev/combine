'use client'

import { useState } from 'react'
import { useI18n } from '@/lib/i18n'

interface OrderConfirmPaymentModalProps {
  orderId: number
  linkedBookingCount?: number
  onClose: () => void
  onSuccess: () => void
  zIndexClassName?: string
}

export default function OrderConfirmPaymentModal({
  orderId,
  linkedBookingCount = 0,
  onClose,
  onSuccess,
  zIndexClassName = 'z-[60]',
}: OrderConfirmPaymentModalProps) {
  const { t } = useI18n()
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [succeeded, setSucceeded] = useState(false)

  const handleSubmit = async () => {
    setSubmitting(true)
    setError(null)

    try {
      const res = await fetch(`/api/proxy/ecommerce/orders/${orderId}/confirm-payment`, {
        method: 'PUT',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
      })

      const data = await res.json().catch(() => null)
      if (data && typeof data === 'object') {
        if (data?.success === false && data?.message === 'Unauthorized') {
          window.location.replace('/dashboard')
          return
        }
      }

      if (!res.ok) {
        if (data && typeof data === 'object') {
          if ('message' in data && typeof data.message === 'string') {
            setError(data.message)
            return
          }
          if ('errors' in data && typeof data.errors === 'object') {
            const errors = data.errors as Record<string, unknown>
            const firstKey = Object.keys(errors)[0]
            if (firstKey) {
              const firstValue = errors[firstKey]
              if (Array.isArray(firstValue) && typeof firstValue[0] === 'string') {
                setError(firstValue[0])
                return
              }
              if (typeof firstValue === 'string') {
                setError(firstValue)
                return
              }
            }
          }
        }
        setError('Failed to confirm payment')
        return
      }

      // Show success immediately — parent refresh can happen after OK.
      setSucceeded(true)
    } catch (err) {
      console.error(err)
      setError('Failed to confirm payment')
    } finally {
      setSubmitting(false)
    }
  }

  const finishSuccess = () => {
    onSuccess()
    onClose()
  }

  return (
    <div className={`fixed inset-0 ${zIndexClassName} flex items-center justify-center p-4`}>
      <div
        className="absolute inset-0 bg-black/50"
        onClick={() => {
          if (submitting) return
          if (succeeded) {
            finishSuccess()
            return
          }
          onClose()
        }}
      />
      <div className="relative mx-auto w-full max-w-md max-h-[calc(100vh-2rem)] overflow-y-auto rounded-lg bg-white shadow-lg">
        {succeeded ? (
          <div className="px-5 py-8 text-center">
            <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-emerald-100 text-emerald-600">
              <i className="fa-solid fa-circle-check text-3xl" aria-hidden />
            </div>
            <h2 className="mt-4 text-xl font-bold text-slate-950">Payment confirmed</h2>
            <p className="mt-2 text-sm text-slate-600">
              Order #{orderId} payment has been confirmed successfully.
              {linkedBookingCount > 1
                ? ` ${linkedBookingCount} linked bookings were confirmed together.`
                : ''}
            </p>
            <button
              type="button"
              onClick={finishSuccess}
              className="mt-6 w-full rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-emerald-700"
            >
              OK
            </button>
          </div>
        ) : (
          <>
            <div className="flex items-center justify-between border-b border-gray-300 px-5 py-4">
              <h2 className="text-lg font-semibold">Confirm Payment</h2>
              <button
                onClick={() => {
                  if (!submitting) onClose()
                }}
                className="text-2xl leading-none text-gray-500 hover:text-gray-700"
                aria-label={t('common.close')}
                type="button"
              >
                <i className="fa-solid fa-xmark" />
              </button>
            </div>

            <div className="space-y-4 px-5 py-4">
              <p className="text-sm text-gray-700">
                Are you sure you want to confirm payment for this order?
              </p>
              {linkedBookingCount > 1 ? (
                <p className="rounded-md border border-indigo-200 bg-indigo-50 px-3 py-2 text-sm text-indigo-900">
                  This deposit order is linked to {linkedBookingCount} bookings. Confirming payment will confirm all linked bookings together.
                </p>
              ) : null}

              {error && (
                <div className="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">
                  {error}
                </div>
              )}

              <div className="flex items-center justify-end gap-3 pt-2">
                <button
                  type="button"
                  className="rounded-md border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                  onClick={() => {
                    if (!submitting) onClose()
                  }}
                  disabled={submitting}
                >
                  Cancel
                </button>
                <button
                  type="button"
                  className="rounded-md bg-green-600 px-4 py-2 text-sm text-white hover:bg-green-700 disabled:opacity-50"
                  onClick={handleSubmit}
                  disabled={submitting}
                >
                  {submitting ? 'Confirming...' : 'Confirm Payment'}
                </button>
              </div>
            </div>
          </>
        )}
      </div>
    </div>
  )
}
