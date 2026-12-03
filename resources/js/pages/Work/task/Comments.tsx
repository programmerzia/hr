import { ImagePlus, Pencil, Trash2 } from 'lucide-react'
import { useEffect, useState, type ClipboardEvent } from 'react'
import { Button, IconButton, Textarea } from '../../../components/ui'
import { relativeTime } from '../../../lib/format'
import { limits, Markdown } from '../shared'
import { revertOnEscape, useTaskCtx } from './context'

interface PendingFile {
  file: File
  url: string
}

const isSend = (e: React.KeyboardEvent) => e.key === 'Enter' && (e.ctrlKey || e.metaKey)

export function Comments() {
  const { task, canEdit, send, errors, setDirty, serverNow, actorName } = useTaskCtx()
  const [comment, setComment] = useState('')
  const [pending, setPending] = useState<PendingFile[]>([])
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    setDirty('comment', comment.trim() !== '' || pending.length > 0)
    return () => setDirty('comment', false)
  }, [comment, pending.length, setDirty])

  const onPaste = (e: ClipboardEvent) => {
    const files = Array.from(e.clipboardData.files).filter((f) => f.type.startsWith('image/'))
    if (files.length === 0) return
    e.preventDefault()
    setPending((p) => [...p, ...files.map((file) => ({ file, url: URL.createObjectURL(file) }))])
  }

  const submit = async () => {
    if (!comment.trim() && pending.length === 0) return
    setBusy(true)
    const ok = await send('post', route('work.tasks.comments', task.id), { body: comment, files: pending.map((p) => p.file) }, { forceFormData: true })
    setBusy(false)
    if (!ok) return
    pending.forEach((p) => URL.revokeObjectURL(p.url))
    setComment('')
    setPending([])
  }

  const commentFiles = (id: string) => task.attachments.filter((a) => a.attachable_type === 'task_comment' && a.attachable_id === id)

  return (
    <section aria-label="Comments" className="flex flex-col gap-3">
      <h3 className="text-lg font-semibold">Comments</h3>
      {task.comments.length === 0 && <p className="text-sm text-fg-muted">No comments yet.</p>}
      <ul className="flex flex-col gap-3">
        {task.comments.map((c) => (
          <CommentItem key={c.id} comment={c} files={commentFiles(c.id)} serverNow={serverNow} author={actorName(c.author_id)} />
        ))}
      </ul>
      {canEdit ? (
        <div className="flex flex-col gap-2">
          <Textarea
            aria-label="Comment"
            rows={3}
            maxLength={limits.body}
            value={comment}
            onChange={(e) => setComment(e.target.value)}
            onPaste={onPaste}
            onKeyDown={(e) => {
              if (isSend(e)) {
                e.preventDefault()
                void submit()
              }
            }}
            aria-invalid={errors.body ? true : undefined}
            placeholder="Write a comment. Ctrl+Enter sends. Paste a screenshot to attach it."
          />
          {errors.body && <p className="text-xs text-danger">{errors.body}</p>}
          {pending.length > 0 && (
            <div className="flex flex-wrap gap-2">
              {pending.map((a, i) => (
                <div key={a.url} className="relative">
                  <img src={a.url} alt={a.file.name} className="h-16 rounded border border-border" />
                  <button
                    type="button"
                    aria-label={`Remove ${a.file.name}`}
                    onClick={() => {
                      URL.revokeObjectURL(a.url)
                      setPending((p) => p.filter((_, j) => j !== i))
                    }}
                    className="absolute -right-1 -top-1 flex size-4 items-center justify-center rounded-full bg-fg text-xs text-surface"
                  >
                    x
                  </button>
                </div>
              ))}
            </div>
          )}
          <div className="flex items-center justify-between">
            <span className="inline-flex items-center gap-1 text-xs text-fg-muted">
              <ImagePlus size={14} /> Paste images to attach
            </span>
            <Button variant="primary" size="sm" loading={busy} disabled={!comment.trim() && pending.length === 0} onClick={() => void submit()}>
              Comment
            </Button>
          </div>
        </div>
      ) : (
        <p className="text-sm text-fg-muted">Only project members can comment.</p>
      )}
    </section>
  )
}

function CommentItem({
  comment: c,
  files,
  serverNow,
  author,
}: {
  comment: ReturnType<typeof useTaskCtx>['task']['comments'][number]
  files: ReturnType<typeof useTaskCtx>['task']['attachments']
  serverNow: Date
  author: string
}) {
  const { send, ask, errors, setDirty } = useTaskCtx()
  const [editing, setEditing] = useState(false)
  const [body, setBody] = useState(c.body)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    setDirty(`comment-${c.id}`, editing && body !== c.body)
    return () => setDirty(`comment-${c.id}`, false)
  }, [editing, body, c.body, c.id, setDirty])

  const cancel = () => {
    setBody(c.body)
    setEditing(false)
  }
  const save = async () => {
    if (!body.trim()) return
    if (body === c.body) return setEditing(false)
    setBusy(true)
    const ok = await send('patch', route('work.comments.update', c.id), { body })
    setBusy(false)
    if (ok) setEditing(false)
  }

  return (
    <li className="text-sm">
      <div className="flex items-center justify-between gap-2">
        <p>
          <span className="font-medium">{author}</span> <span className="text-xs text-fg-subtle">{relativeTime(c.created_at, serverNow)}</span>
        </p>
        {!editing && (c.can_edit || c.can_delete) && (
          <div className="flex gap-0.5">
            {c.can_edit && (
              <IconButton label="Edit comment" size="sm" onClick={() => { setBody(c.body); setEditing(true) }}>
                <Pencil size={14} />
              </IconButton>
            )}
            {c.can_delete && (
              <IconButton
                label="Delete comment"
                size="sm"
                onClick={() =>
                  ask({
                    title: 'Delete comment',
                    description: 'Delete this comment?',
                    confirmLabel: 'Delete',
                    destructive: true,
                    onConfirm: () => send('delete', route('work.comments.destroy', c.id)),
                  })
                }
              >
                <Trash2 size={14} />
              </IconButton>
            )}
          </div>
        )}
      </div>
      {editing ? (
        <div className="mt-1 flex flex-col gap-2">
          <Textarea
            aria-label="Edit comment text"
            ref={revertOnEscape(cancel)}
            rows={3}
            autoFocus
            maxLength={limits.body}
            value={body}
            onChange={(e) => setBody(e.target.value)}
            onKeyDown={(e) => {
              if (isSend(e)) {
                e.preventDefault()
                void save()
              }
            }}
            aria-invalid={errors.body ? true : undefined}
          />
          {errors.body && <p className="text-xs text-danger">{errors.body}</p>}
          <div className="flex justify-end gap-2">
            <Button variant="ghost" size="sm" onClick={cancel}>
              Cancel
            </Button>
            <Button variant="primary" size="sm" loading={busy} disabled={!body.trim()} onClick={() => void save()}>
              Save
            </Button>
          </div>
        </div>
      ) : (
        c.body && <Markdown source={c.body} className="text-base" />
      )}
      {files.length > 0 && (
        <div className="mt-1 flex flex-wrap gap-2">
          {files.map((a) => (
            <a key={a.id} href={a.path} target="_blank" rel="noreferrer">
              <img src={a.path} alt={a.name} className="max-h-32 rounded-md border border-border" />
            </a>
          ))}
        </div>
      )}
    </li>
  )
}
