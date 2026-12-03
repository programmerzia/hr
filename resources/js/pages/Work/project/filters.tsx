import { router } from '@inertiajs/react'
import { useEffect, useState, type ReactNode } from 'react'
import { TableToolbar, Select, Button } from '../../../components/ui'
import { useAuth, usePathname, useShared } from '../../../inertia/props'
import { priorityLabels, priorityOrder, usePersonName, type ProjectScreenProps, type TaskRow } from '../shared'

export interface TaskFilters {
  q: string
  assignee: string
  priority: string
  label: string
  status: string
}

const defaults: TaskFilters = { q: '', assignee: 'all', priority: 'all', label: 'all', status: 'all' }
/** Query keys the board and list own; every other key (task, anything else) is left alone. */
const keys = Object.keys(defaults) as (keyof TaskFilters)[]

function readFilters(): TaskFilters {
  const p = new URLSearchParams(window.location.search)
  const out = { ...defaults }
  for (const k of keys) out[k] = p.get(k) ?? defaults[k]
  return out
}

/** Current filter keys of the URL, for links that switch between Board and List. */
export function filterQuery(): Record<string, string> {
  const p = new URLSearchParams(window.location.search)
  const out: Record<string, string> = {}
  for (const k of keys) if (p.get(k)) out[k] = p.get(k) as string
  return out
}

export const isFiltering = (f: TaskFilters) => keys.some((k) => f[k] !== defaults[k])

export function applyFilters(tasks: TaskRow[], f: TaskFilters): TaskRow[] {
  const q = f.q.trim().toLowerCase()
  return tasks.filter((t) => {
    if (q && !`${t.key} ${t.title}`.toLowerCase().includes(q)) return false
    if (f.assignee === 'none' ? t.assignee_id !== null : f.assignee !== 'all' && t.assignee_id !== f.assignee) return false
    if (f.priority !== 'all' && t.priority !== f.priority) return false
    if (f.status !== 'all' && t.column_id !== f.status) return false
    if (f.label !== 'all' && !t.label_ids.includes(f.label)) return false
    return true
  })
}

/**
 * Board and list filters, kept in the URL query (?q=&assignee=&priority=&label=&status=) with a client-side
 * Inertia visit, so no request is made and opening a task or switching tabs keeps them.
 */
export function useTaskFilters() {
  const path = usePathname()
  const [filters, setFilters] = useState<TaskFilters>(readFilters)

  useEffect(() => {
    const p = new URLSearchParams(window.location.search)
    for (const k of keys) {
      if (filters[k] !== defaults[k]) p.set(k, filters[k])
      else p.delete(k)
    }
    const qs = p.toString()
    const url = qs ? `${path}?${qs}` : path
    if (url !== `${window.location.pathname}${window.location.search}`) {
      router.replace({ url, preserveScroll: true, preserveState: true })
    }
  }, [filters, path])

  return {
    filters,
    set: (patch: Partial<TaskFilters>) => setFilters((f) => ({ ...f, ...patch })),
    clear: () => setFilters(defaults),
    active: isFiltering(filters),
  }
}

export function FilterBar({
  state,
  withStatus,
  actions,
}: {
  state: ReturnType<typeof useTaskFilters>
  /** Adds a status filter (the list; the board already shows columns). */
  withStatus?: boolean
  actions?: ReactNode
}) {
  const { filters, set, clear, active } = state
  const { members, labels, columns } = useShared<ProjectScreenProps>()
  const { employee } = useAuth()
  const personName = usePersonName()
  const me = employee?.id
  const options = [...new Set([...members.map((m) => m.employee_id), ...(filters.assignee !== 'all' && filters.assignee !== 'none' ? [filters.assignee] : [])])]
  return (
    <TableToolbar
      search={filters.q}
      onSearchChange={(q) => set({ q })}
      searchPlaceholder="Search tasks"
      filters={
        <>
          {withStatus && (
            <Select
              aria-label="Status"
              className="w-36"
              value={filters.status}
              onValueChange={(status) => set({ status })}
              options={[{ value: 'all', label: 'All statuses' }, ...columns.map((c) => ({ value: c.id, label: c.name }))]}
            />
          )}
          <Select
            aria-label="Assignee"
            className="w-40"
            value={filters.assignee}
            onValueChange={(assignee) => set({ assignee })}
            options={[
              { value: 'all', label: 'Any assignee' },
              { value: 'none', label: 'Unassigned' },
              ...options.map((id) => ({ value: id, label: personName(id) })),
            ]}
          />
          <Select
            aria-label="Priority"
            className="w-36"
            value={filters.priority}
            onValueChange={(priority) => set({ priority })}
            options={[{ value: 'all', label: 'Any priority' }, ...priorityOrder.map((p) => ({ value: p, label: priorityLabels[p] }))]}
          />
          <Select
            aria-label="Label"
            className="w-36"
            value={filters.label}
            onValueChange={(label) => set({ label })}
            options={[{ value: 'all', label: 'Any label' }, ...labels.map((l) => ({ value: l.id, label: l.name }))]}
          />
          {me && (
            <Button
              variant={filters.assignee === me ? 'primary' : 'secondary'}
              aria-pressed={filters.assignee === me}
              onClick={() => set({ assignee: filters.assignee === me ? 'all' : me })}
            >
              My tasks
            </Button>
          )}
          {active && (
            <Button variant="ghost" size="sm" onClick={clear}>
              Clear filters
            </Button>
          )}
        </>
      }
      actions={actions}
    />
  )
}
