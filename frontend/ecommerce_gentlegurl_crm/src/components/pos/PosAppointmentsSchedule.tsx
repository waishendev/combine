'use client'

import { useMemo, useState, type ReactNode } from 'react'

import { branchDisplayCode } from '@/lib/branchDisplay'
import { formatPosScheduleTimeLabel, parsePosAppointmentScheduleYmd, posAppointmentMonthPreviewChipClass, posAppointmentVisualToneFromRow, type PosAppointmentScheduleScope } from './posAppointmentHelpers'
import { formatPosAppointmentScheduleRangeLabel } from './posAppointmentScheduleConfig'
import type { PosAppointmentListItem, PosScheduleStaff } from './posAppointmentTypes'
import PosAppointmentsDayGrid from './PosAppointmentsDayGrid'

export type { PosScheduleStaff }

export type PosAppointmentRow = PosAppointmentListItem

export type PosApptViewMode = 'month' | 'day'

export type { PosAppointmentScheduleScope } from './posAppointmentHelpers'

const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as const

const formatYmd = (d: Date) =>
  `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

const truncate = (s: string, n: number) => (s.length <= n ? s : `${s.slice(0, n - 1)}…`)

type Props = {
  viewMode: PosApptViewMode
  onViewModeChange: (mode: PosApptViewMode) => void
  calendarMonth: Date
  onCalendarMonthChange: (d: Date) => void
  dayDate: string
  onDayDateChange: (ymd: string) => void
  onMonthDayNavigateToDay: (ymd: string) => void
  appointments: PosAppointmentRow[]
  appointmentsLoading: boolean
  scheduleScope: PosAppointmentScheduleScope
  onScheduleScopeChange: (scope: PosAppointmentScheduleScope) => void
  onOpenAppointment: (id: number) => void
  /** All active staff columns for DAY grid (not only those with bookings). */
  scheduleStaff?: PosScheduleStaff[]
  /** Staff IDs on approved leave for the selected day (DAY view). */
  staffOffTodayIds?: number[]
  showBranchContext?: boolean
  filterSlot: ReactNode
}

export default function PosAppointmentsSchedule({
  viewMode,
  onViewModeChange,
  calendarMonth,
  onCalendarMonthChange,
  dayDate,
  onDayDateChange,
  onMonthDayNavigateToDay,
  appointments,
  appointmentsLoading,
  scheduleScope,
  onScheduleScopeChange,
  onOpenAppointment,
  scheduleStaff = [],
  staffOffTodayIds = [],
  showBranchContext = false,
  filterSlot,
}: Props) {
  /** DAY view only: leave/holiday columns stay closed by default for a clearer schedule. */
  const [showHolidayStaff, setShowHolidayStaff] = useState(false)
  const holidayStaffCount = useMemo(() => {
    if (staffOffTodayIds.length === 0 || scheduleStaff.length === 0) return 0
    const off = new Set(staffOffTodayIds)
    let count = 0
    for (const staff of scheduleStaff) {
      if (off.has(staff.id)) count += 1
    }
    return count
  }, [scheduleStaff, staffOffTodayIds])

  const calendarCells = useMemo(() => {
    const start = new Date(calendarMonth.getFullYear(), calendarMonth.getMonth(), 1)
    const end = new Date(calendarMonth.getFullYear(), calendarMonth.getMonth() + 1, 0)
    const firstDayOfWeek = start.getDay()
    const cells: Array<{ date: Date | null }> = []
    for (let i = 0; i < firstDayOfWeek; i += 1) cells.push({ date: null })
    for (let d = 1; d <= end.getDate(); d += 1) {
      cells.push({ date: new Date(calendarMonth.getFullYear(), calendarMonth.getMonth(), d) })
    }
    while (cells.length % 7 !== 0) cells.push({ date: null })
    return cells
  }, [calendarMonth])

  const byYmd = useMemo(() => {
    const map = new Map<string, PosAppointmentRow[]>()
    appointments.forEach((row) => {
      const key = parsePosAppointmentScheduleYmd(row.appointment_start_at ?? null)
      if (!key) return
      const list = map.get(key) ?? []
      list.push(row)
      map.set(key, list)
    })
    map.forEach((list, key) => {
      list.sort((a, b) => {
        const ta = a.appointment_start_at ? new Date(a.appointment_start_at).getTime() : 0
        const tb = b.appointment_start_at ? new Date(b.appointment_start_at).getTime() : 0
        return ta - tb
      })
      map.set(key, list)
    })
    return map
  }, [appointments])

  const shiftDay = (ymd: string, delta: number) => {
    const [y, m, d] = ymd.split('-').map(Number)
    const next = new Date(y, m - 1, d + delta)
    return formatYmd(next)
  }

  const previewLinesForYmd = (ymd: string) => {
    const list = byYmd.get(ymd) ?? []
    const lines = list.slice(0, 3).map((row) => {
      const t = formatPosScheduleTimeLabel(row.appointment_start_at)
      const who = truncate(row.customer_name.trim() || '—', 10)
      return {
        text: `${t} · ${who}${showBranchContext ? ` · ${branchDisplayCode(row.store_location) || row.store_location?.name || 'Unassigned'}` : ''}`,
        tone: posAppointmentVisualToneFromRow(row),
      }
    })
    const more = list.length > 3 ? list.length - 3 : 0
    return { lines, more }
  }

  const totalAppointments = useMemo(() => {
    if (viewMode === 'month') {
      const year = calendarMonth.getFullYear()
      const month = calendarMonth.getMonth() + 1
      return appointments.filter((row) => {
        const ymd = parsePosAppointmentScheduleYmd(row.appointment_start_at ?? null)
        if (!ymd) return false
        const [y, m] = ymd.split('-').map(Number)
        return y === year && m === month
      }).length
    }

    return appointments.filter(
      (row) => parsePosAppointmentScheduleYmd(row.appointment_start_at ?? null) === dayDate,
    ).length
  }, [appointments, calendarMonth, dayDate, viewMode])

  const totalAppointmentsLabel = useMemo(() => {
    if (viewMode === 'month') {
      return 'Total Appointment for this month'
    }
    const isToday = dayDate === formatYmd(new Date())
    return isToday ? 'Total Appointment for today' : `Total Appointment for ${dayDate}`
  }, [dayDate, viewMode])

  return (
    <div className="pos-appt-schedule flex min-h-0 flex-col gap-3 overflow-visible">
      <div
        role="status"
        aria-live="polite"
        className="pointer-events-none shrink-0 select-none border-l-4 border-blue-600 bg-slate-100 px-4 py-2.5"
      >
        <p className="text-base leading-snug text-slate-700 sm:text-lg">
          <span className="font-semibold text-slate-900">{totalAppointmentsLabel}</span>
          <span className="mx-2 text-slate-400" aria-hidden>
            —
          </span>
          {appointmentsLoading ? (
            <span className="font-medium text-slate-500">…</span>
          ) : (
            <span className="text-xl font-extrabold tabular-nums text-blue-800 sm:text-2xl">{totalAppointments}</span>
          )}
        </p>
      </div>

      <div className="shrink-0">{filterSlot}</div>

      <div className="pos-appt-schedule-toolbar flex shrink-0 flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 p-1">
        <div className="inline-flex rounded-md border border-slate-200 bg-white p-0.5">
          <button
            type="button"
            onClick={() => onViewModeChange('month')}
            className={`rounded px-3 py-1.5 text-xs font-semibold transition ${
              viewMode === 'month' ? 'bg-blue-600 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900'
            }`}
          >
            MONTH
          </button>
          <button
            type="button"
            onClick={() => onViewModeChange('day')}
            className={`rounded px-3 py-1.5 text-xs font-semibold transition ${
              viewMode === 'day' ? 'bg-blue-600 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900'
            }`}
          >
            DAY
          </button>
        </div>

        <div className="inline-flex rounded-md border border-slate-200 bg-white p-0.5">
          <button
            type="button"
            onClick={() => onScheduleScopeChange('active')}
            className={`rounded px-3 py-1.5 text-xs font-semibold transition ${
              scheduleScope === 'active' ? 'bg-slate-800 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900'
            }`}
            title="Hide completed·paid — keeps the schedule clear for open slots"
          >
            Active
          </button>
          <button
            type="button"
            onClick={() => onScheduleScopeChange('all')}
            className={`rounded px-3 py-1.5 text-xs font-semibold transition ${
              scheduleScope === 'all' ? 'bg-slate-800 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900'
            }`}
            title="Show all bookings including completed·paid"
          >
            All
          </button>
        </div>

        {viewMode === 'day' ? (
          <label
            className={`inline-flex cursor-pointer items-center gap-2 rounded-md border px-3 py-1.5 text-xs font-semibold transition ${
              showHolidayStaff
                ? 'border-red-300 bg-red-50 text-red-800'
                : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'
            }`}
            title="When on, staff on approved leave appear on the far right of the day grid"
          >
            <input
              type="checkbox"
              className="h-3.5 w-3.5 rounded border-slate-300 text-red-600 focus:ring-red-500"
              checked={showHolidayStaff}
              onChange={(event) => setShowHolidayStaff(event.target.checked)}
            />
            Show leave
            {holidayStaffCount > 0 ? (
              <span className={`rounded-full px-1.5 py-0.5 text-[10px] font-bold tabular-nums ${
                showHolidayStaff ? 'bg-red-200 text-red-900' : 'bg-slate-200 text-slate-700'
              }`}>
                {holidayStaffCount}
              </span>
            ) : null}
          </label>
        ) : null}

        {viewMode === 'month' ? (
          <div className="ml-auto flex items-center gap-2">
            <button
              type="button"
              className="rounded border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100"
              onClick={() =>
                onCalendarMonthChange(new Date(calendarMonth.getFullYear(), calendarMonth.getMonth() - 1, 1))
              }
            >
              Prev
            </button>
            <div className="min-w-[10rem] text-center text-sm font-semibold text-slate-800">
              {calendarMonth.toLocaleString('en-US', { month: 'long', year: 'numeric' })}
            </div>
            <button
              type="button"
              className="rounded border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100"
              onClick={() =>
                onCalendarMonthChange(new Date(calendarMonth.getFullYear(), calendarMonth.getMonth() + 1, 1))
              }
            >
              Next
            </button>
          </div>
        ) : (
          <div className="ml-auto flex flex-wrap items-center gap-2">
            <button
              type="button"
              className="touch-manipulation select-none rounded border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100"
              onClick={() => onDayDateChange(shiftDay(dayDate, -1))}
            >
              Prev day
            </button>
            <input
              type="date"
              value={dayDate}
              onChange={(e) => {
                if (e.target.value) onDayDateChange(e.target.value)
              }}
              className="touch-manipulation rounded border border-slate-300 bg-white px-2 py-1.5 text-sm text-slate-800"
            />
            <button
              type="button"
              className="touch-manipulation select-none rounded border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100"
              onClick={() => onDayDateChange(shiftDay(dayDate, 1))}
            >
              Next day
            </button>
          </div>
        )}
      </div>

      <div
        className="pos-appt-legend flex shrink-0 flex-wrap items-center gap-x-3 gap-y-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-[11px] text-slate-600 shadow-sm"
        role="note"
      >
        <span className="font-semibold text-slate-700">Key</span>
        <span className="inline-flex items-center gap-1.5">
          <span className="h-3 w-5 shrink-0 rounded border-2 border-violet-900 bg-violet-600" aria-hidden />
          Hold
        </span>
        <span className="inline-flex items-center gap-1.5">
          <span className="h-3 w-5 shrink-0 rounded border-2 border-indigo-900 bg-indigo-600" aria-hidden />
          Confirmed
        </span>
        <span className="inline-flex items-center gap-1.5">
          <span className="h-3 w-5 shrink-0 rounded border-2 border-amber-900 bg-amber-600" aria-hidden />
          Completed · unpaid
        </span>
        {scheduleScope === 'all' ? (
          <>
            <span className="inline-flex items-center gap-1.5">
              <span className="h-3 w-5 shrink-0 rounded border-2 border-emerald-900 bg-emerald-600" aria-hidden />
              Completed · paid
            </span>
            <span className="inline-flex items-center gap-1.5">
              <span className="h-3 w-5 shrink-0 rounded border-2 border-rose-900 bg-rose-600" aria-hidden />
              Cancelled
            </span>
            <span className="inline-flex items-center gap-1.5">
              <span className="h-3 w-5 shrink-0 rounded border-2 border-fuchsia-900 bg-fuchsia-600" aria-hidden />
              Notified Cancellation
            </span>
            <span className="inline-flex items-center gap-1.5">
              <span className="h-3 w-5 shrink-0 rounded border-2 border-orange-900 bg-orange-600" aria-hidden />
              Late Cancellation
            </span>
            <span className="inline-flex items-center gap-1.5">
              <span className="h-3 w-5 shrink-0 rounded border-2 border-slate-900 bg-slate-600" aria-hidden />
              No Show
            </span>
            <span className="inline-flex items-center gap-1.5">
              <span className="h-3 w-5 shrink-0 rounded border-2 border-zinc-900 bg-zinc-500" aria-hidden />
              Expired
            </span>
            <span className="inline-flex items-center gap-1.5">
              <span className="h-3 w-5 shrink-0 rounded border-2 border-neutral-950 bg-neutral-700" aria-hidden />
              Voided
            </span>
          </>
        ) : (
          <span className="text-slate-400">Completed · paid hidden in Active view</span>
        )}
      </div>

      {viewMode === 'month' ? (
        <div className="pos-appt-month-scroll min-h-0 flex-1 rounded-lg border border-slate-200 bg-white p-2 shadow-sm sm:p-3">
          <p className="mb-2 shrink-0 text-xs text-slate-500">
            Tap a date for the <span className="font-semibold text-slate-700">day schedule</span>. Times in your local timezone.
          </p>
          {appointmentsLoading ? (
            <div
              role="status"
              aria-live="polite"
              className="flex min-h-[20rem] flex-col items-center justify-center gap-3 rounded-md border border-dashed border-slate-200 bg-slate-50 px-4 py-10"
            >
              <div className="flex items-center gap-1.5" aria-hidden>
                <span className="crm-loading-dot h-2 w-2 rounded-full bg-slate-400" style={{ animationDelay: '0ms' }} />
                <span className="crm-loading-dot h-2 w-2 rounded-full bg-slate-400" style={{ animationDelay: '160ms' }} />
                <span className="crm-loading-dot h-2 w-2 rounded-full bg-slate-400" style={{ animationDelay: '320ms' }} />
              </div>
              <p className="text-sm font-medium text-slate-500">Loading schedule…</p>
            </div>
          ) : (
            <div className="pos-appt-appear">
              <div className="mb-1 grid shrink-0 grid-cols-7 gap-1 text-[11px] font-semibold text-slate-500">
                {WEEKDAYS.map((d) => (
                  <div key={d} className="px-1 py-1 text-center">
                    {d}
                  </div>
                ))}
              </div>
              <div className="pos-appt-month-grid grid grid-cols-7 gap-1">
                {calendarCells.map((cell, idx) => {
                  if (!cell.date) return <div key={`empty-${idx}`} className="min-h-[7.5rem] rounded border border-transparent" />

                  const key = formatYmd(cell.date)
                  const { lines, more } = previewLinesForYmd(key)
                  const isToday = key === formatYmd(new Date())

                  const hasBookings = lines.length > 0 || more > 0

                  return (
                    <button
                      key={key}
                      type="button"
                      onClick={() => onMonthDayNavigateToDay(key)}
                      className={`flex min-h-[7.5rem] flex-col rounded border p-1.5 text-left transition hover:border-indigo-500 hover:bg-indigo-50/90 ${
                        hasBookings
                          ? 'border-indigo-400 bg-indigo-50/70 shadow-sm ring-1 ring-indigo-200/80'
                          : 'border-slate-200 bg-white hover:border-blue-400 hover:bg-blue-50/80'
                      }`}
                    >
                      <span className={`text-xs font-bold ${isToday ? 'text-blue-700' : 'text-slate-800'}`}>
                        {cell.date.getDate()}
                      </span>
                      <div className="mt-0.5 flex min-h-0 flex-1 flex-col gap-0.5 overflow-hidden sm:mt-1">
                        {lines.length === 0 ? (
                          <span className="text-[10px] text-slate-400">—</span>
                        ) : (
                          lines.map((entry, i) => (
                            <span
                              key={i}
                              className={posAppointmentMonthPreviewChipClass(entry.tone)}
                              title={entry.text}
                            >
                              {entry.text}
                            </span>
                          ))
                        )}
                        {more > 0 ? (
                          <span className="mt-auto text-[9px] font-medium text-slate-500">+{more} more</span>
                        ) : null}
                      </div>
                    </button>
                  )
                })}
              </div>
            </div>
          )}
        </div>
      ) : null}

      {viewMode === 'day' ? (
        <div className="pos-appt-day-host min-h-0">
          <p className="pos-appt-day-hint mb-2 shrink-0 text-[11px] text-slate-500">
            {formatPosAppointmentScheduleRangeLabel()} · 15-minute slots · tap a block to open settlement.
          </p>
          <PosAppointmentsDayGrid
            dayYmd={dayDate}
            appointments={appointments}
            loading={appointmentsLoading}
            onBlockClick={onOpenAppointment}
            scheduleStaff={scheduleStaff}
            staffOffTodayIds={staffOffTodayIds}
            showHolidayStaff={showHolidayStaff}
            showBranchContext={showBranchContext}
          />
        </div>
      ) : (
        <p className="text-xs text-slate-400"></p>
      )}
    </div>
  )
}
