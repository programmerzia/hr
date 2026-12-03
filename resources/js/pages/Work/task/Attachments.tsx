import { File as FileIcon, Paperclip, Trash2 } from 'lucide-react'
import { useRef, useState } from 'react'
import { Button, IconButton } from '../../../components/ui'
import { useTaskCtx } from './context'

export function fileSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

export function Attachments() {
  const { task, canEdit, send, ask, errors } = useTaskCtx()
  const input = useRef<HTMLInputElement>(null)
  const [busy, setBusy] = useState(false)
  const files = task.attachments.filter((a) => a.attachable_type === 'task')

  const upload = async (list: FileList | null) => {
    if (!list || list.length === 0) return
    const chosen = Array.from(list)
    if (input.current) input.current.value = ''
    setBusy(true)
    for (const file of chosen) {
      // One file per request.
      const ok = await send('post', route('work.tasks.attachments', task.id), { file }, { forceFormData: true })
      if (!ok) break
    }
    setBusy(false)
  }

  return (
    <section aria-label="Attachments" className="flex flex-col gap-2">
      <div className="flex items-center justify-between">
        <h3 className="text-lg font-semibold">Attachments</h3>
        {canEdit && (
          <>
            <input
              ref={input}
              type="file"
              multiple
              hidden
              aria-label="Choose files to attach"
              onChange={(e) => void upload(e.target.files)}
            />
            <Button size="sm" icon={<Paperclip size={14} />} loading={busy} onClick={() => input.current?.click()}>
              Attach files
            </Button>
          </>
        )}
      </div>
      {errors.file && <p className="text-xs text-danger">{errors.file}</p>}
      {files.length === 0 ? (
        <p className="text-sm text-fg-muted">No attachments.</p>
      ) : (
        <ul className="flex flex-col gap-1.5">
          {files.map((a) => (
            <li key={a.id} className="flex items-center gap-2 rounded-md border border-border px-2 py-1.5">
              {a.mime.startsWith('image/') ? (
                <a href={a.path} target="_blank" rel="noreferrer" className="flex min-w-0 flex-1 items-center gap-2 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                  <img src={a.path} alt="" className="size-10 shrink-0 rounded border border-border object-cover" />
                  <span className="min-w-0 flex-1 truncate text-sm">{a.name}</span>
                  <span className="num shrink-0 text-xs text-fg-muted">{fileSize(a.size)}</span>
                </a>
              ) : (
                <a href={a.path} className="flex min-w-0 flex-1 items-center gap-2 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                  <FileIcon size={16} className="shrink-0 text-fg-subtle" aria-hidden />
                  <span className="min-w-0 flex-1 truncate text-sm text-accent hover:underline">{a.name}</span>
                  <span className="num shrink-0 text-xs text-fg-muted">{fileSize(a.size)}</span>
                </a>
              )}
              {canEdit && (
                <IconButton
                  label={`Delete ${a.name}`}
                  size="sm"
                  onClick={() =>
                    ask({
                      title: 'Delete attachment',
                      description: `Delete ${a.name}?`,
                      confirmLabel: 'Delete',
                      destructive: true,
                      onConfirm: () => send('delete', route('work.attachments.destroy', a.id)),
                    })
                  }
                >
                  <Trash2 size={14} />
                </IconButton>
              )}
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
