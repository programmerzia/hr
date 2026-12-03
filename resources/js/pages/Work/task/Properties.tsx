import { Check } from 'lucide-react'
import { Field, Input, Select, type SelectOption } from '../../../components/ui'
import { useShared } from '../../../inertia/props'
import { cn } from '../../../lib/cn'
import type { TaskPriority } from '../../../types'
import { durationText, limits, parseDuration, priorityLabels, priorityOrder } from '../shared'
import { EditableText } from './EditableText'
import { useTaskCtx } from './context'

const priorityOptions: SelectOption[] = [...priorityOrder].reverse().map((p) => ({ value: p, label: priorityLabels[p] }))

/** Status, priority, assignee, due date, estimate, reporter and labels. */
export function Properties() {
  const { task, canEdit, send, errors, actorName } = useTaskCtx()
  const myId = useShared().auth?.employee?.id ?? null
  const patch = (data: Record<string, unknown>) => send('patch', route('work.tasks.update', task.id), data)
  const memberIds = new Set(task.member_ids)

  const everyone = task.assignees ?? []
  const members = everyone.filter((p) => memberIds.has(p.id))
  const others = everyone.filter((p) => !memberIds.has(p.id))
  const assigneeOptions: SelectOption[] = [
    { value: 'none', label: 'Unassigned' },
    ...members.map((p) => ({ value: p.id, label: p.name })),
    ...others.map((p) => ({ value: p.id, label: p.name })),
  ]
  if (task.assignee_id && !everyone.some((p) => p.id === task.assignee_id))
    assigneeOptions.push({ value: task.assignee_id, label: actorName(task.assignee_id) })
  const canAssignToMe = canEdit && myId !== null && task.assignee_id !== myId && everyone.some((p) => p.id === myId)

  const labelIds = new Set(task.label_ids)

  return (
    <div className="flex flex-col gap-3">
      <Field label="Status" error={errors.column_id}>
        <Select
          value={task.column_id}
          disabled={!canEdit}
          onValueChange={(v) => send('post', route('work.tasks.move', task.id), { column_id: v })}
          options={task.columns.map((c) => ({ value: c.id, label: c.name }))}
        />
      </Field>
      <Field label="Priority" error={errors.priority}>
        <Select
          value={task.priority}
          disabled={!canEdit}
          onValueChange={(v) => patch({ priority: v as TaskPriority })}
          options={priorityOptions}
        />
      </Field>
      <div className="flex flex-col gap-1">
        <Field
          label="Assignee"
          error={errors.assignee_id}
          hint={others.length > 0 ? 'People outside the project are added to it.' : undefined}
        >
          <Select
            value={task.assignee_id ?? 'none'}
            disabled={!canEdit}
            onValueChange={(v) => patch({ assignee_id: v === 'none' ? null : v })}
            options={assigneeOptions}
          />
        </Field>
        {canAssignToMe && (
          <button
            type="button"
            onClick={() => patch({ assignee_id: myId })}
            className="self-start rounded text-sm text-accent hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
          >
            Assign to me
          </button>
        )}
      </div>
      <Field label="Due date" error={errors.due_on}>
        <Input
          type="date"
          value={task.due_on ?? ''}
          disabled={!canEdit}
          onChange={(e) => patch({ due_on: e.target.value || null })}
        />
      </Field>
      <EditableText
        label="Estimate"
        hint="For example 8h, 1h 30m, 90m or 1.5"
        value={durationText(task.estimate_minutes)}
        disabled={!canEdit}
        maxLength={20}
        placeholder="No estimate"
        inputMode="text"
        serverError={errors.estimate_minutes}
        onCommit={(draft) => {
          const text = draft.trim()
          if (text === '') {
            if (task.estimate_minutes === null) return null
            patch({ estimate_minutes: null })
            return { draft: '' }
          }
          const minutes = parseDuration(text)
          if (minutes === null) return { error: 'Use a format like 8h, 1h 30m, 90m or 1.5.' }
          if (minutes > limits.estimateHours * 60) return { error: `At most ${limits.estimateHours.toLocaleString('en-US')} hours.` }
          if (minutes !== task.estimate_minutes) patch({ estimate_minutes: minutes })
          return { draft: durationText(minutes) }
        }}
      />
      <div className="flex flex-col gap-1.5">
        <span className="text-sm font-medium">Reporter</span>
        <p className="text-base">{actorName(task.reporter_id)}</p>
      </div>
      <div className="flex flex-col gap-1.5" role="group" aria-label="Labels">
        <span className="text-sm font-medium">Labels</span>
        {task.labels.length === 0 && <p className="text-sm text-fg-muted">No labels in this project.</p>}
        <div className="flex flex-wrap gap-1.5">
          {task.labels.map((l) => {
            const on = labelIds.has(l.id)
            return (
              <button
                key={l.id}
                type="button"
                disabled={!canEdit}
                aria-pressed={on}
                onClick={() => patch({ label_ids: on ? [...labelIds].filter((x) => x !== l.id) : [...labelIds, l.id] })}
                className={cn(
                  'inline-flex h-6 items-center gap-1 rounded border px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring/40 disabled:opacity-60',
                  on ? 'border-accent bg-accent-soft text-accent' : 'border-border-strong text-fg-muted hover:text-fg',
                )}
              >
                {on && <Check size={12} />}
                {l.name}
              </button>
            )
          })}
        </div>
        {errors.label_ids && <p className="text-xs text-danger">{errors.label_ids}</p>}
      </div>
    </div>
  )
}

