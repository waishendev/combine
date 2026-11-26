'use client'

import { useEffect, useMemo, useState } from 'react'

import CrmFilterModalShell from '@/components/CrmFilterModalShell'
import { formatDateTime12Hour } from '@/lib/formatDateTime'
import { useBranch } from '@/contexts/BranchContext'

import TableEmptyState from '../TableEmptyState'
import PaginationControls from '../PaginationControls'

type ActionType = 'created' | 'approved' | 'rejected' | 'cancelled' | 'adjusted' | 'updated'

type LeaveLogRow = {
  id: number
  created_at: string
  staff_id: number
  store_location_id?: number | null
  leave_request_id: number | null
  action_type: ActionType
  remark: string | null
  before_value: unknown
  after_value: unknown
  staff?: { id: number; name: string }
  creator?: { id: number; name: string }
  store_location?: { id: number; name: string } | null
  leave_request?: {
    id?: number
    store_location_id: number | null
    leave_type?: string | null
    day_type?: string | null
    start_date?: string | null
    end_date?: string | null
    days?: number | null
    reason?: string | null
    status?: string | null
    store_location?: { id: number; name: string } | null
  } | null
}

type StaffOption = { staff_id: number; staff_name: string }

type PaginationMeta = {
  current_page: number
  last_page: number
  per_page: number
  total: number
}

const ACTION_LABEL: Record<ActionType, string> = {
  created: 'Created',
  approved: 'Approved',
  rejected: 'Rejected',
  cancelled: 'Cancelled',
  adjusted: 'Adjusted',
  updated: 'Updated',
}

const ACTION_BADGE: Record<ActionType, string> = {
  created: 'bg-blue-100 text-blue-700',
  approved: 'bg-emerald-100 text-emerald-700',
  rejected: 'bg-rose-100 text-rose-700',
  cancelled: 'bg-amber-100 text-amber-700',
  adjusted: 'bg-violet-100 text-violet-700',
  updated: 'bg-indigo-100 text-indigo-700',
}

const LEAVE_TYPE_LABEL: Record<string, string> = {
  annual: 'Annual Leave',
  mc: 'Medical Leave (MC)',
  emergency: 'Emergency Leave',
  unpaid: 'Unpaid Leave',
  off_day: 'Off Day',
}

const STATUS_LABEL: Record<string, string> = {
  pending: 'Pending',
  approved: 'Approved',
  rejected: 'Rejected',
  cancelled: 'Cancelled',
}

const REQUEST_KIND_LABEL: Record<string, string> = {
  new: 'New Request',
  date_change: 'Date Change',
}

const DAY_TYPE_LABEL: Record<string, string> = {
  full_day: 'Full Day',
  half_day_am: 'Half Day (AM)',
  half_day_pm: 'Half Day (PM)',
}

const FIELD_LABEL: Record<string, string> = {
  leave_type: 'Leave Type',
  request_kind: 'Request Kind',
  status: 'Status',
  start_date: 'Start Date',
  end_date: 'End Date',
  original_start_date: 'Original Start Date',
  original_end_date: 'Original End Date',
  reason: 'Reason',
  change_reason: 'Change Reason',
  date_change_pending: 'Date Change Pending',
  total_days: 'Total Days',
  day_type: 'Day Type',
  entitled_days: 'Entitled Days',
  admin_remark: 'Admin Remark',
  store_location_id: 'Branch ID',
  approved_timeoff_id: 'Time Off ID',
  source_leave_request_id: 'Source Leave Request',
  reviewed_by_user_id: 'Reviewed By (User ID)',
  scope: 'Scope',
  target_month: 'Target Month',
  target_year: 'Target Year',
  days_of_week: 'Days of Week',
  weekday_labels: 'Weekdays',
  created_count: 'Created Count',
  skipped_count: 'Skipped Count',
  created_dates: 'Created Dates',
  skipped_dates: 'Skipped Dates',
  created_ids: 'Created IDs',
  cancelled_ids: 'Cancelled IDs',
  reverted_at: 'Reverted At',
}

const FIELD_ORDER = [
  'leave_type',
  'request_kind',
  'status',
  'day_type',
  'start_date',
  'end_date',
  'original_start_date',
  'original_end_date',
  'total_days',
  'entitled_days',
  'reason',
  'change_reason',
  'admin_remark',
  'date_change_pending',
  'store_location_id',
  'scope',
  'target_month',
  'target_year',
  'weekday_labels',
  'days_of_week',
  'created_count',
  'skipped_count',
  'created_dates',
  'skipped_dates',
  'created_ids',
  'cancelled_ids',
  'reverted_at',
  'approved_timeoff_id',
  'source_leave_request_id',
  'reviewed_by_user_id',
]

/** Friendly change rows for everyone (hide internal IDs / infra-only noise). */
const PUBLIC_CHANGE_FIELDS = new Set([
  'leave_type',
  'request_kind',
  'status',
  'day_type',
  'start_date',
  'end_date',
  'original_start_date',
  'original_end_date',
  'total_days',
  'entitled_days',
  'reason',
  'change_reason',
  'admin_remark',
  'date_change_pending',
])

const readNumberField = (value: unknown, key: string): number | null => {
  if (!value || typeof value !== 'object') return null
  const v = (value as Record<string, unknown>)[key]
  const n = typeof v === 'number' ? v : Number(v)
  return Number.isFinite(n) ? n : null
}

const asRecord = (value: unknown): Record<string, unknown> | null => {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return null
  return value as Record<string, unknown>
}

const humanizeKey = (key: string): string =>
  FIELD_LABEL[key] ?? key.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())

const formatDateValue = (value: string): string => {
  const trimmed = value.trim()
  const datePart = trimmed.slice(0, 10)
  if (!/^\d{4}-\d{2}-\d{2}$/.test(datePart)) {
    // Still try YYYY-MM-DD prefix from datetime strings.
    if (!/^\d{4}-\d{2}-\d{2}/.test(datePart)) return trimmed
  }
  const [year, month, day] = datePart.split('-').map(Number)
  if (!year || !month || !day) return datePart
  const date = new Date(year, month - 1, day)
  if (Number.isNaN(date.getTime())) return datePart

  return new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
  }).format(date)
}

const formatLeaveLogFieldValue = (key: string, value: unknown): string => {
  if (value === null || value === undefined || value === '') return '—'

  if (typeof value === 'boolean') return value ? 'Yes' : 'No'

  if (Array.isArray(value)) {
    if (value.length === 0) return '—'
    if (key === 'weekday_labels' || key === 'created_dates' || key === 'skipped_dates') {
      return value.map((item) => String(item)).join(', ')
    }
    return value.map((item) => String(item)).join(', ')
  }

  if (typeof value === 'number') {
    if (key === 'total_days' || key === 'entitled_days') {
      return Number.isInteger(value) ? String(value) : value.toFixed(1)
    }
    return String(value)
  }

  if (typeof value === 'string') {
    if (key === 'leave_type') return LEAVE_TYPE_LABEL[value] ?? value
    if (key === 'status') return STATUS_LABEL[value] ?? value
    if (key === 'request_kind') return REQUEST_KIND_LABEL[value] ?? value
    if (key === 'day_type') return DAY_TYPE_LABEL[value] ?? value
    if (key === 'scope') return value === 'month' ? 'Month' : value === 'year' ? 'Year' : value
    if (key.endsWith('_date') || key.endsWith('_at')) return formatDateValue(value)
    return value
  }

  try {
    return JSON.stringify(value)
  } catch {
    return String(value)
  }
}

const orderedKeys = (record: Record<string, unknown>): string[] => {
  const keys = Object.keys(record)
  const ranked = FIELD_ORDER.filter((key) => keys.includes(key))
  const rest = keys.filter((key) => !FIELD_ORDER.includes(key)).sort()
  return [...ranked, ...rest]
}

const valuesEqual = (a: unknown, b: unknown): boolean => {
  if (Object.is(a, b)) return true
  try {
    return JSON.stringify(a) === JSON.stringify(b)
  } catch {
    return false
  }
}

type LeaveLogChangeRow = {
  key: string
  label: string
  before: string
  after: string
  changed: boolean
}

const buildLeaveLogChangeRows = (before: unknown, after: unknown): LeaveLogChangeRow[] => {
  const beforeRecord = asRecord(before)
  const afterRecord = asRecord(after)
  if (!beforeRecord && !afterRecord) return []

  const keys = orderedKeys({ ...(beforeRecord ?? {}), ...(afterRecord ?? {}) })
  return keys.map((key) => {
    const beforeRaw = beforeRecord ? beforeRecord[key] : undefined
    const afterRaw = afterRecord ? afterRecord[key] : undefined
    return {
      key,
      label: humanizeKey(key),
      before: beforeRecord ? formatLeaveLogFieldValue(key, beforeRaw) : '—',
      after: afterRecord ? formatLeaveLogFieldValue(key, afterRaw) : '—',
      changed: !valuesEqual(beforeRaw, afterRaw),
    }
  })
}

const LeaveLogValueTable = ({
  title,
  value,
  emptyLabel = 'No data',
}: {
  title: string
  value: unknown
  emptyLabel?: string
}) => {
  const record = asRecord(value)
  const rows = record ? orderedKeys(record).map((key) => ({
    key,
    label: humanizeKey(key),
    display: formatLeaveLogFieldValue(key, record[key]),
  })) : []

  return (
    <section className="rounded border border-gray-200">
      <div className="border-b border-gray-200 bg-gray-50 px-4 py-3">
        <p className="text-sm font-semibold text-gray-900">{title}</p>
      </div>
      <div className="px-4 py-3">
        {rows.length === 0 ? (
          <p className="text-sm text-slate-500">{emptyLabel}</p>
        ) : (
          <dl className="divide-y divide-slate-100">
            {rows.map((row) => (
              <div key={row.key} className="grid grid-cols-1 gap-1 py-2 sm:grid-cols-[10rem_1fr] sm:gap-3">
                <dt className="text-xs font-medium text-slate-500">{row.label}</dt>
                <dd className="text-sm text-slate-800 break-words">{row.display}</dd>
              </div>
            ))}
          </dl>
        )}
      </div>
    </section>
  )
}

const RAW_LOGS_PERMISSION = 'booking.leave.logs.raw'

const branchNameForLog = (row: LeaveLogRow): string =>
  row.store_location?.name
  ?? row.leave_request?.store_location?.name
  ?? ((row.store_location_id ?? row.leave_request?.store_location_id) ? 'Unknown Branch' : 'Unassigned')

const getAdjustedLabelAndBadge = (row: LeaveLogRow): { label: string; badge: string } => {
  if (row.action_type !== 'adjusted') {
    return { label: ACTION_LABEL[row.action_type], badge: ACTION_BADGE[row.action_type] }
  }

  // Try to infer direction from before/after entitled days
  const beforeEntitled = readNumberField(row.before_value, 'entitled_days')
  const afterEntitled = readNumberField(row.after_value, 'entitled_days')
  if (beforeEntitled != null && afterEntitled != null) {
    const delta = afterEntitled - beforeEntitled
    if (delta > 0) return { label: 'Add', badge: 'bg-emerald-100 text-emerald-700' }
    if (delta < 0) return { label: 'Reduce', badge: 'bg-rose-100 text-rose-700' }
  }

  return { label: 'Adjust', badge: ACTION_BADGE.adjusted }
}

const leaveRequestFallbackField = (row: LeaveLogRow, key: string): unknown => {
  const leave = row.leave_request
  if (!leave) return undefined
  switch (key) {
    case 'leave_type':
      return leave.leave_type
    case 'day_type':
      return leave.day_type
    case 'start_date':
      return leave.start_date
    case 'end_date':
      return leave.end_date
    case 'total_days':
      return leave.days
    case 'reason':
      return leave.reason
    case 'status':
      return leave.status
    default:
      return undefined
  }
}

const readMergedField = (row: LeaveLogRow, key: string): unknown => {
  const after = asRecord(row.after_value)
  const before = asRecord(row.before_value)
  const afterValue = after?.[key]
  if (afterValue !== null && afterValue !== undefined && afterValue !== '') return afterValue
  const beforeValue = before?.[key]
  if (beforeValue !== null && beforeValue !== undefined && beforeValue !== '') return beforeValue
  return leaveRequestFallbackField(row, key)
}

const formatOptionalField = (row: LeaveLogRow, key: string): string | null => {
  const raw = readMergedField(row, key)
  if (raw === null || raw === undefined || raw === '') return null
  const formatted = formatLeaveLogFieldValue(key, raw)
  return formatted === '—' ? null : formatted
}

const buildFriendlyHeadline = (row: LeaveLogRow): string => {
  const leaveType = formatOptionalField(row, 'leave_type')
  const requestKind = String(readMergedField(row, 'request_kind') ?? '')
  const isDateChange = requestKind === 'date_change'

  switch (row.action_type) {
    case 'created':
      if (isDateChange) return 'Requested a date change'
      return leaveType ? `Applied for ${leaveType}` : 'Leave request created'
    case 'approved':
      if (isDateChange) return 'Approved date change'
      return leaveType ? `Approved ${leaveType}` : 'Leave approved'
    case 'rejected':
      if (isDateChange) return 'Rejected date change'
      return leaveType ? `Rejected ${leaveType}` : 'Leave rejected'
    case 'cancelled':
      if (isDateChange) return 'Cancelled date change'
      return leaveType ? `Cancelled ${leaveType}` : 'Leave cancelled'
    case 'updated': {
      const beforeStart = formatLeaveLogFieldValue('start_date', asRecord(row.before_value)?.start_date)
      const beforeEnd = formatLeaveLogFieldValue('end_date', asRecord(row.before_value)?.end_date)
      const afterStart = formatLeaveLogFieldValue('start_date', asRecord(row.after_value)?.start_date)
      const afterEnd = formatLeaveLogFieldValue('end_date', asRecord(row.after_value)?.end_date)
      if (
        beforeStart !== '—' && afterStart !== '—'
        && (beforeStart !== afterStart || beforeEnd !== afterEnd)
      ) {
        return leaveType ? `Updated ${leaveType} dates` : 'Updated leave dates'
      }
      return leaveType ? `Updated ${leaveType}` : 'Leave updated'
    }
    case 'adjusted':
      return leaveType ? `Adjusted ${leaveType} balance` : 'Leave balance adjusted'
    default:
      return ACTION_LABEL[row.action_type] ?? 'Leave log'
  }
}

type FriendlyDetailItem = { label: string; value: string }

const ACTOR_LABEL: Record<ActionType, string> = {
  created: 'Created by',
  approved: 'Approved by',
  rejected: 'Rejected by',
  cancelled: 'Cancelled by',
  adjusted: 'Adjusted by',
  updated: 'Updated by',
}

const formatDateRange = (start: string | null, end: string | null): string | null => {
  if (!start) return null
  if (!end || start === end) return start
  return `${start} → ${end}`
}

const readFormattedDateField = (value: unknown, key: string): string | null => {
  const record = asRecord(value)
  if (!record) return null
  const raw = record[key]
  if (raw === null || raw === undefined || raw === '') return null
  const formatted = formatLeaveLogFieldValue(key, raw)
  return formatted === '—' ? null : formatted
}

const buildFriendlyDateValue = (row: LeaveLogRow): string | null => {
  if (row.action_type === 'updated') {
    const beforeRange = formatDateRange(
      readFormattedDateField(row.before_value, 'start_date'),
      readFormattedDateField(row.before_value, 'end_date'),
    )
    const afterRange = formatDateRange(
      readFormattedDateField(row.after_value, 'start_date'),
      readFormattedDateField(row.after_value, 'end_date'),
    )

    if (beforeRange && afterRange && beforeRange !== afterRange) {
      return `${beforeRange} → ${afterRange}`
    }
    return afterRange ?? beforeRange
  }

  return formatDateRange(
    formatOptionalField(row, 'start_date'),
    formatOptionalField(row, 'end_date'),
  )
}

const buildFriendlySummary = (row: LeaveLogRow) => {
  const leaveTypeRaw = String(readMergedField(row, 'leave_type') ?? '')
  const leaveType = formatOptionalField(row, 'leave_type')
  const dayTypeRaw = String(readMergedField(row, 'day_type') ?? '')
  const dayTypeFormatted = formatOptionalField(row, 'day_type')
  // Annual / MC / emergency / unpaid do not use half-day scheduling in practice.
  const showDayType = Boolean(
    dayTypeFormatted
    && (leaveTypeRaw === 'off_day' || dayTypeRaw === 'half_day_am' || dayTypeRaw === 'half_day_pm'),
  )
  const totalDays = formatOptionalField(row, 'total_days')
  const reason = formatOptionalField(row, 'reason')
  const changeReason = formatOptionalField(row, 'change_reason')
  const dateValue = buildFriendlyDateValue(row)
    ?? formatDateRange(
      formatOptionalField(row, 'start_date'),
      formatOptionalField(row, 'end_date'),
    )

  let entitledDays: string | null = null
  if (row.action_type === 'adjusted') {
    const beforeEntitled = formatLeaveLogFieldValue('entitled_days', asRecord(row.before_value)?.entitled_days)
    const afterEntitled = formatLeaveLogFieldValue('entitled_days', asRecord(row.after_value)?.entitled_days)
    if (beforeEntitled !== '—' || afterEntitled !== '—') {
      entitledDays = beforeEntitled === afterEntitled
        ? afterEntitled
        : `${beforeEntitled} → ${afterEntitled}`
    }
  }

  return {
    staff: row.staff?.name ?? `Staff #${row.staff_id}`,
    branch: branchNameForLog(row),
    dateValue,
    leaveType,
    dayType: showDayType ? dayTypeFormatted : null,
    totalDays: entitledDays ?? totalDays,
    totalDaysLabel: entitledDays ? 'Entitled Days' : 'Total Days',
    reason,
    changeReason,
    actorLabel: ACTOR_LABEL[row.action_type] ?? 'By',
    actorName: row.creator?.name ?? '—',
    loggedAt: formatDateTime12Hour(row.created_at) || '—',
  }
}

const DetailPair = ({
  left,
  right,
}: {
  left: FriendlyDetailItem | null
  right: FriendlyDetailItem | null
}) => {
  if (!left && !right) return null
  return (
    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4">
      <div>
        {left ? (
          <>
            <p className="text-xs text-slate-500">{left.label}</p>
            <p className="mt-0.5 text-sm font-medium text-slate-900 break-words">{left.value}</p>
          </>
        ) : null}
      </div>
      <div>
        {right ? (
          <>
            <p className="text-xs text-slate-500">{right.label}</p>
            <p className="mt-0.5 text-sm font-medium text-slate-900 break-words">{right.value}</p>
          </>
        ) : null}
      </div>
    </div>
  )
}

const extractPaginated = (payload: unknown): { rows: LeaveLogRow[]; meta: PaginationMeta } => {
  const emptyMeta = { current_page: 1, last_page: 1, per_page: 20, total: 0 }
  if (!payload || typeof payload !== 'object') return { rows: [], meta: emptyMeta }

  const root = payload as { data?: unknown }
  if (!root.data || typeof root.data !== 'object') return { rows: [], meta: emptyMeta }

  const p = root.data as { data?: unknown; current_page?: number; last_page?: number; per_page?: number; total?: number }
  const rows = Array.isArray(p.data) ? (p.data as LeaveLogRow[]) : []

  return {
    rows,
    meta: {
      current_page: Number(p.current_page ?? 1),
      last_page: Number(p.last_page ?? 1),
      per_page: Number(p.per_page ?? 20),
      total: Number(p.total ?? rows.length),
    },
  }
}

const extractStaffOptions = (payload: unknown): StaffOption[] => {
  if (!payload || typeof payload !== 'object') return []
  const root = payload as { data?: unknown }
  const page = root.data
  const rows = Array.isArray(page)
    ? page
    : page && typeof page === 'object' && Array.isArray((page as { data?: unknown }).data)
      ? (page as { data: unknown[] }).data
      : []
  return rows
    .map((r) => {
      if (!r || typeof r !== 'object') return null
      const row = r as { id?: number; name?: string; staff_id?: number; staff_name?: string }
      const staffId = Number(row.staff_id ?? row.id)
      const staffName = String(row.staff_name ?? row.name ?? '')
      if (!Number.isFinite(staffId) || staffId <= 0 || staffName === '') return null
      return { staff_id: staffId, staff_name: staffName }
    })
    .filter((v): v is StaffOption => Boolean(v))
}

type LeaveLogFilterValues = {
  staffId: string
  actionType: ActionType | ''
  fromDate: string
  toDate: string
}

const emptyLeaveLogFilters: LeaveLogFilterValues = {
  staffId: '',
  actionType: '',
  fromDate: '',
  toDate: '',
}

type BookingLeaveLogsPageProps = {
  permissions?: string[]
}

export default function BookingLeaveLogsPage({ permissions = [] }: BookingLeaveLogsPageProps) {
  const { selectedBranchId, isAllBranches } = useBranch()
  const canViewRaw = permissions.includes(RAW_LOGS_PERMISSION)
  const [rows, setRows] = useState<LeaveLogRow[]>([])
  const [staffOptions, setStaffOptions] = useState<StaffOption[]>([])
  const [isFilterModalOpen, setIsFilterModalOpen] = useState(false)
  const [inputs, setInputs] = useState<LeaveLogFilterValues>({ ...emptyLeaveLogFilters })
  const [filters, setFilters] = useState<LeaveLogFilterValues>({ ...emptyLeaveLogFilters })
  const [page, setPage] = useState(1)
  const [pageSize, setPageSize] = useState(20)
  const [meta, setMeta] = useState<PaginationMeta>({ current_page: 1, last_page: 1, per_page: 20, total: 0 })
  const [error, setError] = useState<string | null>(null)
  const [detailsRow, setDetailsRow] = useState<LeaveLogRow | null>(null)

  const loadStaffOptions = async () => {
    const qs = new URLSearchParams()
    qs.set('per_page', '500')
    qs.set('include_inactive', '1')
    qs.set('require_store_location', '1')
    if (selectedBranchId !== null) qs.set('branch_store_location_id', String(selectedBranchId))
    const res = await fetch(`/api/proxy/staffs/options/query?${qs.toString()}`, { cache: 'no-store' })
    if (!res.ok) return
    const payload = await res.json().catch(() => ({}))
    setStaffOptions(extractStaffOptions(payload))
  }

  const loadRows = async () => {
    const qs = new URLSearchParams()
    qs.set('page', String(page))
    qs.set('per_page', String(pageSize))
    if (filters.staffId) qs.set('staff_id', filters.staffId)
    if (filters.actionType) qs.set('action_type', filters.actionType)
    if (filters.fromDate) qs.set('from_date', filters.fromDate)
    if (filters.toDate) qs.set('to_date', filters.toDate)

    if (selectedBranchId !== null) qs.set('store_location_id', String(selectedBranchId))
    const res = await fetch(`/api/proxy/admin/booking/leave-logs?${qs.toString()}`, { cache: 'no-store' })
    if (!res.ok) {
      setError('Failed to load leave logs.')
      return
    }

    setError(null)
    const payload = await res.json().catch(() => ({}))
    const parsed = extractPaginated(payload)
    setRows(parsed.rows)
    setMeta(parsed.meta)
  }

  useEffect(() => {
    void loadStaffOptions()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selectedBranchId])

  useEffect(() => {
    void loadRows()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, pageSize, filters, selectedBranchId])

  const pageInfo = useMemo(() => {
    if (meta.total === 0) return '0 logs'
    const start = (meta.current_page - 1) * meta.per_page + 1
    const end = Math.min(meta.current_page * meta.per_page, meta.total)
    return `${start}-${end} of ${meta.total}`
  }, [meta])

  const activeFilters = useMemo(() => {
    return (Object.entries(filters) as [keyof LeaveLogFilterValues, string][])
      .filter(([, value]) => Boolean(value))
  }, [filters])

  const filterLabels: Record<keyof LeaveLogFilterValues, string> = {
    staffId: 'Staff',
    actionType: 'Action Type',
    fromDate: 'From',
    toDate: 'To',
  }

  const renderFilterValue = (key: keyof LeaveLogFilterValues, value: string) => {
    if (key === 'staffId') {
      const staff = staffOptions.find((s) => String(s.staff_id) === value)
      return staff ? staff.staff_name : value
    }
    if (key === 'actionType') {
      const k = value as ActionType
      return ACTION_LABEL[k] ?? value
    }
    return value
  }

  const handleBadgeRemove = (field: keyof LeaveLogFilterValues) => {
    const next = { ...filters, [field]: '' }
    setFilters(next)
    setInputs(next)
    setPage(1)
  }

  const handlePageChange = (nextPage: number) => {
    if (nextPage < 1 || nextPage > (meta.last_page || 1)) return
    setPage(nextPage)
  }

  const handlePageSizeChange = (size: number) => {
    setPageSize(size)
    setPage(1)
  }

  const closeFilterModal = () => {
    setError(null)
    setIsFilterModalOpen(false)
  }

  const openDetails = (row: LeaveLogRow) => {
    setError(null)
    setDetailsRow(row)
  }

  return (
    <div className="space-y-4">
      {isFilterModalOpen && (
        <CrmFilterModalShell
          title="Filter"
          onClose={closeFilterModal}
          footer={
            <>
              <button
                type="reset"
                form="booking-leave-logs-filters-form"
                className="px-4 py-2 text-sm text-gray-700 border border-gray-300 rounded-md hover:bg-gray-200"
              >
                Reset
              </button>
              <button
                type="submit"
                form="booking-leave-logs-filters-form"
                className="px-4 py-2 text-sm text-white bg-blue-600 rounded-md hover:bg-blue-700"
              >
                Apply filter
              </button>
            </>
          }
        >
          <form
            id="booking-leave-logs-filters-form"
            onSubmit={(e) => {
              e.preventDefault()
              setFilters(inputs)
              setPage(1)
              closeFilterModal()
            }}
            onReset={(e) => {
              e.preventDefault()
              setInputs({ ...emptyLeaveLogFilters })
              setFilters({ ...emptyLeaveLogFilters })
              setPage(1)
            }}
          >
            <div className="space-y-4">
              <div>
                <label htmlFor="staffId" className="block text-sm font-medium text-gray-700 mb-1">
                  Staff
                </label>
                <select
                  id="staffId"
                  name="staffId"
                  value={inputs.staffId}
                  onChange={(e) => setInputs((p) => ({ ...p, staffId: e.target.value }))}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:ring-blue-500 focus:border-blue-500"
                >
                  <option value="">All</option>
                  {staffOptions.map((row) => (
                    <option key={row.staff_id} value={row.staff_id}>
                      {row.staff_name}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label htmlFor="actionType" className="block text-sm font-medium text-gray-700 mb-1">
                  Action Type
                </label>
                <select
                  id="actionType"
                  name="actionType"
                  value={inputs.actionType}
                  onChange={(e) => setInputs((p) => ({ ...p, actionType: e.target.value as ActionType | '' }))}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:ring-blue-500 focus:border-blue-500"
                >
                  <option value="">All</option>
                  {Object.entries(ACTION_LABEL).map(([value, label]) => (
                    <option key={value} value={value}>
                      {label}
                    </option>
                  ))}
                </select>
              </div>

              <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div>
                  <label htmlFor="fromDate" className="block text-sm font-medium text-gray-700 mb-1">
                    From
                  </label>
                  <input
                    id="fromDate"
                    type="date"
                    className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:ring-blue-500 focus:border-blue-500"
                    value={inputs.fromDate}
                    onChange={(e) => setInputs((p) => ({ ...p, fromDate: e.target.value }))}
                  />
                </div>
                <div>
                  <label htmlFor="toDate" className="block text-sm font-medium text-gray-700 mb-1">
                    To
                  </label>
                  <input
                    id="toDate"
                    type="date"
                    className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:ring-blue-500 focus:border-blue-500"
                    value={inputs.toDate}
                    onChange={(e) => setInputs((p) => ({ ...p, toDate: e.target.value }))}
                  />
                </div>
              </div>
            </div>
          </form>
        </CrmFilterModalShell>
      )}

      <div className="flex justify-between items-center mb-6 flex-wrap gap-2">
        <div className="flex flex-wrap items-center gap-2">
          <button
            className="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded text-sm flex items-center gap-2"
            onClick={() => setIsFilterModalOpen(true)}
            type="button"
          >
            <i className="fa-solid fa-filter" />
            Filter
          </button>
        </div>

        <div className="flex items-center gap-3">
          <label htmlFor="pageSize" className="text-sm text-gray-700">
            Show
          </label>
          <select
            id="pageSize"
            value={pageSize}
            onChange={(e) => handlePageSizeChange(Number(e.target.value))}
            className="border border-gray-300 rounded px-2 py-1 text-sm"
          >
            {[20, 50, 100, 150, 200].map((size) => (
              <option key={size} value={size}>
                {size}
              </option>
            ))}
          </select>
        </div>
      </div>

      {activeFilters.length > 0 && (
        <div className="flex flex-wrap items-center gap-2 mb-4">
          {activeFilters.map(([key, value]) => (
            <span
              key={key}
              className="inline-flex items-center gap-2 bg-blue-50 text-blue-700 px-3 py-1 rounded-full text-xs"
            >
              <span className="font-medium">{filterLabels[key]}</span>
              <span>{renderFilterValue(key, value)}</span>
              <button
                type="button"
                className="text-blue-600 hover:text-blue-800"
                onClick={() => handleBadgeRemove(key)}
                aria-label={`Remove filter ${filterLabels[key]}`}
              >
                <i className="fa-solid fa-xmark" />
              </button>
            </span>
          ))}
        </div>
      )}

      {!detailsRow && !isFilterModalOpen && error && <p className="text-sm text-rose-600">{error}</p>}

      <div className="bg-white shadow rounded-lg overflow-x-auto">
        <table className="min-w-full divide-y divide-gray-200 text-sm">
          <thead className="bg-slate-300/70">
            <tr>
              <th className="px-4 py-2 font-semibold text-left text-gray-600">Created At</th>
              <th className="px-4 py-2 font-semibold text-left text-gray-600">Staff</th>
              {isAllBranches && <th className="px-4 py-2 font-semibold text-left text-gray-600">Branch</th>}
              <th className="px-4 py-2 font-semibold text-left text-gray-600 whitespace-nowrap">Action</th>
              <th className="px-4 py-2 font-semibold text-left text-gray-600">By</th>
              <th className="px-4 py-2 font-semibold text-left text-gray-600">ACTION</th>
            </tr>
          </thead>
          <tbody>
            {rows.length === 0 ? (
              <TableEmptyState colSpan={isAllBranches ? 6 : 5} message="No leave logs found." />
            ) : (
              rows.map((row) => (
                <tr key={row.id} className="border-b border-slate-100 align-top">
                  <td className="px-4 py-2">{formatDateTime12Hour(row.created_at) || '—'}</td>
                  <td className="px-4 py-2">{row.staff?.name ?? `Staff #${row.staff_id}`}</td>
                  {isAllBranches && <td className="px-4 py-2">{branchNameForLog(row)}</td>}
                  <td className="px-4 py-2 whitespace-nowrap">
                    {(() => {
                      const view = getAdjustedLabelAndBadge(row)
                      return (
                        <span className={`inline-flex w-fit items-center rounded-full px-2 py-1 text-xs font-medium ${view.badge}`}>
                          {view.label}
                        </span>
                      )
                    })()}
                  </td>
                  <td className="px-4 py-2">{row.creator?.name ?? '-'}</td>
                  <td className="px-4 py-2">
                    <button
                      type="button"
                      className="inline-flex h-8 w-8 items-center justify-center rounded bg-blue-600 text-white hover:bg-blue-700"
                      onClick={() => openDetails(row)}
                      aria-label="View details"
                      title="View details"
                    >
                      <i className="fa-solid fa-eye" />
                    </button>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>

      <PaginationControls
        currentPage={meta.current_page || page}
        totalPages={meta.last_page || 1}
        pageSize={pageSize}
        onPageChange={handlePageChange}
      />

      {detailsRow && (
        <div
          className="fixed inset-0 z-50 flex h-[100dvh] max-h-[100dvh] bg-black/40 px-0 md:bg-transparent md:px-0"
          role="dialog"
          aria-modal="true"
          onClick={() => setDetailsRow(null)}
        >
          <div className="hidden min-h-0 flex-1 bg-black/40 md:block" />
          <aside
            className="mr-auto flex h-full min-h-0 w-full max-w-2xl flex-col bg-white shadow-2xl"
            onClick={(event) => event.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-gray-200 px-5 py-4">
              <h3 className="text-sm font-semibold text-gray-900">Leave Log</h3>
              <button
                type="button"
                className="text-gray-500 hover:text-gray-700"
                onClick={() => setDetailsRow(null)}
                aria-label="Close"
              >
                <i className="fa-solid fa-xmark" />
              </button>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto px-5 py-4">
              <div className="space-y-5">
                {(() => {
                  const actionView = getAdjustedLabelAndBadge(detailsRow)
                  const summary = buildFriendlySummary(detailsRow)

                  return (
                    <section className="overflow-hidden rounded border border-gray-200">
                      <div className="border-b border-gray-200 bg-gray-50 px-4 py-3">
                        <div className="flex flex-wrap items-center gap-2">
                          <p className="text-base font-semibold text-gray-900">{buildFriendlyHeadline(detailsRow)}</p>
                          <span className={`inline-flex w-fit shrink-0 items-center rounded-full px-2 py-0.5 text-xs font-medium ${actionView.badge}`}>
                            {actionView.label}
                          </span>
                        </div>
                      </div>

                      <div className="space-y-4 px-4 py-4">
                        <DetailPair
                          left={{ label: 'Staff', value: summary.staff }}
                          right={{ label: 'Branch', value: summary.branch }}
                        />
                        <DetailPair
                          left={{ label: 'Date', value: summary.dateValue ?? '-' }}
                          right={{ label: 'Leave Type', value: summary.leaveType ?? '-' }}
                        />
                        <DetailPair
                          left={{ label: 'Day Type', value: summary.dayType ?? '-' }}
                          right={{ label: summary.totalDaysLabel, value: summary.totalDays ?? '-' }}
                        />
                      </div>

                      <div className="border-t border-gray-200 bg-slate-50/60 px-4 py-3">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4">
                          <div>
                            <p className="text-xs text-slate-500">{summary.actorLabel}</p>
                            <p className="mt-0.5 text-sm font-medium text-slate-900 break-words">{summary.actorName || '-'}</p>
                          </div>
                          <div>
                            <p className="text-xs text-slate-500">Logged at</p>
                            <p className="mt-0.5 text-sm font-medium text-slate-900 break-words">{summary.loggedAt || '-'}</p>
                          </div>
                        </div>
                        <div className="mt-3">
                          <p className="text-xs text-slate-500">Change Reason</p>
                          <p className="mt-0.5 text-sm font-medium text-slate-900 break-words">{summary.changeReason || '-'}</p>
                        </div>
                        <div className="mt-3">
                          <p className="text-xs text-slate-500">Reason</p>
                          <p className="mt-0.5 text-sm font-medium text-slate-900 break-words">{summary.reason || '-'}</p>
                        </div>
                      </div>
                    </section>
                  )
                })()}

                {(() => {
                  const hasBefore = asRecord(detailsRow.before_value) !== null
                  const hasAfter = asRecord(detailsRow.after_value) !== null
                  if (!hasBefore || !hasAfter) return null

                  const changedRows = buildLeaveLogChangeRows(detailsRow.before_value, detailsRow.after_value)
                    .filter((row) => row.changed && PUBLIC_CHANGE_FIELDS.has(row.key))

                  if (changedRows.length === 0) return null

                  return (
                    <section className="rounded border border-gray-200">
                      <div className="border-b border-gray-200 bg-gray-50 px-4 py-3">
                        <p className="text-sm font-semibold text-gray-900">
                          Changes ({changedRows.length})
                        </p>
                      </div>
                      <div className="px-4 py-3">
                        <div className="overflow-hidden rounded border border-slate-200">
                          <table className="min-w-full text-sm">
                            <thead>
                              <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                                <th className="px-3 py-2 font-semibold">Field</th>
                                <th className="px-3 py-2 font-semibold text-rose-500">Before</th>
                                <th className="px-3 py-2 font-semibold text-emerald-600">After</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                              {changedRows.map((row) => (
                                <tr key={row.key}>
                                  <td className="px-3 py-2 font-medium text-slate-700">{row.label}</td>
                                  <td className="px-3 py-2 break-words bg-rose-50/40 text-rose-700">{row.before}</td>
                                  <td className="px-3 py-2 break-words bg-emerald-50/40 text-emerald-700">{row.after}</td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        </div>
                      </div>
                    </section>
                  )
                })()}

                {canViewRaw && (() => {
                  const hasBefore = asRecord(detailsRow.before_value) !== null
                  const hasAfter = asRecord(detailsRow.after_value) !== null

                  return (
                    <>
                      {hasBefore && (
                        <LeaveLogValueTable title="Before (raw)" value={detailsRow.before_value} emptyLabel="No before data" />
                      )}
                      {hasAfter && (
                        <LeaveLogValueTable title="After (raw)" value={detailsRow.after_value} emptyLabel="No after data" />
                      )}
                      {!hasBefore && !hasAfter && (
                        <p className="text-sm text-slate-500">No raw before/after details for this log.</p>
                      )}
                    </>
                  )
                })()}
              </div>
            </div>
          </aside>
        </div>
      )}
    </div>
  )
}
