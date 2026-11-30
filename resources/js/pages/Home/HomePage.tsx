import { Link } from '@inertiajs/react'
import { format } from 'date-fns'
import { Ring } from '../../components/charts/Ring'
import { PageHeader } from '../../components/shared/PageHeader'
import { useWorkSeconds } from '../../inertia/clock'
import { useAuth, useCan, useShared } from '../../inertia/props'
import { formatDuration } from '../../lib/format'
import { ChatCard, LeaveBalancesCard, MyTasksCard } from './EmployeeCards'
import { AttentionCard, BillingCard, HiringCard, OverviewCard, PayrollCard, TeamNowCard } from './ManagerCards'

function greeting(hour: number): string {
  return hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening'
}

function TodayRing() {
  const { attendance } = useShared()
  const workSeconds = useWorkSeconds(attendance)
  const target = (attendance?.policy?.standard_minutes ?? 480) * 60
  const pct = target > 0 ? Math.min(100, Math.round((workSeconds / target) * 100)) : 0
  return (
    <Link
      href="/my-day"
      className="group flex items-center gap-3 rounded-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring/40"
    >
      <div className="text-right">
        <p className="num text-lg font-medium ">{formatDuration(workSeconds)}</p>
        <p className="text-xs text-fg-muted group-hover:text-fg">of {formatDuration(target)} today</p>
      </div>
      <Ring value={pct} size={48} aria-label={`${pct}% of today's target worked`}>
        <span className="num text-xs font-medium ">{pct}%</span>
      </Ring>
    </Link>
  )
}

export default function HomePage() {
  const { user, employee } = useAuth()
  const now = new Date()
  const first = employee ? user.name.split(' ')[0] : user.name
  const isManager = useCan('view_team')
  const canPayroll = useCan('manage_payroll')
  const canHire = useCan('manage_people')
  const canBilling = useCan('manage_billing')

  return (
    <div className="mx-auto max-w-content space-y-6">
      <PageHeader
        title={`${greeting(now.getHours())}, ${first}`}
        description={format(now, 'EEEE d MMMM yyyy')}
        className="mb-0"
        actions={employee ? <TodayRing /> : undefined}
      />

      <OverviewCard />

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-2">
          {isManager && <TeamNowCard />}
          {employee && <MyTasksCard />}
          {canPayroll && <PayrollCard />}
        </div>
        <div className="space-y-6">
          {isManager && <AttentionCard />}
          {canBilling && <BillingCard />}
          {employee && <LeaveBalancesCard />}
          {canHire && <HiringCard />}
          <ChatCard />
        </div>
      </div>
    </div>
  )
}
