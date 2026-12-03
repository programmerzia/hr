import { router } from '@inertiajs/react'
import { createContext, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { ConfirmDialog } from '../../../components/shared/ConfirmDialog'
import { useShared } from '../../../inertia/props'
import { useActorName, type DrawerTask } from '../shared'

type Method = 'post' | 'patch' | 'delete'

export interface SendOptions {
  forceFormData?: boolean
}

export interface ConfirmRequest {
  title: string
  description: string
  confirmLabel?: string
  destructive?: boolean
  onConfirm: () => void
}

interface TaskCtx {
  task: DrawerTask
  canEdit: boolean
  /** Requests run one after another so a later save never cancels an earlier one. Resolves true on success. */
  send: (method: Method, url: string, data?: Record<string, unknown>, options?: SendOptions) => Promise<boolean>
  /** Resolves when every request sent so far has finished. */
  flush: () => Promise<void>
  /** Server validation errors by field name, as of the last request. */
  errors: Record<string, string>
  clearError: (...keys: string[]) => void
  /** Registers unsaved text; closing the drawer asks before dropping it. */
  setDirty: (key: string, dirty: boolean) => void
  hasDirty: () => boolean
  ask: (request: ConfirmRequest) => void
  serverNow: Date
  actorName: (id: string | null | undefined) => string
}

const Ctx = createContext<TaskCtx | null>(null)

export function useTaskCtx(): TaskCtx {
  const ctx = useContext(Ctx)
  if (!ctx) throw new Error('useTaskCtx outside the task drawer')
  return ctx
}

export function useTaskState(task: DrawerTask) {
  const serverTime = useShared().attendance?.server_time
  const actorName = useActorName()
  const [fallbackNow] = useState(() => new Date())
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [confirm, setConfirm] = useState<ConfirmRequest | null>(null)
  const chain = useRef<Promise<unknown>>(Promise.resolve())
  const pending = useRef(0)
  const dirty = useRef(new Set<string>())

  const api = useMemo<TaskCtx>(() => {
    const send: TaskCtx['send'] = (method, url, data = {}, options = {}) => {
      pending.current++
      setErrors((prev) => {
        const next = { ...prev }
        for (const k of Object.keys(data)) delete next[k]
        return next
      })
      const run = () =>
        new Promise<boolean>((resolve) => {
          let ok = true
          const opts = {
            preserveScroll: true,
            preserveState: true,
            forceFormData: options.forceFormData,
            onError: (errs: Record<string, string>) => {
              ok = false
              setErrors((prev) => ({ ...prev, ...errs }))
            },
            onCancel: () => {
              ok = false
            },
            onFinish: () => {
              pending.current--
              resolve(ok)
            },
          }
          if (method === 'delete') router.delete(url, { ...opts, data: data as never })
          else router[method](url, data as never, opts)
        })
      const result = chain.current.then(run, run)
      chain.current = result
      return result
    }
    return {
      task,
      canEdit: task.can_edit,
      send,
      flush: async () => {
        while (pending.current > 0) await chain.current
      },
      errors,
      clearError: (...keys) =>
        setErrors((prev) => {
          const next = { ...prev }
          for (const k of keys) delete next[k]
          return next
        }),
      setDirty: (key, d) => {
        if (d) dirty.current.add(key)
        else dirty.current.delete(key)
      },
      hasDirty: () => dirty.current.size > 0,
      ask: setConfirm,
      serverNow: serverTime ? new Date(serverTime) : fallbackNow,
      actorName,
    }
  }, [task, errors, serverTime, fallbackNow, actorName])

  const dialog = (
    <ConfirmDialog
      open={confirm !== null}
      onOpenChange={(o) => !o && setConfirm(null)}
      title={confirm?.title ?? ''}
      description={confirm?.description ?? ''}
      confirmLabel={confirm?.confirmLabel}
      destructive={confirm?.destructive}
      onConfirm={() => {
        const c = confirm
        setConfirm(null)
        c?.onConfirm()
      }}
    />
  )
  return { api, dialog }
}

export function TaskProvider({ value, children }: { value: TaskCtx; children: ReactNode }) {
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>
}

// ---------- Escape inside an editable field reverts it and leaves the drawer open ----------

const revertRegistry = new WeakMap<Element, () => void>()

/** Ref callback: Escape pressed in this element runs `revert` and does not close the drawer. */
export function revertOnEscape(revert: () => void) {
  let current: Element | null = null
  return (el: Element | null) => {
    if (el) {
      current = el
      revertRegistry.set(el, revert)
    } else if (current) {
      revertRegistry.delete(current)
      current = null
    }
  }
}

/** Runs before the dialog's own Escape handler (window capture comes first). */
export function useEscapeGuard() {
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== 'Escape' || !(e.target instanceof Element)) return
      const revert = revertRegistry.get(e.target)
      if (!revert) return
      e.stopPropagation()
      e.preventDefault()
      revert()
    }
    window.addEventListener('keydown', onKey, true)
    return () => window.removeEventListener('keydown', onKey, true)
  }, [])
}
