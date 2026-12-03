import { Card, CardHeader, Progress, Stat, Table, Tbody, Td, Th, Thead, Tr } from '../../components/ui'
import { PersonCell } from '../../components/shared/PersonCell'
import { useShared } from '../../inertia/props'
import { formatDuration, relativeTime } from '../../lib/format'
import { ProjectHeader } from './ProjectHeader'
import { TaskDrawer } from './TaskDrawer'
import { Markdown, useActorName, usePersonName, useTaskParam, type OverviewProps } from './shared'

const hours = (seconds: number) => (seconds > 0 ? formatDuration(seconds) : '0m')

export default function OverviewPage() {
  const { project, columns, overview: o } = useShared<OverviewProps>()
  const personName = usePersonName()
  const actorName = useActorName()
  const setTaskParam = useTaskParam()
  const estimateSeconds = o.estimate_minutes * 60
  const pct = o.total > 0 ? Math.round((o.done / o.total) * 100) : 0
  const counts = new Map(o.by_status.map((s) => [s.column_id, s.count]))

  return (
    <div className="mx-auto max-w-content">
      <ProjectHeader view="overview" />
      <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
        <Stat label="Open" value={o.open} />
        <Stat label="Done" value={o.done} />
        <Stat label="Overdue" value={<span className={o.overdue > 0 ? 'text-danger' : undefined}>{o.overdue}</span>} />
        <Stat label="Unassigned" value={o.unassigned} />
        <Stat
          label="Tracked of estimate"
          value={
            <span className="text-xl">
              {hours(o.tracked_seconds)}
              <span className="text-base font-normal text-fg-muted"> / {estimateSeconds > 0 ? hours(estimateSeconds) : 'no estimate'}</span>
            </span>
          }
        />
      </div>

      <Card className="mt-4 p-4">
        <div className="flex items-baseline justify-between gap-2">
          <h2 className="text-lg font-semibold">Progress</h2>
          <span className="num text-sm text-fg-muted">
            {o.done} of {o.total} tasks done{o.total > 0 ? ` (${pct}%)` : ''}
          </span>
        </div>
        <Progress className="mt-3" tone="success" value={o.done} max={Math.max(o.total, 1)} aria-label={`${o.done} of ${o.total} tasks done`} />
      </Card>

      <div className="mt-4 grid gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader title="Tasks by status" />
          <ul className="flex flex-col gap-3 p-4">
            {columns.map((c) => {
              const n = counts.get(c.id) ?? 0
              return (
                <li key={c.id} className="grid grid-cols-[8rem_1fr_2.5rem] items-center gap-3 text-sm">
                  <span className="truncate">{c.name}</span>
                  <Progress value={n} max={Math.max(o.total, 1)} tone={c.is_done ? 'success' : 'accent'} aria-label={`${c.name}: ${n} tasks`} />
                  <span className="num text-right text-fg-muted">{n}</span>
                </li>
              )
            })}
          </ul>
        </Card>

        <Card>
          <CardHeader title="Recent activity" />
          {o.recent.length === 0 ? (
            <p className="px-4 pb-4 text-sm text-fg-muted">No activity yet.</p>
          ) : (
            <ul className="flex flex-col divide-y divide-border">
              {o.recent.map((a) => (
                <li key={a.id} className="flex items-baseline justify-between gap-3 px-4 py-2 text-sm">
                  <span className="min-w-0">
                    <span className="font-medium">{actorName(a.actor_id)}</span> {a.text}{' '}
                    <a
                      href={`${route('work.overview', project.key)}?task=${a.task_key}`}
                      onClick={(e) => {
                        e.preventDefault()
                        setTaskParam(a.task_key)
                      }}
                      className="rounded text-accent hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    >
                      <span className="font-mono">{a.task_key}</span> {a.task_title}
                    </a>
                  </span>
                  <span className="shrink-0 text-xs text-fg-subtle">{relativeTime(a.at)}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>

      <h2 className="mb-2 mt-6 text-lg font-semibold">People</h2>
      <Table>
        <Thead>
          <tr>
            <Th>Person</Th>
            <Th numeric>Open</Th>
            <Th numeric>Done</Th>
            <Th numeric>Overdue</Th>
            <Th numeric>Estimate</Th>
            <Th numeric>Tracked</Th>
          </tr>
        </Thead>
        <Tbody>
          {o.by_person.length === 0 && (
            <tr>
              <td colSpan={6} className="h-10 px-3 text-sm text-fg-muted">
                No tasks yet.
              </td>
            </tr>
          )}
          {o.by_person.map((p) => (
            <Tr key={p.employee_id ?? 'none'}>
              <Td>{p.employee_id ? <PersonCell name={personName(p.employee_id)} /> : <span className="text-fg-muted">Unassigned</span>}</Td>
              <Td numeric>{p.open}</Td>
              <Td numeric>{p.done}</Td>
              <Td numeric className={p.overdue > 0 ? 'text-danger' : undefined}>{p.overdue}</Td>
              <Td numeric>{p.estimate_minutes > 0 ? hours(p.estimate_minutes * 60) : ''}</Td>
              <Td numeric>{p.tracked_seconds > 0 ? hours(p.tracked_seconds) : ''}</Td>
            </Tr>
          ))}
        </Tbody>
      </Table>

      {project.description && (
        <section className="mt-6" aria-label="Description">
          <h2 className="mb-2 text-lg font-semibold">Description</h2>
          <Card className="p-4">
            <Markdown source={project.description} />
          </Card>
        </section>
      )}
      <TaskDrawer />
    </div>
  )
}
