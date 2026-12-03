import { Link, router, useForm } from '@inertiajs/react'
import { FolderKanban, Plus, X } from 'lucide-react'
import { useMemo, useState } from 'react'
import { EmptyTable } from '../../components/shared/EmptyTable'
import { PageHeader } from '../../components/shared/PageHeader'
import { PersonCell } from '../../components/shared/PersonCell'
import { StatusBadge } from '../../components/shared/StatusBadge'
import {
  Button,
  Dialog,
  Field,
  IconButton,
  Input,
  NativeSelect,
  Progress,
  Select,
  Table,
  TableFooter,
  TableToolbar,
  Tbody,
  Td,
  Textarea,
  Th,
  Thead,
  Tr,
} from '../../components/ui'
import { useAuth, useCan, useShared } from '../../inertia/props'
import { formatDate } from '../../lib/format'
import type { BillingType, ProjectRole } from '../../types'
import { CountedField, errorFor } from './project/parts'
import { AvatarStack, KEY_PATTERN, limits, suggestKey, todayIso, usePersonName, type ProjectsProps } from './shared'

const billingOptions: { value: BillingType; label: string }[] = [
  { value: 'internal', label: 'Internal' },
  { value: 'retainer', label: 'Retainer' },
  { value: 'hourly', label: 'Hourly' },
  { value: 'fixed', label: 'Fixed price' },
]

export default function ProjectsPage() {
  const { projects, can_create: canCreate } = useShared<ProjectsProps>()
  const personName = usePersonName()
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('active')
  const [creating, setCreating] = useState(false)
  const filtering = search !== '' || status !== 'active'

  const rows = useMemo(() => {
    const q = search.trim().toLowerCase()
    return projects.filter((p) => {
      if (status !== 'all' && p.status !== status) return false
      if (!q) return true
      return `${p.key} ${p.name} ${p.client_name ?? ''}`.toLowerCase().includes(q)
    })
  }, [projects, search, status])

  return (
    <div className="mx-auto max-w-content">
      <PageHeader
        title="Projects"
        actions={
          canCreate && (
            <Button variant="primary" icon={<Plus size={16} />} onClick={() => setCreating(true)}>
              New project
            </Button>
          )
        }
      />
      <TableToolbar
        search={search}
        onSearchChange={setSearch}
        searchPlaceholder="Search projects"
        filters={
          <>
            <Select
              aria-label="Status"
              className="w-36"
              value={status}
              onValueChange={setStatus}
              options={[
                { value: 'active', label: 'Active' },
                { value: 'paused', label: 'Paused' },
                { value: 'done', label: 'Done' },
                { value: 'all', label: 'All statuses' },
              ]}
            />
            {filtering && (
              <Button
                variant="ghost"
                size="sm"
                onClick={() => {
                  setSearch('')
                  setStatus('active')
                }}
              >
                Clear
              </Button>
            )}
          </>
        }
      />
      {rows.length === 0 ? (
        <EmptyTable
          icon={FolderKanban}
          title="No projects found"
          description={
            filtering
              ? 'Try a different search or status.'
              : projects.length > 0
                ? 'No active projects. Choose another status to see the rest.'
                : 'You are not a member of any project yet.'
          }
        />
      ) : (
        <Table>
          <Thead>
            <tr>
              <Th>Key</Th>
              <Th>Name</Th>
              <Th>Client</Th>
              <Th>Lead</Th>
              <Th>Members</Th>
              <Th className="min-w-36">Progress</Th>
              <Th numeric>Overdue</Th>
              <Th>Due</Th>
              <Th>Status</Th>
            </tr>
          </Thead>
          <Tbody>
            {rows.map((p) => {
              const total = p.open_tasks + p.done_tasks
              const late = !!p.due_on && p.due_on < todayIso() && p.status === 'active'
              return (
                <Tr key={p.id} className="cursor-pointer" onClick={() => router.get(route('work.board', p.key))}>
                  <Td className="font-mono">{p.key}</Td>
                  <Td>
                    <Link href={route('work.board', p.key)} className="font-medium hover:underline" onClick={(e) => e.stopPropagation()}>
                      {p.name}
                    </Link>
                  </Td>
                  <Td className="text-fg-muted">{p.client_name ?? 'Internal'}</Td>
                  <Td>
                    <PersonCell name={personName(p.lead_employee_id)} />
                  </Td>
                  <Td>
                    <AvatarStack ids={p.member_ids} />
                  </Td>
                  <Td>
                    {total === 0 ? (
                      <span className="text-fg-subtle">No tasks</span>
                    ) : (
                      <div className="flex items-center gap-2">
                        <Progress value={p.done_tasks} max={total} tone="success" className="w-20" aria-label={`${p.name}: ${p.done_tasks} of ${total} tasks done`} />
                        <span className="num text-xs text-fg-muted">
                          {p.done_tasks} of {total}
                        </span>
                      </div>
                    )}
                  </Td>
                  <Td numeric className={p.overdue_tasks > 0 ? 'font-medium text-danger' : 'text-fg-subtle'}>
                    {p.overdue_tasks || '-'}
                  </Td>
                  <Td className={late ? 'text-danger' : 'text-fg-muted'}>{p.due_on ? formatDate(p.due_on) : ''}</Td>
                  <Td>
                    <StatusBadge status={p.status} />
                  </Td>
                </Tr>
              )
            })}
          </Tbody>
        </Table>
      )}
      <TableFooter count={rows.length} noun={rows.length === 1 ? 'project' : 'projects'} />
      {creating && <NewProjectDialog onClose={() => setCreating(false)} />}
    </div>
  )
}

interface Pick {
  id: string
  role: ProjectRole
}

function NewProjectDialog({ onClose }: { onClose: () => void }) {
  const { employee } = useAuth()
  const seesAll = useCan('view_company')
  const { clients, lead_options: leads, staff, taken_keys: taken } = useShared<ProjectsProps>()
  const personName = usePersonName()
  const [keyEdited, setKeyEdited] = useState(false)
  const [people, setPeople] = useState<Pick[]>([])
  const [adding, setAdding] = useState('')
  const form = useForm({
    name: '',
    key: '',
    description: '',
    billing_type: 'internal' as BillingType,
    client_id: '',
    lead_employee_id: employee?.id ?? '',
    due_on: '',
  })
  const { data, errors } = form
  const shownKey = data.key || 'KEY'

  const setName = (name: string) => {
    form.clearErrors('name')
    form.setData((d) => ({ ...d, name, key: keyEdited ? d.key : suggestKey(name, taken) }))
  }
  const setKey = (raw: string) => {
    form.clearErrors('key')
    setKeyEdited(true)
    form.setData('key', raw.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, limits.key))
  }
  const available = staff.filter((s) => s.id !== data.lead_employee_id && !people.some((p) => p.id === s.id))

  const submit = () => {
    const k = data.key.trim().toUpperCase()
    form.clearErrors()
    if (!data.name.trim()) return form.setError('name', 'Enter a project name.')
    if (!KEY_PATTERN.test(k)) return form.setError('key', 'Use 2 to 10 letters or digits, starting with a letter.')
    if (taken.includes(k)) return form.setError('key', 'That key is already used. Choose another.')
    if (data.billing_type !== 'internal' && !data.client_id) return form.setError('client_id', 'Choose a client for billable projects.')
    if (!data.lead_employee_id) return form.setError('lead_employee_id', 'Choose a project lead.')
    form.transform((d) => ({
      ...d,
      name: d.name.trim(),
      key: k,
      description: d.description || null,
      client_id: d.billing_type === 'internal' ? null : d.client_id,
      due_on: d.due_on || null,
      member_ids: people.filter((p) => p.role === 'member').map((p) => p.id),
      manager_ids: people.filter((p) => p.role === 'manager').map((p) => p.id),
    }))
    form.post(route('work.projects.store'), { onSuccess: onClose })
  }

  return (
    <Dialog
      open
      onOpenChange={(o) => !o && onClose()}
      title="New project"
      className="max-w-lg"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="primary" onClick={submit} disabled={!data.name.trim() || !data.key.trim() || form.processing}>
            Create project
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
        <CountedField label="Name" required value={data.name} max={limits.projectName} error={errors.name}>
          {(p) => <Input {...p} value={data.name} maxLength={limits.projectName} onChange={(e) => setName(e.target.value)} autoFocus />}
        </CountedField>
        <Field
          label="Key"
          required
          error={errors.key}
          hint={`Short code in front of task numbers: ${shownKey}-1, ${shownKey}-2. 2 to 10 letters or digits. Cannot be changed later.`}
        >
          <Input value={data.key} maxLength={limits.key} onChange={(e) => setKey(e.target.value)} className="font-mono uppercase" />
        </Field>
        <Field label="Description" error={errors.description}>
          <Textarea rows={3} maxLength={limits.body} value={data.description} onChange={(e) => form.setData('description', e.target.value)} />
        </Field>
        <div className="grid grid-cols-2 gap-4">
          <Field label="Billing type" error={errors.billing_type}>
            <NativeSelect value={data.billing_type} onChange={(e) => form.setData('billing_type', e.target.value as BillingType)}>
              {billingOptions.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </NativeSelect>
          </Field>
          {data.billing_type !== 'internal' && (
            <Field label="Client" required error={errors.client_id}>
              <NativeSelect value={data.client_id} onChange={(e) => form.setData('client_id', e.target.value)}>
                <option value="">Select a client</option>
                {clients.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.name}
                  </option>
                ))}
              </NativeSelect>
            </Field>
          )}
          {seesAll && (
            <Field label="Lead" required error={errors.lead_employee_id}>
              <NativeSelect value={data.lead_employee_id} onChange={(e) => form.setData('lead_employee_id', e.target.value)}>
                {!data.lead_employee_id && <option value="">Select a lead</option>}
                {leads.map((e) => (
                  <option key={e.id} value={e.id}>
                    {e.name}
                  </option>
                ))}
              </NativeSelect>
            </Field>
          )}
          <Field label="Due date" error={errors.due_on}>
            <Input type="date" value={data.due_on} onChange={(e) => form.setData('due_on', e.target.value)} />
          </Field>
        </div>
        <section className="flex flex-col gap-2" aria-label="People">
          <div>
            <h3 className="text-sm font-medium">People</h3>
            <p className="text-xs text-fg-muted">The lead is always on the project. Managers can edit the project, its people and columns.</p>
          </div>
          {people.length > 0 && (
            <ul className="flex flex-col gap-1">
              {people.map((p) => (
                <li key={p.id} className="flex items-center justify-between gap-2">
                  <PersonCell name={personName(p.id)} />
                  <div className="flex items-center gap-1">
                    <NativeSelect
                      aria-label={`Role of ${personName(p.id)}`}
                      value={p.role}
                      className="h-8 w-32"
                      onChange={(e) => setPeople((l) => l.map((x) => (x.id === p.id ? { ...x, role: e.target.value as ProjectRole } : x)))}
                    >
                      <option value="member">Member</option>
                      <option value="manager">Manager</option>
                    </NativeSelect>
                    <IconButton label={`Remove ${personName(p.id)}`} size="sm" onClick={() => setPeople((l) => l.filter((x) => x.id !== p.id))}>
                      <X size={14} />
                    </IconButton>
                  </div>
                </li>
              ))}
            </ul>
          )}
          <div className="flex gap-2">
            <NativeSelect
              aria-label="Add person"
              value={adding}
              onChange={(e) => {
                if (e.target.value) setPeople((l) => [...l, { id: e.target.value, role: 'member' }])
                setAdding('')
              }}
            >
              <option value="">Add a person</option>
              {available.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </NativeSelect>
          </div>
          {errorFor(errors, 'member_ids', 'manager_ids') && <p className="text-xs text-danger">{errorFor(errors, 'member_ids', 'manager_ids')}</p>}
        </section>
      </form>
    </Dialog>
  )
}
