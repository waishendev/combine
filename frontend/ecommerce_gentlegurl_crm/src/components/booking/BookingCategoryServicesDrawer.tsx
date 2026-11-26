'use client'

import { useEffect, useState } from 'react'

import StatusBadge from '@/components/StatusBadge'

type CategorySummary = {
  id: number
  name: string
  cn_name?: string | null
}

type CategoryServiceRow = {
  id: number
  name: string
  cn_name?: string | null
  service_type?: string | null
  is_active: boolean
  image_url?: string | null
  duration_min?: number
  service_price?: string | number
  sort_order: number
}

type Props = {
  categoryId: number
  categoryName: string
  canUpdate: boolean
  onClose: () => void
}

export default function BookingCategoryServicesDrawer({
  categoryId,
  categoryName,
  canUpdate,
  onClose,
}: Props) {
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [category, setCategory] = useState<CategorySummary | null>(null)
  const [services, setServices] = useState<CategoryServiceRow[]>([])
  const [movingId, setMovingId] = useState<number | null>(null)

  const loadServices = async () => {
    setLoading(true)
    setError(null)
    try {
      const res = await fetch(`/api/proxy/admin/booking/categories/${categoryId}/services`, {
        cache: 'no-store',
        headers: { Accept: 'application/json' },
      })
      const payload = await res.json().catch(() => null)
      if (payload && typeof payload === 'object' && payload?.success === false && payload?.message === 'Unauthorized') {
        window.location.replace('/dashboard')
        return
      }
      if (!res.ok) {
        setError('Failed to load category services.')
        setServices([])
        return
      }

      const data = payload?.data && typeof payload.data === 'object' ? payload.data : payload
      const nextCategory = data?.category && typeof data.category === 'object' ? data.category : null
      const rows = Array.isArray(data?.services) ? data.services : []

      setCategory(
        nextCategory
          ? {
              id: Number(nextCategory.id),
              name: String(nextCategory.name ?? categoryName),
              cn_name: nextCategory.cn_name ?? null,
            }
          : { id: categoryId, name: categoryName },
      )
      setServices(
        rows.map((row: Record<string, unknown>) => ({
          id: Number(row.id),
          name: String(row.name ?? '-'),
          cn_name: typeof row.cn_name === 'string' ? row.cn_name : null,
          service_type: typeof row.service_type === 'string' ? row.service_type : null,
          is_active: Boolean(row.is_active),
          image_url: typeof row.image_url === 'string' ? row.image_url : null,
          duration_min: row.duration_min != null ? Number(row.duration_min) : undefined,
          service_price: (row.service_price as string | number | undefined) ?? undefined,
          sort_order: Number(row.sort_order ?? 0),
        })),
      )
    } catch {
      setError('Failed to load category services.')
      setServices([])
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    void loadServices()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [categoryId])

  const runMove = async (serviceId: number, method: 'move-up' | 'move-down') => {
    if (!canUpdate || movingId === serviceId) return
    setMovingId(serviceId)
    try {
      const res = await fetch(
        `/api/proxy/admin/booking/categories/${categoryId}/services/${serviceId}/${method}`,
        {
          method: 'POST',
          headers: { Accept: 'application/json' },
        },
      )
      const payload = await res.json().catch(() => null)
      if (payload && typeof payload === 'object' && payload?.success === false && payload?.message === 'Unauthorized') {
        window.location.replace('/dashboard')
        return
      }
      if (!res.ok) return

      const data = payload?.data && typeof payload.data === 'object' ? payload.data : payload
      const rows = Array.isArray(data?.services) ? data.services : null
      if (!rows) {
        await loadServices()
        return
      }

      setServices(
        rows.map((row: Record<string, unknown>) => ({
          id: Number(row.id),
          name: String(row.name ?? '-'),
          cn_name: typeof row.cn_name === 'string' ? row.cn_name : null,
          service_type: typeof row.service_type === 'string' ? row.service_type : null,
          is_active: Boolean(row.is_active),
          image_url: typeof row.image_url === 'string' ? row.image_url : null,
          duration_min: row.duration_min != null ? Number(row.duration_min) : undefined,
          service_price: (row.service_price as string | number | undefined) ?? undefined,
          sort_order: Number(row.sort_order ?? 0),
        })),
      )
    } catch {
      /* ignore */
    } finally {
      setMovingId(null)
    }
  }

  const title = category?.name || categoryName

  return (
    <div
      className="fixed inset-0 z-50 flex h-[100dvh] max-h-[100dvh] bg-black/40 px-0 md:bg-transparent md:px-0"
      role="dialog"
      aria-modal="true"
      onClick={onClose}
    >
      <div className="hidden min-h-0 flex-1 bg-black/40 md:block" />
      <aside
        className="ml-auto flex h-full min-h-0 w-full max-w-2xl flex-col bg-white shadow-2xl"
        onClick={(event) => event.stopPropagation()}
      >
        <div className="flex items-center justify-between border-b border-gray-200 px-5 py-4">
          <div>
            <h3 className="text-sm font-semibold text-gray-900">Category Services</h3>
            <p className="mt-0.5 text-xs text-slate-500">
              {title}
              {category?.cn_name ? ` · ${category.cn_name}` : ''}
            </p>
          </div>
          <button
            type="button"
            className="text-gray-500 hover:text-gray-700"
            onClick={onClose}
            aria-label="Close"
          >
            <i className="fa-solid fa-xmark" />
          </button>
        </div>

        <div className="min-h-0 flex-1 overflow-y-auto px-5 py-4">
          <p className="mb-4 text-xs text-slate-500">
            Order here controls how services appear in the booking shop for this category.
          </p>

          {error ? <p className="mb-3 text-sm text-rose-600">{error}</p> : null}

          {loading ? (
            <p className="text-sm text-slate-500">Loading services…</p>
          ) : services.length === 0 ? (
            <p className="text-sm text-slate-500">No services in this category.</p>
          ) : (
            <div className="overflow-hidden rounded border border-gray-200">
              <table className="min-w-full divide-y divide-gray-200 text-sm">
                <thead className="bg-slate-50">
                  <tr>
                    <th className="px-3 py-2 text-left font-semibold text-slate-600">Service</th>
                    <th className="px-3 py-2 text-left font-semibold text-slate-600">Status</th>
                    <th className="px-3 py-2 text-left font-semibold text-slate-600">Sort Order</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {services.map((service, index) => (
                    <tr key={service.id}>
                      <td className="px-3 py-2">
                        <div className="flex items-center gap-3">
                          {service.image_url ? (
                            <img
                              src={service.image_url}
                              alt={service.name}
                              className="h-9 w-9 rounded object-cover border border-gray-200"
                            />
                          ) : (
                            <div className="h-9 w-9 rounded bg-gray-100 border border-dashed border-gray-300" />
                          )}
                          <div>
                            <div className="font-medium text-slate-900">{service.name}</div>
                            {service.cn_name ? (
                              <div className="text-xs text-slate-500">{service.cn_name}</div>
                            ) : null}
                          </div>
                        </div>
                      </td>
                      <td className="px-3 py-2">
                        <StatusBadge
                          status={service.is_active ? 'active' : 'inactive'}
                          label={service.is_active ? 'Active' : 'Inactive'}
                        />
                      </td>
                      <td className="px-3 py-2">
                        {canUpdate ? (
                          <div className="flex items-center gap-3">
                            <button
                              type="button"
                              className="inline-flex h-7 w-7 items-center justify-center rounded bg-blue-500 text-white hover:bg-blue-600 disabled:cursor-not-allowed disabled:opacity-30"
                              onClick={() => void runMove(service.id, 'move-up')}
                              disabled={index === 0 || movingId === service.id}
                              aria-label="Move up"
                              title="Move up"
                            >
                              <i className="fa-solid fa-chevron-up text-xs" />
                            </button>
                            <span className="min-w-[1.5rem] text-center text-sm font-medium text-slate-700">
                              {service.sort_order}
                            </span>
                            <button
                              type="button"
                              className="inline-flex h-7 w-7 items-center justify-center rounded bg-blue-500 text-white hover:bg-blue-600 disabled:cursor-not-allowed disabled:opacity-30"
                              onClick={() => void runMove(service.id, 'move-down')}
                              disabled={index === services.length - 1 || movingId === service.id}
                              aria-label="Move down"
                              title="Move down"
                            >
                              <i className="fa-solid fa-chevron-down text-xs" />
                            </button>
                          </div>
                        ) : (
                          <span>{service.sort_order}</span>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      </aside>
    </div>
  )
}
