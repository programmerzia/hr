import { Link, router } from '@inertiajs/react'
import { CheckSquare, Play, Square } from 'lucide-react'
import { useMemo, useState } from 'react'
import { addDays, format } from 'date-fns'
import { EmptyTable } from '../../components/shared/EmptyTable'
import { PageHeader } from '../../components/shared/PageHeader'
import { TaskKey } from '../../components/shared/TaskKey'
import { Button, Input, SegmentedControl, Select, Table, Tbody, Td, Th, Thead, Tr } from '../../components/ui'
import { useShared } from '../../inertia/props'
import { cn } from '../../lib/cn'
import { formatDuration } from '../../lib/format'
import { TaskDrawer } from './TaskDrawer'
import { DueDate, isOverdue, PriorityIcon, todayIso, useTaskParam, type MyTasksProps, type TaskRow } from './shared'

type Grouping = 'due' | 'project'
const ALL = 'all'
const keep = { preserveScroll: true, preserveState: true } as const

const dueGroups = ['Overdue', 'Today', 'Next 7 days', 'Later', 'No date'] as const
type DueGroup = (typeof dueGroups)[number]

function dueGroup(due: string | null, today: string, weekEnd: string): DueGroup {
  if (!due) return 'No date'
  if (due < today) return 'Overdue'
  if (due === today) return 'Today'
  if (due <= weekEnd) return 'Next 7 days'
  return 'Later'
}

export default function MyTasksPage() {
  const { tasks, projects, columns, current_task_id: currentId, timer_running: running, can_track: canTrack } = useShared<MyTasksProps>()
  const openTask = useTaskParam()
  const [grouping, setGrouping] = useState<Grouping>('due')
  const [query, setQuery] = useState('')
  const [projectId, setProjectId] = useState(ALL)

  const moveTask = (taskId: string, columnId: string) => router.post(route('work.tasks.move', taskId), { column_id: columnId }, keep)
  const setTimer = (id: string | null) => router.post(route('attendance.current-task'), { task_id: id }, keep)

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase()
    return tasks.filter(
      (t) => (projectId === ALL || t.project_id === projectId) && (!q || t.key.toLowerCase().includes(q) || t.title.toLowerCase().includes(q)),
    )
  }, [tasks, query, projectId])

  const groups = useMemo(() => {
    const byDue = (a: TaskRow, b: TaskRow) => (a.due_on ?? '9999').localeCompare(b.due_on ?? '9999') || a.key.localeCompare(b.key, undefined, { numeric: true })
    if (grouping === 'project') {
      return projects
        .map((p) => ({ id: p.id, title: p.name, hint: p.key, items: filtered.filter((t) => t.project_id === p.id).sort(byDue) }))
        .filter((g) => g.items.length > 0)
    }
    const today = todayIso()
    const weekEnd = format(addDays(new Date(), 7), 'yyyy-MM-dd')
    return dueGroups
      .map((name) => ({ id: name, title: name, hint: undefined, items: filtered.filter((t) => dueGroup(t.due_on, today, weekEnd) === name).sort(byDue) }))
      .filter((g) => g.items.length > 0)
  }, [grouping, filtered, projects])

  const projectById = new Map(projects.map((p) => [p.id, p]))
  const overdue = tasks.filter((t) => isOverdue(t, columns)).length
  const projectOptions = [{ value: ALL, label: 'All projects' }, ...projects.map((p) => ({ value: p.id, label: p.name }))]

  return (
    <div className="mx-auto max-w-content">
      <PageHeader
        title="My tasks"
        description={tasks.length === 0 ? undefined : `${tasks.length} open${overdue ? `, ${overdue} overdue` : ''}`}
      />
      {tasks.length > 0 && (
        <div className="mb-4 flex flex-wrap items-center gap-2">
          <Input
            type="search"
            aria-label="Search my tasks"
            placeholder="Search key or title"
            value={query}
            maxLength={100}
            onChange={(e) => setQuery(e.target.value)}
            className="w-full sm:w-64"
          />
          <Select aria-label="Project" value={projectId} onValueChange={setProjectId} options={projectOptions} className="w-full sm:w-52" />
          <SegmentedControl
            aria-label="Group tasks by"
            value={grouping}
            onValueChange={setGrouping}
            options={[
              { value: 'due', label: 'Due date' },
              { value: 'project', label: 'Project' },
            ]}
            className="sm:ml-auto"
          />
        </div>
      )}
      {tasks.length === 0 ? (
        <EmptyTable icon={CheckSquare} title="No open tasks" description="Tasks assigned to you will appear here." />
      ) : groups.length === 0 ? (
        <EmptyTable icon={CheckSquare} title="No matching tasks" description="Change the search or the project filter." />
      ) : (
        <div className="flex flex-col gap-6">
          {groups.map((g) => (
            <section key={g.id} aria-label={g.title}>
              <h2 className="mb-2 text-lg font-semibold">
                {g.title} <span className="num text-sm font-normal text-fg-muted">{g.items.length}</span>
                {g.hint && <span className="ml-2 font-mono text-sm font-normal text-fg-muted">{g.hint}</span>}
              </h2>
              <Table className="lg:table-fixed">
                <Thead>
                  <tr>
                    <Th className="lg:w-28">Key</Th>
                    <Th>Title</Th>
                    <Th className="hidden md:table-cell lg:w-44">Project</Th>
                    <Th className="hidden sm:table-cell lg:w-28">Priority</Th>
                    <Th className="lg:w-28">Due</Th>
                    <Th className="hidden md:table-cell lg:w-36" numeric>
                      Tracked
                    </Th>
                    <Th className="lg:w-44">Status</Th>
                    {canTrack && <Th className="lg:w-28">Timer</Th>}
                  </tr>
                </Thead>
                <Tbody>
                  {g.items.map((t) => {
                    const project = projectById.get(t.project_id)
                    const cols = columns.filter((c) => c.project_id === t.project_id).sort((a, b) => a.position - b.position)
                    const isCurrent = t.id === currentId
                    const counting = isCurrent && running
                    const estimate = t.estimate_minutes === null ? null : t.estimate_minutes * 60
                    return (
                      <Tr key={t.id} className={cn(isCurrent && 'bg-accent-soft/40 shadow-[inset_2px_0_0_rgb(var(--accent))]')}>
                        <Td>
                          <TaskKey taskKey={t.key} />
                        </Td>
                        <Td className="max-w-80 font-medium">
                          <button
                            type="button"
                            onClick={() => openTask(t.key)}
                            className="block max-w-full truncate rounded text-left hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                          >
                            {t.title}
                          </button>
                          {isCurrent && (
                            <span className="block text-xs font-normal text-accent">{counting ? 'Timer running' : 'Current task'}</span>
                          )}
                        </Td>
                        <Td className="hidden md:table-cell">
                          {project && (
                            <Link href={route('work.board', project.key)} className="text-fg-muted hover:text-fg hover:underline">
                              {project.name}
                            </Link>
                          )}
                        </Td>
                        <Td className="hidden sm:table-cell">
                          <PriorityIcon priority={t.priority} withLabel />
                        </Td>
                        <Td className="whitespace-nowrap">
                          <DueDate task={t} columns={columns} className="num" />
                        </Td>
                        <Td className="hidden md:table-cell" numeric>
                          <span className={cn(estimate !== null && t.tracked_seconds > estimate && 'text-danger')}>
                            {formatDuration(t.tracked_seconds)}
                          </span>
                          <span className="text-fg-muted"> / {estimate === null ? 'none' : formatDuration(estimate)}</span>
                        </Td>
                        <Td className="w-44">
                          <Select
                            aria-label={`Status of ${t.key}`}
                            value={t.column_id}
                            onValueChange={(v) => moveTask(t.id, v)}
                            options={cols.map((c) => ({ value: c.id, label: c.name }))}
                            className="h-7"
                          />
                        </Td>
                        {canTrack && (
                          <Td>
                            {isCurrent ? (
                              <Button size="sm" icon={<Square size={14} />} aria-label={`Stop timer on ${t.key}`} onClick={() => setTimer(null)}>
                                Stop
                              </Button>
                            ) : (
                              <Button size="sm" icon={<Play size={14} />} aria-label={`Start timer on ${t.key}`} onClick={() => setTimer(t.id)}>
                                Start
                              </Button>
                            )}
                          </Td>
                        )}
                      </Tr>
                    )
                  })}
                </Tbody>
              </Table>
            </section>
          ))}
        </div>
      )}
      <TaskDrawer />
    </div>
  )
}
