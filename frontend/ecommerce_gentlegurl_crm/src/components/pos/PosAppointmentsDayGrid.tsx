'use client'

import { useLayoutEffect, useMemo, useRef } from 'react'

import { branchDisplayCode } from '@/lib/branchDisplay'
import {
  formatPosScheduleTimeLabel,
  getPosAppointmentEndAt,
  getPosAppointmentStartAt,
  minutesFromPosAppointmentSchedule,
  parsePosAppointmentScheduleYmd,
  posAppointmentDayBlockClass,
  posAppointmentDayBlockSubtextClass,
  posAppointmentVisualToneFromRow,
  resolvePosAppointmentDayGridEndMinutes,
  resolvePosAppointmentEndIso,
} from './posAppointmentHelpers'
import {
  POS_APPOINTMENT_DAY_END_MIN,
  POS_APPOINTMENT_DAY_START_MIN,
  POS_APPOINTMENT_SLOT_MINUTES,
  POS_APPOINTMENT_SLOT_PX,
} from './posAppointmentScheduleConfig'
import type { PosAppointmentListItem, PosScheduleStaff } from './posAppointmentTypes'

const SLOT_MINUTES = POS_APPOINTMENT_SLOT_MINUTES
const DAY_START_MIN = POS_APPOINTMENT_DAY_START_MIN
const DAY_END_MIN = POS_APPOINTMENT_DAY_END_MIN
const SLOT_PX = POS_APPOINTMENT_SLOT_PX

const truncate = (s: string, n: number) => (s.length <= n ? s : `${s.slice(0, n - 1)}…`)

type StaffColumnKey = string

const UNASSIGNED_KEY = 'unassigned'

function staffColumnKeyLegacy(row: PosAppointmentListItem): StaffColumnKey {
  if (row.staff_id != null && row.staff_id > 0) return `id:${row.staff_id}`
  return `name:${(row.staff_name ?? 'Unassigned').trim() || 'Unassigned'}`
}

function staffColumnLabelLegacy(row: PosAppointmentListItem): string {
  const name = (row.staff_name ?? '').trim()
  return name || 'Unassigned'
}

function assignLanes(
  items: Array<{ id: number; start: number; end: number }>,
): Map<number, { lane: number; laneCount: number }> {
  const sorted = [...items].sort((a, b) => a.start - b.start)
  const laneEnds: number[] = []
  const out = new Map<number, { lane: number; laneCount: number }>()

  for (const it of sorted) {
    let lane = laneEnds.findIndex((end) => it.start >= end)
    if (lane === -1) {
      lane = laneEnds.length
      laneEnds.push(it.end)
    } else {
      laneEnds[lane] = Math.max(laneEnds[lane], it.end)
    }
    out.set(it.id, { lane, laneCount: 0 })
  }

  const laneCount = Math.max(1, laneEnds.length)
  out.forEach((v, id) => {
    out.set(id, { lane: v.lane, laneCount })
  })
  return out
}

function buildDayGridInterval(
  row: PosAppointmentListItem,
): { id: number; start: number; end: number; row: PosAppointmentListItem } | null {
  const startIso = getPosAppointmentStartAt(row)
  if (!startIso) return null

  const effectiveEndIso = resolvePosAppointmentEndIso(startIso, getPosAppointmentEndAt(row))
  const rawStartMin = minutesFromPosAppointmentSchedule(startIso)
  const rawEndMin = resolvePosAppointmentDayGridEndMinutes(startIso, effectiveEndIso)
  if (rawStartMin == null || rawEndMin == null) return null

  if (rawEndMin <= DAY_START_MIN || rawStartMin >= DAY_END_MIN) return null

  const startMin = Math.max(DAY_START_MIN, rawStartMin)
  const endMin = Math.min(DAY_END_MIN, Math.max(rawEndMin, startMin + SLOT_MINUTES))
  if (endMin <= startMin) return null

  return { id: row.id, start: startMin, end: endMin, row }
}

type ColumnDef = {
  key: StaffColumnKey
  label: string
  staffId: number | null
  isOff: boolean
}

type Props = {
  dayYmd: string
  appointments: PosAppointmentListItem[]
  loading: boolean
  onBlockClick: (id: number) => void
  scheduleStaff: PosScheduleStaff[]
  staffOffTodayIds: number[]
  /** When false, holiday / leave columns are omitted from the DAY grid. */
  showHolidayStaff?: boolean
  showBranchContext?: boolean
}

export default function PosAppointmentsDayGrid({
  dayYmd,
  appointments,
  loading,
  onBlockClick,
  scheduleStaff,
  staffOffTodayIds,
  showHolidayStaff = false,
  showBranchContext = false,
}: Props) {
  const dayRows = useMemo(() => {
    return appointments.filter(
      (row) => parsePosAppointmentScheduleYmd(getPosAppointmentStartAt(row)) === dayYmd,
    )
  }, [appointments, dayYmd])

  const visibleIntervalCount = useMemo(() => {
    return dayRows.filter((row) => buildDayGridInterval(row) != null).length
  }, [dayRows])

  const staffIdsFromSchedule = useMemo(() => new Set(scheduleStaff.map((s) => s.id)), [scheduleStaff])
  const staffOffTodaySet = useMemo(() => new Set(staffOffTodayIds), [staffOffTodayIds])

  const staffColumns = useMemo((): ColumnDef[] => {
    if (scheduleStaff.length > 0) {
      const sorted = [...scheduleStaff].sort((a, b) => a.name.localeCompare(b.name))
      const needUnassigned = dayRows.some((row) => {
        const sid = row.staff_id
        return sid == null || sid <= 0 || !staffIdsFromSchedule.has(sid)
      })

      const activeCols: ColumnDef[] = []
      const holidayCols: ColumnDef[] = []
      for (const s of sorted) {
        const col: ColumnDef = {
          key: `id:${s.id}`,
          label: s.name,
          staffId: s.id,
          isOff: staffOffTodaySet.has(s.id),
        }
        if (col.isOff) holidayCols.push(col)
        else activeCols.push(col)
      }

      const cols: ColumnDef[] = showHolidayStaff
        ? [...activeCols, ...holidayCols]
        : activeCols

      if (needUnassigned) {
        cols.push({
          key: UNASSIGNED_KEY,
          label: 'Unassigned',
          staffId: null,
          isOff: false,
        })
      }
      return cols
    }

    const map = new Map<StaffColumnKey, ColumnDef>()
    dayRows.forEach((row) => {
      const k = staffColumnKeyLegacy(row)
      if (!map.has(k)) {
        map.set(k, {
          key: k,
          label: staffColumnLabelLegacy(row),
          staffId: row.staff_id && row.staff_id > 0 ? row.staff_id : null,
          isOff: false,
        })
      }
    })
    return Array.from(map.values()).sort((a, b) => a.label.localeCompare(b.label))
  }, [dayRows, scheduleStaff, showHolidayStaff, staffIdsFromSchedule, staffOffTodaySet])

  const hiddenHolidayCount = useMemo(() => {
    if (showHolidayStaff || scheduleStaff.length === 0) return 0
    let count = 0
    for (const s of scheduleStaff) {
      if (staffOffTodaySet.has(s.id)) count += 1
    }
    return count
  }, [scheduleStaff, showHolidayStaff, staffOffTodaySet])

  const rowColumnKey = useMemo(() => {
    return (row: PosAppointmentListItem): StaffColumnKey => {
      if (scheduleStaff.length > 0) {
        const sid = row.staff_id
        if (sid != null && sid > 0 && staffIdsFromSchedule.has(sid)) return `id:${sid}`
        return UNASSIGNED_KEY
      }
      return staffColumnKeyLegacy(row)
    }
  }, [scheduleStaff.length, staffIdsFromSchedule])

  const blocksByStaff = useMemo(() => {
    const byStaff = new Map<StaffColumnKey, PosAppointmentListItem[]>()
    dayRows.forEach((row) => {
      const k = rowColumnKey(row)
      const list = byStaff.get(k) ?? []
      list.push(row)
      byStaff.set(k, list)
    })
    return byStaff
  }, [dayRows, rowColumnKey])

  function findScrollParent(node: HTMLElement): HTMLElement | null {
    let parent = node.parentElement
    while (parent && parent !== document.body && parent !== document.documentElement) {
      const overflowY = window.getComputedStyle(parent).overflowY
      if ((overflowY === 'auto' || overflowY === 'scroll') && parent.scrollHeight > parent.clientHeight + 1) {
        return parent
      }
      parent = parent.parentElement
    }
    return null
  }

  const totalSlots = Math.ceil((DAY_END_MIN - DAY_START_MIN) / SLOT_MINUTES)
  const gridHeight = totalSlots * SLOT_PX
  const scrollRef = useRef<HTMLDivElement>(null)
  const autoScrolledDayRef = useRef<string | null>(null)

  useLayoutEffect(() => {
    const el = scrollRef.current
    if (!el || loading) return
    // Only position the grid once (first time the day view shows). Prev/Next day keeps the user's
    // current scroll position instead of jumping down/up on every tap.
    if (autoScrolledDayRef.current !== null) return

    autoScrolledDayRef.current = dayYmd

    const now = new Date()
    const todayYmd = parsePosAppointmentScheduleYmd(now.toISOString())
    let targetMin = DAY_START_MIN
    if (todayYmd === dayYmd) {
      const nowMin = minutesFromPosAppointmentSchedule(now.toISOString())
      if (nowMin != null && nowMin > DAY_START_MIN && nowMin < DAY_END_MIN) {
        targetMin = Math.max(DAY_START_MIN, nowMin - SLOT_MINUTES * 2)
      }
    }

    const targetTop = ((targetMin - DAY_START_MIN) / SLOT_MINUTES) * SLOT_PX

    // Scroll the real scroll container (CRM main), never `window`: calling window.scrollTo on every
    // day change while the document itself is not the scrollport shifts the iOS visual viewport and
    // leaves the fixed header / Menu button visually in place but not tappable.
    const scroller = findScrollParent(el)
    const headerOffset = 80
    if (scroller) {
      const scrollerTop = scroller.getBoundingClientRect().top
      const gridTop = el.getBoundingClientRect().top - scrollerTop + scroller.scrollTop
      const nextTop = Math.max(0, gridTop + targetTop - headerOffset)
      if (Math.abs(scroller.scrollTop - nextTop) > 1) scroller.scrollTop = nextTop
      return
    }
    const root = document.scrollingElement
    if (root && root.scrollHeight > root.clientHeight + 1) {
      const gridTop = el.getBoundingClientRect().top + root.scrollTop
      root.scrollTop = Math.max(0, gridTop + targetTop - headerOffset)
    }
  }, [dayYmd, loading])

  if (loading) {
    return (
      <div
        role="status"
        aria-live="polite"
        // Keep roughly the full grid height while loading so the page does not collapse and
        // clamp the scroll position (that caused the "jump down then back up" on Next day).
        style={{ minHeight: Math.max(280, gridHeight + 44) }}
        className="flex flex-col items-center justify-center gap-3 rounded-lg border border-dashed border-slate-200 bg-slate-50 px-4 py-10"
      >
        <div className="flex items-center gap-1.5" aria-hidden>
          <span className="crm-loading-dot h-2 w-2 rounded-full bg-slate-400" style={{ animationDelay: '0ms' }} />
          <span className="crm-loading-dot h-2 w-2 rounded-full bg-slate-400" style={{ animationDelay: '160ms' }} />
          <span className="crm-loading-dot h-2 w-2 rounded-full bg-slate-400" style={{ animationDelay: '320ms' }} />
        </div>
        <p className="text-sm font-medium text-slate-500">Loading schedule…</p>
      </div>
    )
  }

  if (scheduleStaff.length === 0 && staffColumns.length === 0) {
    return (
      <div className="pos-appt-appear rounded-lg border border-dashed border-slate-200 bg-slate-50 p-8 text-center text-sm text-slate-500">
        No appointments for this date. Adjust filters or pick another day.
      </div>
    )
  }

  const HEADER_H = 44

  return (
    <div className="pos-appt-day-grid-root pos-appt-appear flex min-h-[280px] flex-col overflow-visible">
      {hiddenHolidayCount > 0 ? (
        <p className="mb-2 shrink-0 text-[11px] text-slate-500">
          {hiddenHolidayCount} staff on leave hidden · turn on <span className="font-semibold">Show leave</span> above to view them on the right.
        </p>
      ) : null}
      <div
        ref={scrollRef}
        className="pos-appt-day-grid-scroll rounded-lg border border-slate-200 bg-white shadow-sm [scrollbar-gutter:stable]"
      >
        <div className="min-w-max">
          <div className="flex min-w-full shrink-0 border-b border-slate-200 bg-slate-100">
            <div
              className="sticky left-0 z-[2] w-14 shrink-0 border-r border-slate-200 bg-slate-100"
              style={{ minHeight: HEADER_H }}
            />
            {staffColumns.map((col) => (
              <div
                key={`h-${col.key}`}
                className={`flex min-w-[132px] max-w-[200px] flex-1 flex-col items-center justify-center border-l px-1 py-1.5 text-center ${
                  col.isOff
                    ? 'border-red-300 bg-red-100 text-red-950'
                    : 'border-slate-200 bg-slate-100 text-slate-800'
                }`}
                style={{ minHeight: HEADER_H }}
              >
                <span className="text-[11px] font-bold leading-tight">{truncate(col.label, 24)}</span>
                {col.isOff ? <span className="mt-0.5 text-[9px] font-bold uppercase tracking-wide text-red-800">Off / Leave</span> : null}
              </div>
            ))}
          </div>

          <div className="inline-flex min-w-full">
            <div
              className="sticky left-0 z-[1] w-14 shrink-0 border-r border-slate-200 bg-slate-50"
              style={{ height: gridHeight }}
            >
              {Array.from({ length: totalSlots }, (_, i) => {
                const slotStart = DAY_START_MIN + i * SLOT_MINUTES
                const slotEnd = slotStart + SLOT_MINUTES
                const showLabel = slotStart % 60 === 0 || slotEnd === DAY_END_MIN
                const label = showLabel
                  ? new Date(2000, 0, 1, Math.floor((slotEnd === DAY_END_MIN ? DAY_END_MIN : slotStart) / 60) % 24, (slotEnd === DAY_END_MIN ? 0 : slotStart) % 60, 0).toLocaleTimeString('en-GB', {
                      hour: 'numeric',
                      minute: '2-digit',
                      hour12: true,
                    })
                  : ''
                return (
                  <div
                    key={slotStart}
                    className="border-b border-slate-100 text-[10px] leading-none text-slate-500"
                    style={{ height: SLOT_PX, paddingTop: 2, paddingLeft: 4 }}
                  >
                    {label}
                  </div>
                )
              })}
            </div>

            {staffColumns.map((col) => {
              const rows = blocksByStaff.get(col.key) ?? []
              const intervals = rows
                .map((row) => buildDayGridInterval(row))
                .filter((x): x is NonNullable<typeof x> => x != null)

              const laneMeta = assignLanes(intervals.map((x) => ({ id: x.id, start: x.start, end: x.end })))
              const laneCountFor = (id: number) => laneMeta.get(id)?.laneCount ?? 1
              const laneFor = (id: number) => laneMeta.get(id)?.lane ?? 0

              const colBg = col.isOff ? 'bg-red-50/70' : 'bg-white'

              return (
                <div
                  key={col.key}
                  className={`relative min-w-[132px] max-w-[200px] flex-1 border-l ${col.isOff ? 'border-red-200' : 'border-slate-200'} ${colBg}`}
                  style={{ height: gridHeight }}
                >
                  {Array.from({ length: totalSlots }, (_, i) => (
                    <div
                      key={i}
                      className={`border-b ${col.isOff ? 'border-red-100/80' : 'border-slate-100'}`}
                      style={{ height: SLOT_PX }}
                    />
                  ))}
                  {intervals.map(({ id, start, end, row }) => {
                    const top = ((start - DAY_START_MIN) / SLOT_MINUTES) * SLOT_PX
                    const height = Math.max(((end - start) / SLOT_MINUTES) * SLOT_PX, SLOT_PX * 0.75)
                    const lc = laneCountFor(id)
                    const lane = laneFor(id)
                    const widthPct = 100 / lc
                    const leftPct = lane * widthPct
                    const svc = (row.service_names ?? [])[0] ?? ''
                    const startLabel = formatPosScheduleTimeLabel(getPosAppointmentStartAt(row))
                    const branchLabel = branchDisplayCode(row.store_location) || row.store_location?.name || 'Unassigned'
                    const title = `${startLabel} · ${row.customer_name} · ${svc}${showBranchContext ? ` · ${branchLabel}` : ''}`
                    const tone = posAppointmentVisualToneFromRow(row)

                    return (
                      <button
                        key={id}
                        type="button"
                        title={title}
                        onClick={() => onBlockClick(id)}
                        className={posAppointmentDayBlockClass(tone)}
                        style={{
                          top,
                          height,
                          left: `calc(${leftPct}% + 1px)`,
                          width: `calc(${widthPct}% - 2px)`,
                        }}
                      >
                        <span className="block truncate font-bold">{startLabel}</span>
                        <span className={posAppointmentDayBlockSubtextClass(tone)}>
                          {truncate(row.customer_name, 14)} · {truncate(svc, 18)}
                        </span>
                        {showBranchContext ? (
                          <span className="mt-0.5 inline-flex max-w-full self-start truncate rounded bg-white/85 px-1 py-0.5 text-[9px] font-bold uppercase tracking-wide text-slate-800 ring-1 ring-slate-900/15">
                            {branchLabel}
                          </span>
                        ) : null}
                      </button>
                    )
                  })}
                </div>
              )
            })}
          </div>
        </div>
      </div>
      {dayRows.length === 0 ? (
        <p className="mt-2 text-center text-xs text-slate-500">No bookings on this date.</p>
      ) : visibleIntervalCount === 0 ? (
        <p className="mt-2 text-center text-xs text-slate-500">
          Bookings before 9 am are not shown on the day schedule. Check MONTH view for earlier times.
        </p>
      ) : null}
    </div>
  )
}
