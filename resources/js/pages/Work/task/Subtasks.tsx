import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Button, Checkbox, IconButton, Input, Progress } from '../../../components/ui'
import { cn } from '../../../lib/cn'
import { limits } from '../shared'
import { EditableText } from './EditableText'
import { revertOnEscape, useTaskCtx } from './context'

export function Subtasks() {
  const { task, canEdit, send, ask, errors } = useTaskCtx()
  const [title, setTitle] = useState('')
  const subs = [...task.subtasks].sort((a, b) => a.position - b.position)
  const done = subs.filter((x) => x.done).length

  const add = () => {
    const text = title.trim()
    if (!text) return
    void send('post', route('work.tasks.subtasks.store', task.id), { title: text })
    setTitle('')
  }

  return (
    <section aria-label="Subtasks" className="flex flex-col gap-2">
      <h3 className="text-lg font-semibold">
        Subtasks {subs.length > 0 && <span className="num font-normal text-fg-muted">{done}/{subs.length}</span>}
      </h3>
      {subs.length > 0 && (
        <Progress value={done} max={subs.length} tone={done === subs.length ? 'success' : 'accent'} aria-label="Subtasks done" />
      )}
      {subs.length === 0 && <p className="text-sm text-fg-muted">No subtasks.</p>}
      <ul className="flex flex-col gap-0.5">
        {subs.map((x) => (
          <li key={x.id} className="flex items-center gap-2">
            <Checkbox
              aria-label={`Done: ${x.title}`}
              checked={x.done}
              disabled={!canEdit}
              onCheckedChange={() => send('post', route('work.subtasks.toggle', x.id))}
            />
            <div className="min-w-0 flex-1">
              {canEdit ? (
                <EditableText
                  aria-label={`Rename subtask ${x.title}`}
                  value={x.title}
                  maxLength={limits.title}
                  className={cn('h-7 border-transparent px-1 hover:border-border-strong', x.done && 'text-fg-muted line-through')}
                  onCommit={(d) => {
                    if (!d.trim()) return { error: 'A subtask needs a title.' }
                    if (d === x.title) return null
                    void send('patch', route('work.subtasks.update', x.id), { title: d })
                    return { draft: d }
                  }}
                />
              ) : (
                <span className={x.done ? 'text-fg-muted line-through' : ''}>{x.title}</span>
              )}
            </div>
            {canEdit && (
              <IconButton
                label={`Delete subtask ${x.title}`}
                size="sm"
                onClick={() =>
                  ask({
                    title: 'Delete subtask',
                    description: `Delete "${x.title}"?`,
                    confirmLabel: 'Delete',
                    destructive: true,
                    onConfirm: () => send('delete', route('work.subtasks.destroy', x.id)),
                  })
                }
              >
                <Trash2 size={14} />
              </IconButton>
            )}
          </li>
        ))}
      </ul>
      {canEdit && (
        <form
          className="flex gap-2"
          onSubmit={(e) => {
            e.preventDefault()
            add()
          }}
        >
          <Input
            aria-label="New subtask"
            ref={revertOnEscape(() => setTitle(''))}
            placeholder="Add a subtask"
            value={title}
            maxLength={limits.title}
            aria-invalid={errors.title ? true : undefined}
            onChange={(e) => setTitle(e.target.value)}
          />
          <Button type="submit" icon={<Plus size={16} />} disabled={!title.trim()}>
            Add
          </Button>
        </form>
      )}
    </section>
  )
}
