import { Pencil } from 'lucide-react'
import { useEffect, useState } from 'react'
import { Button, IconButton, Textarea } from '../../../components/ui'
import { limits, Markdown } from '../shared'
import { revertOnEscape, useTaskCtx } from './context'

export function Description() {
  const { task, canEdit, send, errors, setDirty } = useTaskCtx()
  const [editing, setEditing] = useState(false)
  const [body, setBody] = useState(task.body_md)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    setDirty('description', editing && body !== task.body_md)
    return () => setDirty('description', false)
  }, [editing, body, task.body_md, setDirty])

  const cancel = () => {
    setBody(task.body_md)
    setEditing(false)
  }
  const save = async () => {
    if (body === task.body_md) return setEditing(false)
    setBusy(true)
    const ok = await send('patch', route('work.tasks.update', task.id), { body_md: body })
    setBusy(false)
    if (ok) setEditing(false)
  }

  return (
    <section aria-label="Description" className="flex flex-col gap-2">
      <div className="flex items-center justify-between">
        <h3 className="text-lg font-semibold">Description</h3>
        {canEdit && !editing && (
          <IconButton
            label="Edit description"
            size="sm"
            onClick={() => {
              setBody(task.body_md)
              setEditing(true)
            }}
          >
            <Pencil size={14} />
          </IconButton>
        )}
      </div>
      {editing ? (
        <div className="flex flex-col gap-2">
          <Textarea
            aria-label="Description"
            ref={revertOnEscape(cancel)}
            rows={8}
            maxLength={limits.body}
            value={body}
            autoFocus
            aria-invalid={errors.body_md ? true : undefined}
            onChange={(e) => setBody(e.target.value)}
            placeholder="Supports paragraphs, - lists, `code` and **bold**."
          />
          {errors.body_md && <p className="text-xs text-danger">{errors.body_md}</p>}
          <div className="flex justify-end gap-2">
            <Button variant="ghost" size="sm" onClick={cancel}>
              Cancel
            </Button>
            <Button variant="primary" size="sm" loading={busy} onClick={() => void save()}>
              Save
            </Button>
          </div>
        </div>
      ) : task.body_md.trim() ? (
        <Markdown source={task.body_md} />
      ) : (
        <p className="text-sm text-fg-muted">No description.</p>
      )}
    </section>
  )
}
