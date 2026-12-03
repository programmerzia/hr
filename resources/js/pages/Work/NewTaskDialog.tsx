import { useForm } from '@inertiajs/react'
import { useEffect, useRef, useState } from 'react'
import { Button, Checkbox, Dialog, Field, Input, NativeSelect, Textarea } from '../../components/ui'
import { useAuth, useShared } from '../../inertia/props'
import { cn } from '../../lib/cn'
import type { TaskPriority } from '../../types'
import { ColorDot, CountedField, errorFor } from './project/parts'
import { limits, parseDuration, priorityLabels, priorityOrder, usePersonName, type ProjectScreenProps } from './shared'

export function NewTaskDialog({ columnId, initialTitle = '', onClose }: { columnId?: string; initialTitle?: string; onClose: () => void }) {
  const { project, columns, members, assignees, labels } = useShared<ProjectScreenProps>()
  const { employee } = useAuth()
  const personName = usePersonName()
  const form = useForm({
    project_id: project.id,
    title: initialTitle,
    body_md: '',
    column_id: columnId ?? columns[1]?.id ?? columns[0]?.id ?? '',
    priority: 'medium' as TaskPriority,
    assignee_id: '',
    estimate: '',
    due_on: '',
    label_ids: [] as string[],
  })
  const [another, setAnother] = useState(false)
  const [estimateError, setEstimateError] = useState<string>()
  const titleRef = useRef<HTMLInputElement>(null)
  const { data } = form

  const memberIds = new Set(members.map((m) => m.employee_id))
  const memberPeople = assignees.filter((p) => memberIds.has(p.id))
  const others = assignees.filter((p) => !memberIds.has(p.id))
  const me = employee && assignees.some((p) => p.id === employee.id) ? employee.id : null
  const projectLabels = labels.filter((l) => l.project_id === null || l.project_id === project.id)

  useEffect(() => {
    titleRef.current?.focus()
  }, [])

  const submit = () => {
    form.clearErrors()
    setEstimateError(undefined)
    if (!data.title.trim()) return form.setError('title', 'Enter a title.')
    let minutes: number | null = null
    if (data.estimate.trim()) {
      minutes = parseDuration(data.estimate)
      if (minutes === null) return setEstimateError('Use a format like 1h 30m, 90m or 1.5.')
      if (minutes > limits.estimateHours * 60) return setEstimateError(`The estimate is at most ${limits.estimateHours.toLocaleString('en-US')} hours.`)
    }
    form.transform((d) => ({
      project_id: d.project_id,
      title: d.title.trim(),
      body_md: d.body_md || null,
      column_id: d.column_id,
      priority: d.priority,
      assignee_id: d.assignee_id || null,
      estimate_minutes: minutes,
      due_on: d.due_on || null,
      label_ids: d.label_ids,
      ...(another ? { stay: true } : {}),
    }))
    form.post(route('work.tasks.store'), {
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => {
        if (!another) return onClose()
        form.setData((d) => ({ ...d, title: '', body_md: '' }))
        titleRef.current?.focus()
      },
      onError: (e) => {
        // Errors without a field of their own (a column or label deleted meanwhile) show under the title.
        const shown = ['title', 'body_md', 'assignee_id', 'due_on', 'estimate_minutes']
        const other = Object.keys(e).find((k) => !shown.includes(k))
        if (other) form.setError('title', e[other as keyof typeof e] ?? 'The task was not created.')
      },
    })
  }

  const toggleLabel = (id: string) =>
    form.setData('label_ids', data.label_ids.includes(id) ? data.label_ids.filter((x) => x !== id) : [...data.label_ids, id])

  return (
    <Dialog
      open
      onOpenChange={(o) => !o && onClose()}
      title="Add task"
      description={`New task in ${project.name}`}
      className="max-w-lg"
      footer={
        <>
          <Checkbox label="Create another" checked={another} onCheckedChange={(v) => setAnother(v === true)} className="mr-auto" />
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="primary" onClick={submit} disabled={!data.title.trim() || form.processing}>
            Create task
          </Button>
        </>
      }
    >
      <form
        className="flex flex-col gap-4 pb-2"
        onSubmit={(e) => {
          e.preventDefault()
          submit()
        }}
      >
        <CountedField label="Title" required value={data.title} max={limits.title} error={form.errors.title}>
          {(p) => <Input {...p} ref={titleRef} value={data.title} maxLength={limits.title} onChange={(e) => form.setData('title', e.target.value)} />}
        </CountedField>
        <Field label="Description" error={form.errors.body_md}>
          <Textarea rows={3} maxLength={limits.body} value={data.body_md} onChange={(e) => form.setData('body_md', e.target.value)} />
        </Field>
        <div className="grid grid-cols-2 gap-4">
          <Field label="Status">
            <NativeSelect value={data.column_id} onChange={(e) => form.setData('column_id', e.target.value)}>
              {columns.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </NativeSelect>
          </Field>
          <Field label="Priority">
            <NativeSelect value={data.priority} onChange={(e) => form.setData('priority', e.target.value as TaskPriority)}>
              {[...priorityOrder].reverse().map((p) => (
                <option key={p} value={p}>
                  {priorityLabels[p]}
                </option>
              ))}
            </NativeSelect>
          </Field>
          <div className="flex flex-col gap-1.5">
            <Field
              label="Assignee"
              error={errorFor(form.errors, 'assignee_id')}
              hint={data.assignee_id && !memberIds.has(data.assignee_id) ? 'Not on this project yet. They are added as a member.' : undefined}
            >
              <NativeSelect value={data.assignee_id} onChange={(e) => form.setData('assignee_id', e.target.value)}>
                <option value="">Unassigned</option>
                <optgroup label="Project members">
                  {memberPeople.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name}
                    </option>
                  ))}
                </optgroup>
                {others.length > 0 && (
                  <optgroup label="Others (added to the project)">
                    {others.map((p) => (
                      <option key={p.id} value={p.id}>
                        {p.name}
                      </option>
                    ))}
                  </optgroup>
                )}
              </NativeSelect>
            </Field>
            {me && data.assignee_id !== me && (
              <button
                type="button"
                onClick={() => form.setData('assignee_id', me)}
                className="self-start rounded text-sm text-accent hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                aria-label={`Assign to me (${personName(me)})`}
              >
                Assign to me
              </button>
            )}
          </div>
          <Field label="Due date" error={form.errors.due_on}>
            <Input type="date" value={data.due_on} onChange={(e) => form.setData('due_on', e.target.value)} />
          </Field>
          <Field
            label="Estimate"
            error={estimateError ?? errorFor(form.errors, 'estimate_minutes')}
            hint="For example 1h 30m or 90m. Up to 1,000 hours."
            className="col-span-2"
          >
            <Input value={data.estimate} placeholder="1h 30m" onChange={(e) => form.setData('estimate', e.target.value)} />
          </Field>
        </div>
        {projectLabels.length > 0 && (
          <div className="flex flex-col gap-1.5">
            <span className="text-sm font-medium" id="new-task-labels">
              Labels
            </span>
            <div className="flex flex-wrap gap-1.5" role="group" aria-labelledby="new-task-labels">
              {projectLabels.map((l) => {
                const on = data.label_ids.includes(l.id)
                return (
                  <button
                    key={l.id}
                    type="button"
                    aria-pressed={on}
                    onClick={() => toggleLabel(l.id)}
                    className={cn(
                      'inline-flex h-6 items-center gap-1.5 rounded-full border px-2 text-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                      on ? 'border-accent bg-accent-soft font-medium text-accent' : 'border-border-strong bg-surface text-fg-muted hover:text-fg',
                    )}
                  >
                    <ColorDot color={l.color} className="size-1.5" />
                    {l.name}
                  </button>
                )
              })}
            </div>
          </div>
        )}
      </form>
    </Dialog>
  )
}
