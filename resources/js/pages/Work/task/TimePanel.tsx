import { format } from 'date-fns'
import { Pencil, Play, Plus, Square, Trash2 } from 'lucide-react'
import { useEffect, useState, type ReactNode } from 'react'
import { Button, Field, IconButton, Input, Progress } from '../../../components/ui'
import { useShared } from '../../../inertia/props'
import { formatClock, formatDate, formatDuration } from '../../../lib/format'
import { durationText, limits, parseDuration, todayIso, type DrawerTimeEntry } from '../shared'
import { useTaskCtx } from './context'

const SHOWN = 3

/** Tracked time against the estimate, the timer, manual entries and who logged what. */
export function TimePanel() {
  const { task, send, actorName } = useTaskCtx()
  const { timer } = task
  const attendance = useShared().attendance
  const onBreak = attendance?.open_segment?.type === 'break'
  const [showAll, setShowAll] = useState(false)
  const [logging, setLogging] = useState(false)
  const estimateSeconds = (task.estimate_minutes ?? 0) * 60
  const entries = showAll ? task.time_entries : task.time_entries.slice(0, SHOWN)

  const setTimer = (id: string | null) => send('post', route('attendance.current-task'), { task_id: id })

  return (
    <section aria-label="Time" className="flex flex-col gap-3 border-b border-border pb-4">
      <h3 className="text-lg font-semibold">Time</h3>

      <Counting key={`${timer.running_seconds}-${task.tracked_seconds}`} running={timer.running}>
        {(elapsed) => {
          const tracked = task.tracked_seconds + elapsed
          const over = estimateSeconds > 0 && tracked > estimateSeconds
          return (
            <>
              <div className="flex flex-col gap-1.5">
                <p className="num text-base">
                  <span className="font-medium">{formatDuration(tracked)}</span>
                  <span className="text-fg-muted">
                    {' '}
                    of {task.estimate_minutes === null ? 'no estimate' : formatDuration(estimateSeconds)}
                  </span>
                </p>
                {estimateSeconds > 0 && (
                  <>
                    <Progress
                      value={tracked}
                      max={estimateSeconds}
                      tone={over ? 'danger' : 'accent'}
                      aria-label="Tracked time against estimate"
                    />
                    <p className={over ? 'num text-sm text-danger' : 'num text-sm text-fg-muted'}>
                      {over
                        ? `${formatDuration(tracked - estimateSeconds)} over the estimate`
                        : `${formatDuration(estimateSeconds - tracked)} remaining`}
                    </p>
                  </>
                )}
              </div>

              {timer.can_track && (
                <div className="flex flex-col gap-1.5">
                  {timer.running ? (
                    <div className="flex items-center justify-between gap-2">
                      <span className="num text-lg font-medium" aria-label="Timer" role="timer">
                        {formatClock(timer.running_seconds + elapsed)}
                      </span>
                      <Button size="sm" icon={<Square size={14} />} onClick={() => setTimer(null)}>
                        Stop timer
                      </Button>
                    </div>
                  ) : timer.is_current ? (
                    <div className="flex flex-col gap-1.5">
                      <Button size="sm" icon={<Square size={14} />} onClick={() => setTimer(null)} className="self-start">
                        Stop timer
                      </Button>
                      <p className="text-sm text-fg-muted">
                        {onBreak
                          ? 'Paused while you are on a break. It resumes when you are back.'
                          : 'Starts counting when you are working.'}
                      </p>
                    </div>
                  ) : (
                    <div className="flex flex-col gap-1.5">
                      <Button
                        size="sm"
                        variant="primary"
                        icon={<Play size={14} />}
                        onClick={() => setTimer(task.id)}
                        className="self-start"
                      >
                        Start timer
                      </Button>
                      {timer.other_task_key && (
                        <p className="text-sm text-fg-muted">
                          This replaces <span className="font-mono text-fg">{timer.other_task_key}</span> as your current task.
                        </p>
                      )}
                    </div>
                  )}
                </div>
              )}
            </>
          )
        }}
      </Counting>

      {timer.can_track &&
        (logging ? (
          <TimeForm onDone={() => setLogging(false)} />
        ) : (
          <Button size="sm" icon={<Plus size={14} />} onClick={() => setLogging(true)} className="self-start">
            Log time
          </Button>
        ))}

      {task.time_by_person.length > 0 && (
        <ul aria-label="Time by person" className="flex flex-col gap-0.5 text-sm">
          {task.time_by_person.map((p) => (
            <li key={p.employee_id} className="flex justify-between gap-2">
              <span className="truncate">{actorName(p.employee_id)}</span>
              <span className="num text-fg-muted">{formatDuration(p.seconds)}</span>
            </li>
          ))}
        </ul>
      )}

      {task.time_entries.length > 0 && (
        <div className="flex flex-col gap-1">
          <ul aria-label="Time entries" className="flex flex-col divide-y divide-border">
            {entries.map((e) => (
              <TimeEntryRow key={e.id} entry={e} />
            ))}
          </ul>
          {task.time_entries.length > SHOWN && (
            <button
              type="button"
              onClick={() => setShowAll((v) => !v)}
              className="self-start rounded text-sm text-accent hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            >
              {showAll ? 'Show fewer' : `Show all ${task.time_entries.length}`}
            </button>
          )}
        </div>
      )}
    </section>
  )
}

/** Seconds since the last server figure, ticking while the timer runs. Remounts (resets) with each new response. */
function Counting({ running, children }: { running: boolean; children: (elapsed: number) => ReactNode }) {
  const [start] = useState(() => Date.now())
  const [now, setNow] = useState(start)
  useEffect(() => {
    if (!running) return
    const id = window.setInterval(() => setNow(Date.now()), 1000)
    return () => window.clearInterval(id)
  }, [running])
  return <>{children(running ? (now - start) / 1000 : 0)}</>
}

function TimeEntryRow({ entry }: { entry: DrawerTimeEntry }) {
  const { send, ask, actorName } = useTaskCtx()
  const [editing, setEditing] = useState(false)
  if (editing)
    return (
      <li className="py-2">
        <TimeForm entry={entry} onDone={() => setEditing(false)} />
      </li>
    )
  return (
    <li className="flex items-start justify-between gap-2 py-1.5 text-sm">
      <div className="min-w-0">
        <p className="truncate font-medium">{actorName(entry.employee_id)}</p>
        <p className="num text-xs text-fg-muted">
          {formatDate(entry.started_at)}, {entry.source === 'timer' ? 'timer' : 'manual'}
        </p>
        {entry.note && <p className="break-words text-fg-muted">{entry.note}</p>}
      </div>
      <div className="flex shrink-0 items-center gap-0.5">
        <span className="num mr-1">{formatDuration(entry.seconds)}</span>
        {entry.can_edit && (
          <IconButton label="Edit time entry" size="sm" onClick={() => setEditing(true)}>
            <Pencil size={14} />
          </IconButton>
        )}
        {entry.can_delete && (
          <IconButton
            label="Delete time entry"
            size="sm"
            onClick={() =>
              ask({
                title: 'Delete time entry',
                description: `Remove ${formatDuration(entry.seconds)} logged by ${actorName(entry.employee_id)} on ${formatDate(entry.started_at)}?`,
                confirmLabel: 'Delete',
                destructive: true,
                onConfirm: () => send('delete', route('work.time.destroy', entry.id)),
              })
            }
          >
            <Trash2 size={14} />
          </IconButton>
        )}
      </div>
    </li>
  )
}

/** Log time (no entry) or edit one. */
function TimeForm({ entry, onDone }: { entry?: DrawerTimeEntry; onDone: () => void }) {
  const { task, send, errors, clearError } = useTaskCtx()
  const [duration, setDuration] = useState(entry ? durationText(Math.round(entry.seconds / 60)) : '')
  const [date, setDate] = useState(entry ? format(new Date(entry.started_at), 'yyyy-MM-dd') : todayIso())
  const [note, setNote] = useState(entry?.note ?? '')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const submit = async () => {
    const minutes = parseDuration(duration)
    if (minutes === null) return setError('Use a format like 1h 30m, 90m or 1.5.')
    if (minutes < 1 || minutes > 24 * 60) return setError('Between 1 minute and 24 hours.')
    if (!date || date > todayIso()) return setError('The date cannot be in the future.')
    setError(null)
    setBusy(true)
    const data = { minutes, spent_on: date, note: note.trim() || null }
    const ok = entry
      ? await send('patch', route('work.time.update', entry.id), data)
      : await send('post', route('work.tasks.time.store', task.id), data)
    setBusy(false)
    if (!ok) return
    onDone()
  }

  const serverError = errors.minutes ?? errors.spent_on ?? errors.note

  return (
    <form
      aria-label={entry ? 'Edit time entry' : 'Log time'}
      className="flex flex-col gap-2 rounded-md border border-border bg-surface-2/50 p-2"
      onSubmit={(e) => {
        e.preventDefault()
        void submit()
      }}
    >
      {!entry && <span className="text-sm font-medium">Log time</span>}
      <div className="grid grid-cols-2 gap-2">
        <Field label="Duration">
          <Input
            value={duration}
            maxLength={20}
            placeholder="1h 30m"
            autoFocus
            onChange={(e) => {
              setDuration(e.target.value)
              setError(null)
              clearError('minutes')
            }}
          />
        </Field>
        <Field label="Date">
          <Input
            type="date"
            value={date}
            max={todayIso()}
            onChange={(e) => {
              setDate(e.target.value)
              setError(null)
              clearError('spent_on')
            }}
          />
        </Field>
      </div>
      <Field label="Note">
        <Input value={note} maxLength={limits.note} placeholder="Optional" onChange={(e) => setNote(e.target.value)} />
      </Field>
      {(error ?? serverError) && <p className="text-xs text-danger">{error ?? serverError}</p>}
      <div className="flex justify-end gap-2">
        <Button size="sm" variant="ghost" onClick={onDone}>
          Cancel
        </Button>
        <Button size="sm" variant="primary" type="submit" loading={busy}>
          Save
        </Button>
      </div>
    </form>
  )
}
