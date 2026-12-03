import { Link } from '@inertiajs/react'
import { Link2, MoreHorizontal, Trash2, X } from 'lucide-react'
import { HistoryPanel } from '../../components/shared/HistoryPanel'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuTrigger,
  EmptyState,
  IconButton,
  Sheet,
  toast,
} from '../../components/ui'
import { useShared } from '../../inertia/props'
import { Attachments } from './task/Attachments'
import { Comments } from './task/Comments'
import { Description } from './task/Description'
import { EditableText } from './task/EditableText'
import { Properties } from './task/Properties'
import { Subtasks } from './task/Subtasks'
import { TimePanel } from './task/TimePanel'
import { TaskProvider, useEscapeGuard, useTaskState } from './task/context'
import { limits, useTaskParam, type DrawerTask } from './shared'

/** Opens when the server sent a `task` prop (`?task=KEY` in the URL). Mount once per Work page. */
export function TaskDrawer() {
  const { task, task_key: key } = useShared<{ task: DrawerTask | null; task_key: string | null }>()
  const setTaskParam = useTaskParam()
  const close = () => setTaskParam(null)

  if (!key) return null
  if (!task) {
    return (
      <Sheet open onOpenChange={(o) => !o && close()} title={key} className="max-w-xl">
        <EmptyState title="Task not found" description={`No task with key ${key} exists.`} />
      </Sheet>
    )
  }
  return <TaskDrawerBody key={task.id} task={task} onClose={close} />
}

function TaskDrawerBody({ task, onClose }: { task: DrawerTask; onClose: () => void }) {
  const { api, dialog } = useTaskState(task)
  useEscapeGuard()
  const { send, flush, ask, hasDirty, errors, actorName, serverNow } = api

  /** Commits the focused field, lets running saves finish, then closes. Unsaved description or comment text asks first. */
  const requestClose = async () => {
    if (document.activeElement instanceof HTMLElement) document.activeElement.blur()
    const finish = async () => {
      await flush()
      onClose()
    }
    if (hasDirty()) {
      ask({
        title: 'Discard unsaved text?',
        description: 'A description or comment has not been saved. Closing will drop it.',
        confirmLabel: 'Discard',
        destructive: true,
        onConfirm: () => void finish(),
      })
      return
    }
    await finish()
  }

  const copyLink = async () => {
    const url = `${window.location.origin}${route('work.board', task.project.key, false)}?task=${encodeURIComponent(task.key)}`
    try {
      await navigator.clipboard.writeText(url)
      toast.success('Link copied')
    } catch {
      toast.error('Could not copy the link')
    }
  }

  const activity = task.activity.map((a) => ({ at: a.at, actor: actorName(a.actor_id), text: a.text }))
  const showMenu = task.can_delete || task.delete_blocked !== null

  return (
    <TaskProvider value={api}>
      <Sheet
        open
        onOpenChange={(o) => !o && void requestClose()}
        title={`${task.key} ${task.title}`}
        hideTitle
        className="max-w-4xl"
      >
        <div className="sticky top-0 z-10 flex items-center gap-2 border-b border-border bg-surface px-4 py-2">
          <p className="flex min-w-0 flex-1 items-center gap-2 text-sm text-fg-muted">
            <span className="font-mono text-fg">{task.key}</span>
            <span aria-hidden>/</span>
            <Link href={route('work.board', task.project.key)} className="truncate hover:text-fg hover:underline">
              {task.project.name}
            </Link>
          </p>
          <IconButton label="Copy link to task" size="sm" onClick={() => void copyLink()}>
            <Link2 size={16} />
          </IconButton>
          {showMenu && (
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <IconButton label="Task menu" size="sm">
                  <MoreHorizontal size={16} />
                </IconButton>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end">
                <DropdownMenuItem
                  destructive
                  disabled={task.delete_blocked !== null}
                  onSelect={() =>
                    ask({
                      title: 'Delete task',
                      description: `Delete ${task.key} "${task.title}" with its subtasks, comments and attachments? This cannot be undone.`,
                      confirmLabel: 'Delete task',
                      destructive: true,
                      onConfirm: () => send('delete', route('work.tasks.destroy', task.id)),
                    })
                  }
                >
                  <Trash2 /> Delete task
                </DropdownMenuItem>
                {task.delete_blocked && <DropdownMenuLabel className="max-w-64 whitespace-normal">{task.delete_blocked}</DropdownMenuLabel>}
              </DropdownMenuContent>
            </DropdownMenu>
          )}
          <IconButton label="Close task" size="sm" onClick={() => void requestClose()}>
            <X size={16} />
          </IconButton>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_320px] lg:grid-rows-[auto_1fr]">
          <div className="px-4 pt-4 lg:col-start-1 lg:pr-6">
            <EditableText
              aria-label="Title"
              value={task.title}
              disabled={!task.can_edit}
              maxLength={limits.title}
              serverError={errors.title}
              className="h-9 border-transparent px-1 text-lg font-semibold hover:border-border-strong"
              onCommit={(d) => {
                if (!d.trim()) return { error: 'A task needs a title.' }
                if (d === task.title) return null
                void send('patch', route('work.tasks.update', task.id), { title: d })
                return { draft: d }
              }}
            />
          </div>

          <aside
            aria-label="Properties"
            className="flex flex-col gap-4 border-t border-border p-4 max-lg:mt-4 lg:col-start-2 lg:row-span-2 lg:row-start-1 lg:mt-0 lg:border-l lg:border-t-0"
          >
            <TimePanel />
            <Properties />
          </aside>

          <div className="flex flex-col gap-6 border-t border-border p-4 max-lg:mt-0 lg:col-start-1 lg:border-t-0 lg:pr-6">
            <Description />
            <Subtasks />
            <Attachments />
            <Comments />
            <HistoryPanel title="Activity" entries={activity} now={serverNow} />
          </div>
        </div>
        {dialog}
      </Sheet>
    </TaskProvider>
  )
}
