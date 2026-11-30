import { router } from '@inertiajs/react'
import { addDays, format, parseISO } from 'date-fns'
import { ChevronLeft, ChevronRight, Download } from 'lucide-react'
import { useState } from 'react'
import { Bars } from '../../components/charts/Bars'
import { EmptyTable } from '../../components/shared/EmptyTable'
import { PageHeader } from '../../components/shared/PageHeader'
import { Badge, Button, Card, CardBody, IconButton, Input, Progress, Select, Stat, Table, Tbody, Td, Th, Thead, Tr } from '../../components/ui'
import { useShared } from '../../inertia/props'
import { formatDuration } from '../../lib/format'
import type { BadgeVariant } from '../../types'
import { formatHours } from './useAttendanceSeries'

interface Totals {
  working_days: number
  present: number
  half: number
  absent: number
  leave_paid: number
  leave_unpaid: number
  worked_days: number
  work_seconds: number
  break_seconds: number
  offline_seconds: number
  overtime_minutes: number
  late: number
  late_minutes: number
  early: number
  early_minutes: number
  expected_seconds: number
}

interface DayRow {
  date: string
  dow: string
  type: 'work' | 'weekend' | 'holiday'
  status: string
  status_label: string
  first_in: string | null
  last_out: string | null
  work_seconds: number
  break_seconds: number
  offline_seconds: number
  overtime_minutes: number
  late_minutes: number
  early_minutes: number
  note: string
}

interface RollupRow extends Totals {
  key: string
  period: 'week' | 'month'
  date: string
  from: string
  to: string
  label: string
}

interface Period {
  period: 'week' | 'month' | 'year' | 'range'
  from: string
  to: string
  label: string
  days: number
  preset: string | null
  prev: Record<string, string>
  next: Record<string, string> | null
}

interface Props {
  period: Period
  granularity: 'day' | 'week' | 'month'
  totals: Totals
  standard_hours: number
  today: string
  days: DayRow[]
  rows: RollupRow[]
  chart: { title: string; label: string; hours: number; active: boolean; off: boolean }[]
}

const statusVariant: Record<string, BadgeVariant> = {
  present: 'success',
  working: 'success',
  on_break: 'warning',
  half_day: 'warning',
  absent: 'danger',
  paid_leave: 'info',
  unpaid_leave: 'info',
  holiday: 'neutral',
  weekend: 'neutral',
  not_in: 'neutral',
}

const presets: Record<string, Record<string, string>> = {
  this_week: { period: 'week' },
  last_week: { period: 'week', last: '1' },
  this_month: { period: 'month' },
  last_month: { period: 'month', last: '1' },
  this_year: { period: 'year' },
}

const options = [
  { value: 'this_week', label: 'This week' },
  { value: 'last_week', label: 'Last week' },
  { value: 'this_month', label: 'This month' },
  { value: 'last_month', label: 'Last month' },
  { value: 'this_year', label: 'This year' },
  { value: 'range', label: 'Custom range' },
]

const dash = '-'
const mins = (m: number) => (m > 0 ? `${m}m` : dash)
const dur = (s: number) => (s > 0 ? formatDuration(s) : dash)

export default function MyAttendancePage() {
  const p = useShared<Props>()
  const { period, totals: t, granularity } = p
  const [from, setFrom] = useState(period.from)
  const [to, setTo] = useState(period.to)
  const visit = (q: Record<string, string>) => router.get(route('me.attendance'), q, { preserveScroll: true, preserveState: false })

  const pickPreset = (v: string) => {
    if (v === 'range') return visit({ period: 'range', from: period.from, to: period.to })
    const spec = presets[v]
    if (!spec) return
    const today = parseISO(p.today)
    // Last week/month: anchor a step back from today; the server resolves the exact period.
    const date = spec.last ? format(spec.period === 'week' ? addDays(today, -7) : addDays(new Date(today.getFullYear(), today.getMonth(), 1), -1), 'yyyy-MM-dd') : p.today
    visit({ period: spec.period ?? 'week', date })
  }

  const target = t.expected_seconds
  const pct = target > 0 ? Math.round((t.work_seconds / target) * 100) : 0
  const avg = t.worked_days ? t.work_seconds / t.worked_days : 0
  const leaveDays = t.leave_paid + t.leave_unpaid
  const csvArgs = period.period === 'range' ? { period: 'range', from: period.from, to: period.to } : { period: period.period, date: period.from }
  const empty = granularity === 'day' ? p.days.length === 0 : p.rows.length === 0

  const chartData = p.chart.map((c) => ({
    label: c.label,
    title: c.title,
    values: [c.hours],
    active: c.active ? (true as const) : c.off ? (false as const) : undefined,
  }))
  const unit = granularity === 'day' ? 'day' : granularity
  const prevNext = (target: Record<string, string> | null, label: string, icon: React.ReactNode) => (
    <IconButton label={label} disabled={!target} onClick={() => target && visit(target)}>
      {icon}
    </IconButton>
  )

  return (
    <div className="min-w-0">
      <PageHeader
        title="My attendance"
        description="Your hours, lateness and leave, from the same records HR sees."
        actions={
          <a href={route('me.attendance.csv', csvArgs)} download>
            <Button icon={<Download size={16} />} disabled={empty}>
              Export CSV
            </Button>
          </a>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-2">
        <div className="flex items-center gap-1">
          {prevNext(period.prev, 'Previous period', <ChevronLeft size={16} />)}
          <Select
            className="w-40"
            aria-label="Period"
            value={period.preset ?? 'other'}
            onValueChange={pickPreset}
            options={period.preset ? options : [{ value: 'other', label: period.label }, ...options]}
          />
          {prevNext(period.next, 'Next period', <ChevronRight size={16} />)}
        </div>
        <span className="num text-sm text-fg-muted">{period.label}</span>
        {period.period === 'range' && (
          <form
            className="flex flex-wrap items-center gap-2"
            onSubmit={(e) => {
              e.preventDefault()
              if (from && to) visit({ period: 'range', from, to })
            }}
          >
            <Input type="date" aria-label="From" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} className="w-40" />
            <Input type="date" aria-label="To" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} className="w-40" />
            <Button type="submit">Apply</Button>
          </form>
        )}
      </div>

      <div className="grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-4">
        <Stat label="Work hours" value={formatDuration(t.work_seconds)} delta={{ value: `${formatDuration(avg)} average per day worked` }} />
        <Stat label="Overtime" value={formatDuration(t.overtime_minutes * 60)} />
        <Stat label="Days present" value={`${t.present} / ${t.working_days}`} delta={{ value: t.half ? `${t.half} half day${t.half === 1 ? '' : 's'}` : 'working days' }} />
        <Stat
          label="Late"
          value={t.late}
          delta={{ value: t.late ? `${t.late_minutes} min in total` : 'none', tone: t.late ? 'danger' : 'neutral' }}
        />
        <Stat label="Early leave" value={t.early} delta={{ value: t.early ? `${t.early_minutes} min in total` : 'none', tone: t.early ? 'danger' : 'neutral' }} />
        <Stat label="Absent" value={t.absent} delta={{ value: t.half ? `plus ${t.half} half day${t.half === 1 ? '' : 's'}` : 'none', tone: t.absent || t.half ? 'danger' : 'neutral' }} />
        <Stat label="Leave" value={leaveDays} delta={{ value: `${t.leave_paid} paid, ${t.leave_unpaid} unpaid` }} />
        <Stat label="Break / offline" value={formatDuration(t.break_seconds)} delta={{ value: `${formatDuration(t.offline_seconds)} offline` }} />
      </div>

      <Card className="mt-3">
        <CardBody className="grid gap-4">
          <div>
            <div className="mb-1.5 flex flex-wrap items-baseline justify-between gap-2 text-sm">
              <span className="text-fg-muted">Against target</span>
              <span className="num">
                {formatDuration(t.work_seconds)} of {formatDuration(target)} {target > 0 && <span className="text-fg-subtle">({pct}%)</span>}
              </span>
            </div>
            <Progress value={t.work_seconds} max={Math.max(1, target)} tone={pct >= 100 ? 'success' : 'accent'} aria-label="Work hours against target" />
            <p className="mt-1 text-xs text-fg-subtle">Working days to date x {p.standard_hours}h, without full leave days.</p>
          </div>
          {p.chart.length > 0 && (
            <Bars
              data-testid="attendance-bars"
              data={chartData}
              series={[{ name: 'Worked' }]}
              target={granularity === 'day' ? { value: p.standard_hours, label: `${p.standard_hours}h target` } : undefined}
              labelEvery={p.chart.length > 40 ? 7 : p.chart.length > 14 ? 2 : 1}
              height={140}
              format={formatHours}
              aria-label={`Hours worked each ${unit}, ${formatDuration(t.work_seconds)} in total`}
            />
          )}
        </CardBody>
      </Card>

      <section className="mt-5 min-w-0" aria-labelledby="rows-h">
        <h2 id="rows-h" className="mb-2 text-[15px] font-semibold">
          {granularity === 'day' ? 'Day by day' : granularity === 'week' ? 'Week by week' : 'Month by month'}
        </h2>
        {empty ? (
          <EmptyTable title="Nothing to show yet" description="There are no attendance days in this period." />
        ) : granularity === 'day' ? (
          <DayTable days={p.days} today={p.today} />
        ) : (
          <RollupTable rows={p.rows} />
        )}
      </section>
    </div>
  )
}

function DayTable({ days, today }: { days: DayRow[]; today: string }) {
  return (
    <Table>
      <Thead>
        <Tr className="hover:bg-transparent">
          <Th className="sticky left-0 z-10">Date</Th>
          <Th>Status</Th>
          <Th numeric>In</Th>
          <Th numeric>Out</Th>
          <Th numeric>Work</Th>
          <Th numeric>Break</Th>
          <Th numeric>Offline</Th>
          <Th numeric>Overtime</Th>
          <Th numeric>Late</Th>
          <Th numeric>Early</Th>
          <Th>Note</Th>
        </Tr>
      </Thead>
      <Tbody>
        {days.map((d) => {
          const isToday = d.date === today
          return (
            <Tr key={d.date} className={isToday ? 'bg-accent-soft' : undefined}>
              <Td className={`sticky left-0 z-10 whitespace-nowrap ${isToday ? 'bg-accent-soft font-semibold' : 'bg-surface'}`}>
                {isToday ? 'Today' : format(parseISO(d.date), 'EEE d MMM')}
              </Td>
              <Td>
                <Badge variant={statusVariant[d.status] ?? 'neutral'}>{d.status_label}</Badge>
              </Td>
              <Td numeric>{d.first_in ?? dash}</Td>
              <Td numeric>{d.last_out ?? dash}</Td>
              <Td numeric>{dur(d.work_seconds)}</Td>
              <Td numeric>{dur(d.break_seconds)}</Td>
              <Td numeric>{d.offline_seconds >= 60 ? formatDuration(d.offline_seconds) : dash}</Td>
              <Td numeric>{dur(d.overtime_minutes * 60)}</Td>
              <Td numeric>{mins(d.late_minutes)}</Td>
              <Td numeric>{mins(d.early_minutes)}</Td>
              <Td className="text-fg-muted">{d.note || dash}</Td>
            </Tr>
          )
        })}
      </Tbody>
    </Table>
  )
}

function RollupTable({ rows }: { rows: RollupRow[] }) {
  const open = (r: RollupRow) => router.get(route('me.attendance'), { period: r.period, date: r.date })
  return (
    <Table>
      <Thead>
        <Tr className="hover:bg-transparent">
          <Th className="sticky left-0 z-10">{rows[0]?.period === 'week' ? 'Week' : 'Month'}</Th>
          <Th numeric>Present</Th>
          <Th numeric>Working days</Th>
          <Th numeric>Work</Th>
          <Th numeric>Overtime</Th>
          <Th numeric>Late</Th>
          <Th numeric>Early</Th>
          <Th numeric>Half</Th>
          <Th numeric>Absent</Th>
          <Th numeric>Leave</Th>
          <Th numeric>Break</Th>
          <Th numeric>Offline</Th>
        </Tr>
      </Thead>
      <Tbody>
        {[...rows].reverse().map((r) => (
          <Tr key={r.key} className="cursor-pointer" onClick={() => open(r)}>
            <Td className="sticky left-0 z-10 whitespace-nowrap bg-surface">
              <button
                type="button"
                className="rounded text-left font-medium text-accent hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                onClick={(e) => {
                  e.stopPropagation()
                  open(r)
                }}
              >
                {r.label}
              </button>
            </Td>
            <Td numeric>{r.present}</Td>
            <Td numeric>{r.working_days}</Td>
            <Td numeric>{dur(r.work_seconds)}</Td>
            <Td numeric>{dur(r.overtime_minutes * 60)}</Td>
            <Td numeric>{r.late ? `${r.late} (${r.late_minutes}m)` : dash}</Td>
            <Td numeric>{r.early ? `${r.early} (${r.early_minutes}m)` : dash}</Td>
            <Td numeric>{r.half || dash}</Td>
            <Td numeric>{r.absent || dash}</Td>
            <Td numeric>{r.leave_paid + r.leave_unpaid || dash}</Td>
            <Td numeric>{dur(r.break_seconds)}</Td>
            <Td numeric>{r.offline_seconds >= 60 ? formatDuration(r.offline_seconds) : dash}</Td>
          </Tr>
        ))}
      </Tbody>
    </Table>
  )
}
