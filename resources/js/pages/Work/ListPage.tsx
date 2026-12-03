import { router } from '@inertiajs/react'
import { ListChecks } from 'lucide-react'
import { Fragment, useMemo, useState } from 'react'
import { EmptyTable } from '../../components/shared/EmptyTable'
import { PersonCell } from '../../components/shared/PersonCell'
import { Button, Checkbox, Input, NativeSelect, SegmentedControl, Table, TableFooter, Tbody, Td, Th, Thead, Tr } from '../../components/ui'
import { formatDuration } from '../../lib/format'
import { useShared } from '../../inertia/props'
import { applyFilters, FilterBar, useTaskFilters } from './project/filters'
import { ProjectHeader } from './ProjectHeader'
import { TaskDrawer } from './TaskDrawer'
import {
  DueDate,
  LabelChips,
  priorityLabels,
  priorityOrder,
  PriorityIcon,
  useLabelsFor,
  usePersonName,
  useTaskParam,
  type ProjectScreenProps,
  type TaskRow,
} from './shared'

type Task = TaskRow
type SortKey = 'key' | 'title' | 'status' | 'priority' | 'assignee' | 'due' | 'estimate' | 'tracked'
type GroupBy = 'none' | 'status' | 'assignee' | 'priority'

function RowLabels({ task }: { task: TaskRow }) {
  const labels = useLabelsFor(task)
  return (
    <div className="flex gap-1">
      <LabelChips labels={labels} />
    </div>
  )
}

const keep = { preserveScroll: true, preserveState: true } as const

export default function ListPage() {
  const { project, columns, tasks, assignees, can_write: canWrite } = useShared<ProjectScreenProps>()
  const personName = usePersonName()
  const setTaskParam = useTaskParam()
  const filterState = useTaskFilters()
  const { filters, active: filtering } = filterState
  const [sort, setSort] = useState<{ key: SortKey; dir: 'asc' | 'desc' }>({ key: 'key', dir: 'asc' })
  const [group, setGroup] = useState<GroupBy>('none')
  const [selected, setSelected] = useState<Set<string>>(new Set())

  const colIndex = useMemo(() => new Map(columns.map((c, i) => [c.id, i])), [columns])

  const rows = useMemo(() => {
    const list = applyFilters(tasks, filters)
    const val = (t: Task): string | number => {
      switch (sort.key) {
        case 'key': return t.number
        case 'title': return t.title.toLowerCase()
        case 'status': return colIndex.get(t.column_id) ?? 0
        case 'priority': return priorityOrder.indexOf(t.priority)
        case 'assignee': return personName(t.assignee_id).toLowerCase()
        case 'due': return t.due_on ?? '9999'
        case 'estimate': return t.estimate_minutes ?? -1
        case 'tracked': return t.tracked_seconds
      }
    }
    const dir = sort.dir === 'asc' ? 1 : -1
    return list.sort((a, b) => {
      const x = val(a)
      const y = val(b)
      return (x < y ? -1 : x > y ? 1 : 0) * dir
    })
  }, [tasks, filters, sort, colIndex, personName])

  const groups = useMemo(() => {
    if (group === 'none') return [{ id: 'all', title: '', items: rows }]
    const map = new Map<string, { id: string; title: string; items: Task[] }>()
    const add = (id: string, title: string, t: Task) => {
      const g = map.get(id) ?? { id, title, items: [] }
      g.items.push(t)
      map.set(id, g)
    }
    rows.forEach((t) => {
      if (group === 'status') add(t.column_id, columns.find((c) => c.id === t.column_id)?.name ?? '', t)
      if (group === 'priority') add(t.priority, priorityLabels[t.priority], t)
      if (group === 'assignee') add(t.assignee_id ?? 'none', personName(t.assignee_id), t)
    })
    const order = (g: { id: string }) =>
      group === 'status' ? (colIndex.get(g.id) ?? 99) : group === 'priority' ? priorityOrder.indexOf(g.id as Task['priority']) : 0
    return [...map.values()].sort((a, b) => order(a) - order(b) || a.title.localeCompare(b.title))
  }, [rows, group, columns, colIndex, personName])

  const th = (k: SortKey, text: string, numeric?: boolean) => (
    <Th
      numeric={numeric}
      sort={sort.key === k ? sort.dir : null}
      onSort={() => setSort((s) => (s.key === k ? { key: k, dir: s.dir === 'asc' ? 'desc' : 'asc' } : { key: k, dir: 'asc' }))}
    >
      {text}
    </Th>
  )

  const visibleIds = rows.map((t) => t.id)
  const chosen = visibleIds.filter((id) => selected.has(id))
  const allChosen = visibleIds.length > 0 && chosen.length === visibleIds.length
  const toggle = (id: string) =>
    setSelected((s) => {
      const n = new Set(s)
      if (n.has(id)) n.delete(id)
      else n.add(id)
      return n
    })
  const toggleAll = () => setSelected(allChosen ? new Set() : new Set(visibleIds))

  const cols = canWrite ? 10 : 9

  return (
    <div className="mx-auto max-w-full">
      <ProjectHeader view="list" />
      <FilterBar
        state={filterState}
        withStatus
        actions={
          <div className="flex items-center gap-2">
            <span className="text-sm text-fg-muted">Group by</span>
            <SegmentedControl
              aria-label="Group by"
              value={group}
              onValueChange={setGroup}
              options={[
                { value: 'none', label: 'None' },
                { value: 'status', label: 'Status' },
                { value: 'assignee', label: 'Assignee' },
                { value: 'priority', label: 'Priority' },
              ]}
            />
          </div>
        }
      />
      {canWrite && chosen.length > 0 && (
        <BulkBar
          projectKey={project.key}
          ids={chosen}
          columns={columns}
          assignees={assignees}
          onDone={() => setSelected(new Set())}
        />
      )}
      {rows.length === 0 ? (
        <EmptyTable
          icon={ListChecks}
          title="No tasks found"
          description={filtering ? 'No task matches these filters.' : 'This project has no tasks yet.'}
          action={filtering ? <Button onClick={filterState.clear}>Clear filters</Button> : undefined}
        />
      ) : (
        <Table>
          <Thead>
            <tr>
              {canWrite && (
                <Th className="w-8">
                  <Checkbox
                    aria-label="Select all tasks"
                    checked={allChosen ? true : chosen.length > 0 ? 'indeterminate' : false}
                    onCheckedChange={toggleAll}
                  />
                </Th>
              )}
              {th('key', 'Key')}
              {th('title', 'Title')}
              {th('status', 'Status')}
              {th('priority', 'Priority')}
              {th('assignee', 'Assignee')}
              {th('due', 'Due')}
              {th('estimate', 'Estimate', true)}
              {th('tracked', 'Tracked', true)}
              <Th>Labels</Th>
            </tr>
          </Thead>
          <Tbody>
            {groups.map((g) => (
              <Fragment key={g.id}>
                {group !== 'none' && (
                  <tr className="border-b border-border bg-surface-2">
                    <td colSpan={cols} className="h-8 px-3 text-sm font-medium">
                      {g.title} <span className="num font-normal text-fg-muted">{g.items.length}</span>
                    </td>
                  </tr>
                )}
                {g.items.map((t) => (
                  <Tr key={t.id} className="cursor-pointer" selected={selected.has(t.id)} onClick={() => setTaskParam(t.key)}>
                    {canWrite && (
                      <Td onClick={(e) => e.stopPropagation()}>
                        <Checkbox aria-label={`Select ${t.key}`} checked={selected.has(t.id)} onCheckedChange={() => toggle(t.id)} />
                      </Td>
                    )}
                    <Td onClick={(e) => e.stopPropagation()}>
                      <button
                        type="button"
                        onClick={() => setTaskParam(t.key)}
                        className="rounded font-mono text-[13px] text-accent hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                      >
                        {t.key}
                      </button>
                    </Td>
                    <Td className="max-w-md truncate font-medium">{t.title}</Td>
                    <Td className="text-fg-muted">{columns.find((c) => c.id === t.column_id)?.name}</Td>
                    <Td>
                      <PriorityIcon priority={t.priority} withLabel />
                    </Td>
                    <Td>{t.assignee_id ? <PersonCell name={personName(t.assignee_id)} /> : <span className="text-fg-subtle">Unassigned</span>}</Td>
                    <Td className="whitespace-nowrap">
                      <DueDate task={t} columns={columns} />
                    </Td>
                    <Td numeric>{t.estimate_minutes === null ? '' : formatDuration(t.estimate_minutes * 60)}</Td>
                    <Td numeric>{t.tracked_seconds > 0 ? formatDuration(t.tracked_seconds) : ''}</Td>
                    <Td>
                      <RowLabels task={t} />
                    </Td>
                  </Tr>
                ))}
              </Fragment>
            ))}
          </Tbody>
        </Table>
      )}
      <TableFooter count={rows.length} noun={rows.length === 1 ? 'task' : 'tasks'} />
      <TaskDrawer />
    </div>
  )
}

function BulkBar({
  projectKey,
  ids,
  columns,
  assignees,
  onDone,
}: {
  projectKey: string
  ids: string[]
  columns: ProjectScreenProps['columns']
  assignees: ProjectScreenProps['assignees']
  onDone: () => void
}) {
  const [due, setDue] = useState('')
  const apply = (change: Record<string, string | null>) =>
    router.post(route('work.projects.tasks.bulk', projectKey), { ids, ...change }, { ...keep, onSuccess: onDone })
  // A select that acts on change; it snaps back to its heading afterwards.
  const pick = (label: string, heading: string, options: { value: string; label: string }[], field: string, map?: (v: string) => string | null) => (
    <NativeSelect
      aria-label={label}
      value=""
      className="h-8 w-40"
      onChange={(e) => e.target.value && apply({ [field]: map ? map(e.target.value) : e.target.value })}
    >
      <option value="">{heading}</option>
      {options.map((o) => (
        <option key={o.value} value={o.value}>
          {o.label}
        </option>
      ))}
    </NativeSelect>
  )
  return (
    <div role="toolbar" aria-label="Bulk actions" className="mb-3 flex flex-wrap items-center gap-2 rounded-md border border-border-strong bg-surface-2 px-3 py-2">
      <span className="num text-sm font-medium">{ids.length} selected</span>
      {pick('Set status', 'Status', columns.map((c) => ({ value: c.id, label: c.name })), 'column_id')}
      {pick(
        'Set assignee',
        'Assignee',
        [{ value: 'none', label: 'Unassigned' }, ...assignees.map((p) => ({ value: p.id, label: p.name }))],
        'assignee_id',
        (v) => (v === 'none' ? null : v),
      )}
      {pick('Set priority', 'Priority', priorityOrder.map((p) => ({ value: p, label: priorityLabels[p] })), 'priority')}
      <Input type="date" aria-label="Set due date" value={due} onChange={(e) => setDue(e.target.value)} className="h-8 w-40" />
      <Button size="sm" disabled={!due} onClick={() => apply({ due_on: due })}>
        Set due date
      </Button>
      <Button size="sm" variant="ghost" onClick={() => apply({ due_on: null })}>
        Clear due date
      </Button>
      <Button size="sm" variant="ghost" className="ml-auto" onClick={onDone}>
        Deselect
      </Button>
    </div>
  )
}
