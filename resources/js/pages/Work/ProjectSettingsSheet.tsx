import { router, useForm } from '@inertiajs/react'
import { ArrowDown, ArrowUp, Plus, Trash2, X } from 'lucide-react'
import { useState } from 'react'
import { ConfirmDialog } from '../../components/shared/ConfirmDialog'
import { PersonCell } from '../../components/shared/PersonCell'
import { Badge, Button, Checkbox, Dialog, Field, IconButton, Input, NativeSelect, Sheet, Textarea } from '../../components/ui'
import { useShared } from '../../inertia/props'
import type { BillingType, BoardColumn, Label, ProjectRole, ProjectStatus } from '../../types'
import { ColorDot, labelColors, errorFor } from './project/parts'
import { limits, usePersonName, type ProjectScreenProps } from './shared'

const keep = { preserveScroll: true, preserveState: true } as const

const billing: { value: BillingType; label: string }[] = [
  { value: 'internal', label: 'Internal' },
  { value: 'retainer', label: 'Retainer' },
  { value: 'hourly', label: 'Hourly' },
  { value: 'fixed', label: 'Fixed price' },
]

const heading = 'text-lg font-semibold'

export function ProjectSettingsSheet({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
  const { project, can_manage: canManage } = useShared<ProjectScreenProps>()
  const lead = usePersonName()(project.lead_employee_id)
  return (
    <Sheet open={open} onOpenChange={onOpenChange} title="Project settings" description={`${project.key} / ${project.name}`}>
      <div className="flex flex-col gap-8 p-4">
        {!canManage && (
          <p className="rounded-md bg-surface-2 px-3 py-2 text-sm text-fg-muted">
            Only the project lead ({lead}), project managers, HR and management can change these settings.
          </p>
        )}
        <DetailsSection />
        <PeopleSection />
        <ColumnsSection />
        <LabelsSection />
      </div>
    </Sheet>
  )
}

function DetailsSection() {
  const { project, clients, can_manage: canManage } = useShared<ProjectScreenProps>()
  const { people, assignees } = useShared<ProjectScreenProps>()
  const leads = assignees.length ? assignees : people
  const form = useForm({
    name: project.name,
    description: project.description ?? '',
    status: project.status as ProjectStatus,
    lead_employee_id: project.lead_employee_id,
    billing_type: project.billing_type,
    client_id: project.client_id ?? '',
    start_on: project.start_on ?? '',
    due_on: project.due_on ?? '',
  })
  const { data, errors } = form
  const save = () => {
    form.clearErrors()
    if (!data.name.trim()) return form.setError('name', 'Enter a project name.')
    if (data.billing_type !== 'internal' && !data.client_id) return form.setError('client_id', 'Choose a client for billable projects.')
    form.transform((d) => ({
      ...d,
      name: d.name.trim(),
      description: d.description || null,
      client_id: d.billing_type === 'internal' ? null : d.client_id,
      start_on: d.start_on || null,
      due_on: d.due_on || null,
    }))
    form.patch(route('work.projects.update', project.key), { ...keep, onSuccess: () => form.setDefaults() })
  }
  const ro = !canManage
  return (
    <section className="flex flex-col gap-3" aria-label="Details">
      <h3 className={heading}>Details</h3>
      <Field label="Name" error={errors.name}>
        <Input value={data.name} maxLength={limits.projectName} disabled={ro} onChange={(e) => form.setData('name', e.target.value)} />
      </Field>
      <Field label="Key" hint="Cannot be changed.">
        <Input value={project.key} readOnly disabled className="font-mono" />
      </Field>
      <Field label="Description" error={errors.description}>
        <Textarea rows={3} maxLength={limits.body} value={data.description} disabled={ro} onChange={(e) => form.setData('description', e.target.value)} />
      </Field>
      <div className="grid grid-cols-2 gap-3">
        <Field label="Status" error={errors.status}>
          <NativeSelect value={data.status} disabled={ro} onChange={(e) => form.setData('status', e.target.value as ProjectStatus)}>
            <option value="active">Active</option>
            <option value="paused">Paused</option>
            <option value="done">Done</option>
          </NativeSelect>
        </Field>
        <Field label="Lead" error={errors.lead_employee_id}>
          <NativeSelect value={data.lead_employee_id} disabled={ro} onChange={(e) => form.setData('lead_employee_id', e.target.value)}>
            {leads.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name}
              </option>
            ))}
          </NativeSelect>
        </Field>
        <Field label="Billing type" error={errors.billing_type}>
          <NativeSelect value={data.billing_type} disabled={ro} onChange={(e) => form.setData('billing_type', e.target.value as BillingType)}>
            {billing.map((o) => (
              <option key={o.value} value={o.value}>
                {o.label}
              </option>
            ))}
          </NativeSelect>
        </Field>
        {data.billing_type !== 'internal' && (
          <Field label="Client" error={errors.client_id}>
            <NativeSelect value={data.client_id} disabled={ro} onChange={(e) => form.setData('client_id', e.target.value)}>
              <option value="">Select a client</option>
              {clients.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </NativeSelect>
          </Field>
        )}
        <Field label="Start date" error={errors.start_on}>
          <Input type="date" value={data.start_on} disabled={ro} onChange={(e) => form.setData('start_on', e.target.value)} />
        </Field>
        <Field label="Due date" error={errors.due_on}>
          <Input type="date" value={data.due_on} disabled={ro} onChange={(e) => form.setData('due_on', e.target.value)} />
        </Field>
      </div>
      {canManage && (
        <div className="flex justify-end">
          <Button variant="primary" onClick={save} loading={form.processing} disabled={!form.isDirty}>
            Save details
          </Button>
        </div>
      )}
    </section>
  )
}

function PeopleSection() {
  const { project, members, candidates, can_manage: canManage } = useShared<ProjectScreenProps>()
  const personName = usePersonName()
  const [newMember, setNewMember] = useState('')
  const [newRole, setNewRole] = useState<ProjectRole>('member')
  const [removing, setRemoving] = useState<string | null>(null)
  const [error, setError] = useState<string>()
  const onError = (e: Record<string, string>) => setError(errorFor(e, 'role', 'employee_id') ?? Object.values(e)[0] ?? 'That did not work.')

  return (
    <section className="flex flex-col gap-2" aria-label="People">
      <h3 className={heading}>People</h3>
      <ul className="flex flex-col">
        {members.map((m) => {
          const isLead = m.employee_id === project.lead_employee_id
          const name = personName(m.employee_id)
          return (
            <li key={m.employee_id} className="flex min-h-9 items-center justify-between gap-2">
              <PersonCell name={name} subtitle={isLead ? 'Lead' : undefined} />
              <div className="flex items-center gap-1">
                {isLead ? (
                  <Badge>Manager</Badge>
                ) : canManage ? (
                  <>
                    <NativeSelect
                      aria-label={`Role of ${name}`}
                      value={m.role}
                      className="h-8 w-32"
                      onChange={(e) => {
                        setError(undefined)
                        router.patch(route('work.projects.members.update', [project.key, m.employee_id]), { role: e.target.value }, { ...keep, onError })
                      }}
                    >
                      <option value="member">Member</option>
                      <option value="manager">Manager</option>
                    </NativeSelect>
                    <IconButton label={`Remove ${name}`} size="sm" onClick={() => setRemoving(m.employee_id)}>
                      <X size={14} />
                    </IconButton>
                  </>
                ) : (
                  <span className="text-sm text-fg-muted">{m.role === 'manager' ? 'Manager' : 'Member'}</span>
                )}
              </div>
            </li>
          )
        })}
      </ul>
      {error && <p className="text-xs text-danger">{error}</p>}
      {canManage && (
        <div className="flex gap-2">
          <NativeSelect aria-label="Add person" value={newMember} onChange={(e) => setNewMember(e.target.value)}>
            <option value="">Select a person</option>
            {candidates.map((e) => (
              <option key={e.id} value={e.id}>
                {e.name}
              </option>
            ))}
          </NativeSelect>
          <NativeSelect aria-label="Role for the new person" value={newRole} className="w-32" onChange={(e) => setNewRole(e.target.value as ProjectRole)}>
            <option value="member">Member</option>
            <option value="manager">Manager</option>
          </NativeSelect>
          <Button
            disabled={!newMember}
            onClick={() => {
              setError(undefined)
              router.post(route('work.projects.members.add', project.key), { employee_id: newMember, role: newRole }, { ...keep, onError })
              setNewMember('')
            }}
          >
            Add
          </Button>
        </div>
      )}
      {canManage && <p className="text-xs text-fg-muted">Managers can edit the project, its people and columns.</p>}
      <ConfirmDialog
        open={removing !== null}
        onOpenChange={(o) => !o && setRemoving(null)}
        title="Remove from project"
        description={`${removing ? personName(removing) : ''} loses access to ${project.name}. Their tasks in this project become unassigned.`}
        confirmLabel="Remove"
        destructive
        onConfirm={() => {
          if (removing) router.delete(route('work.projects.members.remove', [project.key, removing]), { ...keep, onError })
          setRemoving(null)
        }}
      />
    </section>
  )
}

function ColumnsSection() {
  const { project, columns, tasks, can_manage: canManage } = useShared<ProjectScreenProps>()
  const [newColumn, setNewColumn] = useState('')
  const [deleting, setDeleting] = useState<BoardColumn | null>(null)
  const [error, setError] = useState<string>()
  const onError = (e: Record<string, string>) => setError(Object.values(e)[0] ?? 'That did not work.')

  const move = (index: number, delta: number) => {
    const ids = columns.map((c) => c.id)
    const [item] = ids.splice(index, 1)
    ids.splice(index + delta, 0, item)
    router.post(route('work.projects.columns.reorder', project.key), { ids }, keep)
  }
  // A project keeps at least one open and one done column.
  const canDelete = (c: BoardColumn) => columns.filter((x) => x.id !== c.id && x.is_done === c.is_done).length > 0

  return (
    <section className="flex flex-col gap-2" aria-label="Columns">
      <h3 className={heading}>Columns</h3>
      <ul className="flex flex-col gap-1.5">
        {columns.map((c, i) => (
          <li key={c.id} className="flex items-center gap-1">
            <Input
              aria-label={`Column ${i + 1} name`}
              defaultValue={c.name}
              maxLength={limits.column}
              disabled={!canManage}
              onBlur={(e) => {
                const v = e.target.value.trim()
                if (v && v !== c.name) router.patch(route('work.columns.update', c.id), { name: v }, { ...keep, onError })
                else e.target.value = c.name
              }}
            />
            <Checkbox
              aria-label={`${c.name} is a done column`}
              title="Done column: tasks here count as finished"
              checked={c.is_done}
              disabled={!canManage || (c.is_done && columns.filter((x) => x.is_done).length === 1)}
              onCheckedChange={(v) => router.patch(route('work.columns.update', c.id), { is_done: v === true }, { ...keep, onError })}
              className="mx-1.5"
            />
            <span className="w-9 text-xs text-fg-muted">Done</span>
            {canManage && (
              <>
                <IconButton label={`Move ${c.name} up`} size="sm" disabled={i === 0} onClick={() => move(i, -1)}>
                  <ArrowUp size={14} />
                </IconButton>
                <IconButton label={`Move ${c.name} down`} size="sm" disabled={i === columns.length - 1} onClick={() => move(i, 1)}>
                  <ArrowDown size={14} />
                </IconButton>
                <IconButton
                  label={`Delete ${c.name}`}
                  size="sm"
                  disabled={!canDelete(c)}
                  title={canDelete(c) ? undefined : 'A project keeps at least one open and one done column'}
                  onClick={() => setDeleting(c)}
                >
                  <Trash2 size={14} />
                </IconButton>
              </>
            )}
          </li>
        ))}
      </ul>
      {error && <p className="text-xs text-danger">{error}</p>}
      {canManage && (
        <form
          className="flex gap-2"
          onSubmit={(e) => {
            e.preventDefault()
            if (!newColumn.trim()) return
            router.post(route('work.projects.columns.add', project.key), { name: newColumn.trim() }, { ...keep, onError })
            setNewColumn('')
          }}
        >
          <Input aria-label="New column name" placeholder="New column" maxLength={limits.column} value={newColumn} onChange={(e) => setNewColumn(e.target.value)} />
          <Button type="submit" icon={<Plus size={16} />} disabled={!newColumn.trim()}>
            Add
          </Button>
        </form>
      )}
      {deleting && (
        <DeleteColumnDialog
          column={deleting}
          count={tasks.filter((t) => t.column_id === deleting.id).length}
          others={columns.filter((c) => c.id !== deleting.id)}
          onClose={() => setDeleting(null)}
          onError={onError}
        />
      )}
    </section>
  )
}

function DeleteColumnDialog({
  column,
  count,
  others,
  onClose,
  onError,
}: {
  column: BoardColumn
  count: number
  others: BoardColumn[]
  onClose: () => void
  onError: (e: Record<string, string>) => void
}) {
  // Same kind of column first, so open tasks do not land in a done column by accident.
  const sorted = [...others].sort((a, b) => Number(b.is_done === column.is_done) - Number(a.is_done === column.is_done))
  const [target, setTarget] = useState(sorted[0]?.id ?? '')
  return (
    <Dialog
      open
      onOpenChange={(o) => !o && onClose()}
      title={`Delete ${column.name}`}
      description={count > 0 ? `${count} ${count === 1 ? 'task' : 'tasks'} in this column will move.` : 'This column has no tasks.'}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button
            variant="danger"
            disabled={!target}
            onClick={() => {
              router.delete(route('work.columns.destroy', column.id), { data: { move_to: target }, preserveScroll: true, preserveState: true, onError })
              onClose()
            }}
          >
            Delete column
          </Button>
        </>
      }
    >
      <Field label="Move its tasks to">
        <NativeSelect value={target} onChange={(e) => setTarget(e.target.value)}>
          {sorted.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
              {c.is_done ? ' (done)' : ''}
            </option>
          ))}
        </NativeSelect>
      </Field>
    </Dialog>
  )
}

function LabelsSection() {
  const { project, labels, can_manage: canManage } = useShared<ProjectScreenProps>()
  const own = labels.filter((l) => l.project_id === project.id)
  const shared = labels.filter((l) => l.project_id === null)
  const [name, setName] = useState('')
  const [color, setColor] = useState<Label['color']>('accent')
  const [error, setError] = useState<string>()

  return (
    <section className="flex flex-col gap-2" aria-label="Labels">
      <h3 className={heading}>Labels</h3>
      {own.length === 0 ? (
        <p className="text-sm text-fg-muted">No project labels yet.</p>
      ) : (
        <ul className="flex flex-col">
          {own.map((l) => (
            <li key={l.id} className="flex h-9 items-center justify-between gap-2">
              <span className="flex items-center gap-2 text-sm">
                <ColorDot color={l.color} />
                {l.name}
              </span>
              {canManage && (
                <IconButton label={`Delete label ${l.name}`} size="sm" onClick={() => router.delete(route('work.labels.destroy', l.id), keep)}>
                  <Trash2 size={14} />
                </IconButton>
              )}
            </li>
          ))}
        </ul>
      )}
      {canManage && (
        <form
          className="flex gap-2"
          onSubmit={(e) => {
            e.preventDefault()
            if (!name.trim()) return
            setError(undefined)
            router.post(
              route('work.projects.labels.store', project.key),
              { name: name.trim(), color },
              { ...keep, onSuccess: () => setName(''), onError: (er) => setError(Object.values(er)[0]) },
            )
          }}
        >
          <Input aria-label="New label name" placeholder="New label" maxLength={limits.label} value={name} onChange={(e) => setName(e.target.value)} />
          <NativeSelect aria-label="Label color" value={color} className="w-28" onChange={(e) => setColor(e.target.value as Label['color'])}>
            {labelColors.map((c) => (
              <option key={c.value} value={c.value}>
                {c.label}
              </option>
            ))}
          </NativeSelect>
          <Button type="submit" icon={<Plus size={16} />} disabled={!name.trim()}>
            Add
          </Button>
        </form>
      )}
      {error && <p className="text-xs text-danger">{error}</p>}
      {shared.length > 0 && (
        <div className="mt-2">
          <p className="mb-1 text-sm font-medium">Shared labels</p>
          <p className="mb-1.5 text-xs text-fg-muted">Used in every project. Only HR and management change these.</p>
          <ul className="flex flex-wrap gap-x-4 gap-y-1">
            {shared.map((l) => (
              <li key={l.id} className="flex items-center gap-1.5 text-sm text-fg-muted">
                <ColorDot color={l.color} />
                {l.name}
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  )
}
