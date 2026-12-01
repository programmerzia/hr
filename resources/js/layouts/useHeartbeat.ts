import { router } from '@inertiajs/react'
import { useEffect } from 'react'

/** Input events that count as "someone is here". Idle means none of these for the policy's idle timeout. */
const ACTIVITY_EVENTS = ['keydown', 'pointerdown', 'wheel', 'scroll', 'touchstart'] as const

/** Why beats stopped, as this browser saw it. The server turns it into the offline break's note. */
type GapReason = 'no_internet' | 'unreachable' | 'asleep' | 'suspended' | 'closed'

const BEAT_MS = 60_000
const TICK_MS = 10_000
/** Timers in a background tab can run as rarely as once a minute; a longer silence means the page was not running. */
const JUMP_MS = 150_000
const STORE_KEY = 'hr.presence'

interface Stored {
  alive: number
  closedAt?: number
}

function readStore(): Stored | null {
  try {
    const raw = localStorage.getItem(STORE_KEY)
    return raw ? (JSON.parse(raw) as Stored) : null
  } catch {
    return null
  }
}

function writeStore(v: Stored) {
  try {
    localStorage.setItem(STORE_KEY, JSON.stringify(v))
  } catch {
    // private mode or storage blocked: the server falls back to "No signal from the HR app"
  }
}

type BeatResult = 'ok' | 'signed_out' | 'unreachable' | 'refused'

function xsrfToken(): string {
  const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/)
  return m ? decodeURIComponent(m[1]) : ''
}

/** Reload to reach sign-in, at most once a minute per tab, so an unexpected 419 can never loop the page. */
function reloadToSignIn() {
  try {
    const last = Number(sessionStorage.getItem('hr.beat-reload') ?? 0)
    if (Date.now() - last < 60_000) return
    sessionStorage.setItem('hr.beat-reload', String(Date.now()))
  } catch {
    // storage blocked: reload anyway; the sign-in page has no heartbeat
  }
  window.location.reload()
}

/**
 * One beat as a plain JSON request, not an Inertia visit, so a failed beat (server restarting, session gone) can never
 * replace the page or put /heartbeat in the address bar. The fresh `attendance` and `badges` props come back in the
 * response and are swapped into the current page.
 */
async function send(body: Record<string, string | null>): Promise<BeatResult> {
  let res: Response
  try {
    res = await fetch(route('heartbeat'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': xsrfToken(),
      },
      body: JSON.stringify(body),
    })
  } catch {
    return 'unreachable'
  }
  if (res.status === 401 || res.status === 419) return 'signed_out'
  if (res.status >= 500 || res.status === 429) return 'unreachable'
  if (!res.ok) return 'refused'
  try {
    const data = (await res.json()) as { attendance?: unknown; badges?: unknown }
    if (data.attendance !== undefined) router.replaceProp('attendance', data.attendance)
    if (data.badges !== undefined) router.replaceProp('badges', data.badges)
  } catch {
    // body unreadable: the beat itself was recorded
  }
  return 'ok'
}

/**
 * POST /heartbeat every 60 s while the shell is mounted (see `send`); refreshes only `attendance` and `badges`.
 * Beats keep going while the tab is in the background, so by default (presence) an open tab counts as working; the
 * server records offline after the policy's "offline after" minutes with no beat at all.
 *
 * When beats stop, this hook works out why and tells the server on the first beat back (gap_reason + gap_since):
 * - no_internet: the browser went offline while the page was running (exact time of the drop)
 * - unreachable: the device was online but heartbeats failed (network problem or the server was down)
 * - asleep: the page's own clock jumped, i.e. the device slept or was locked and suspended
 * - suspended: the browser froze or discarded the tab (Memory Saver / sleeping tabs). The server also infers it when
 *   beats come back with no cause and an input time from before the gap (the page resumed without a reload).
 *   These gaps show on My day and can be asked to count as work.
 * - closed: the HR tab was closed and opened again later
 * Each beat also carries `last_activity_at` (last input), used only when HR turns on strict idle.
 */
export function useHeartbeat(enabled = true) {
  useEffect(() => {
    if (!enabled) return
    let lastActivity = Date.now()
    let lastMove = 0
    const touch = () => {
      lastActivity = Date.now()
    }
    const onMove = () => {
      const t = Date.now()
      if (t - lastMove > 1000) {
        lastMove = t
        lastActivity = t
      }
    }

    // The first cause seen wins: it is the one that started the silence.
    let gap: { reason: GapReason; since: number } | null = null
    const noteGap = (reason: GapReason, since: number) => {
      gap ??= { reason, since }
    }

    // Opened again after the tab was closed, or reloaded after the browser discarded it.
    const stored = readStore()
    if (stored) {
      if ((document as Document & { wasDiscarded?: boolean }).wasDiscarded) noteGap('suspended', stored.alive)
      else if (stored.closedAt) noteGap('closed', stored.closedAt)
    }
    let lastTick = Date.now()
    writeStore({ alive: lastTick })

    let lastBeat = 0
    // Set when a beat finds the session gone while the tab is hidden; the tab reloads once it is looked at again.
    let signedOut = false
    const beat = () => {
      if (signedOut) return
      if (!navigator.onLine) {
        noteGap('no_internet', Date.now())
        return
      }
      const attempt = Date.now()
      lastBeat = attempt
      const sent = gap
      void send({
        last_activity_at: new Date(lastActivity).toISOString(),
        gap_reason: sent?.reason ?? null,
        gap_since: sent ? new Date(sent.since).toISOString() : null,
      }).then((result) => {
        if (result === 'ok') {
          if (gap === sent) gap = null
        } else if (result === 'signed_out') {
          // The session ended (signed out elsewhere, or expired while the device slept). A normal page load takes the
          // person to sign-in and back here afterwards. Only in a visible tab, so nobody is bounced while away.
          if (document.visibilityState === 'visible') reloadToSignIn()
          else signedOut = true
        } else if (result === 'unreachable') {
          noteGap(navigator.onLine ? 'unreachable' : 'no_internet', attempt)
        }
      })
    }
    // Back after a while (woke, reconnected, tab refocused): beat now; skip if one just went out.
    const beatSoon = () => {
      if (Date.now() - lastBeat > 15_000) beat()
    }

    let frozenAt: number | null = null
    const tick = () => {
      const t = Date.now()
      if (t - lastTick > JUMP_MS) {
        noteGap(frozenAt ? 'suspended' : 'asleep', frozenAt ?? lastTick)
        frozenAt = null
        lastTick = t
        writeStore({ alive: t })
        beat()
        return
      }
      lastTick = t
      writeStore({ alive: t })
    }
    const onFreeze = () => {
      frozenAt = Date.now()
    }
    const onResume = () => {
      // `resume` only fires after the browser froze the page, even when the freeze event itself was missed.
      noteGap('suspended', frozenAt ?? lastTick)
      frozenAt = null
      lastTick = Date.now()
      beatSoon()
    }
    const onOffline = () => {
      // Right after waking up browsers often report offline for a moment; the clock jump tells that case apart.
      if (Date.now() - lastTick < 30_000) noteGap('no_internet', Date.now())
    }
    const onPageHide = () => writeStore({ alive: Date.now(), closedAt: Date.now() })
    const onPageShow = (e: PageTransitionEvent) => {
      if (!e.persisted) return
      // Restored from the back/forward cache: the page was gone in between.
      const s = readStore()
      if (s?.closedAt) noteGap('closed', s.closedAt)
      lastTick = Date.now()
      writeStore({ alive: lastTick })
      beatSoon()
    }
    const onVisible = () => {
      if (document.visibilityState === 'visible') {
        if (signedOut) {
          reloadToSignIn()
          return
        }
        touch()
        beatSoon()
      }
    }

    ACTIVITY_EVENTS.forEach((e) => window.addEventListener(e, touch, { passive: true, capture: true }))
    window.addEventListener('mousemove', onMove, { passive: true })
    document.addEventListener('visibilitychange', onVisible)
    document.addEventListener('freeze', onFreeze)
    document.addEventListener('resume', onResume)
    window.addEventListener('online', beatSoon)
    window.addEventListener('offline', onOffline)
    window.addEventListener('pagehide', onPageHide)
    window.addEventListener('pageshow', onPageShow)

    // Chrome's tab-freezing heuristics skip pages that hold a Web Lock, so hold one for the life of this tab. The name
    // is unique per tab so tabs never wait on each other. Not every browser honours this; the gap reason still covers it.
    let releaseLock: (() => void) | null = null
    const locks = (navigator as Navigator & { locks?: LockManager }).locks
    if (locks && typeof locks.request === 'function') {
      const name = `hr-tab-${Date.now()}-${Math.random().toString(36).slice(2)}`
      locks
        .request(name, () => new Promise<void>((resolve) => (releaseLock = resolve)))
        .catch(() => {
          // lock refused or aborted: nothing to hold
        })
    }

    beat()
    const beatId = window.setInterval(beat, BEAT_MS)
    const tickId = window.setInterval(tick, TICK_MS)
    return () => {
      releaseLock?.()
      window.clearInterval(beatId)
      window.clearInterval(tickId)
      ACTIVITY_EVENTS.forEach((e) => window.removeEventListener(e, touch, { capture: true }))
      window.removeEventListener('mousemove', onMove)
      document.removeEventListener('visibilitychange', onVisible)
      document.removeEventListener('freeze', onFreeze)
      document.removeEventListener('resume', onResume)
      window.removeEventListener('online', beatSoon)
      window.removeEventListener('offline', onOffline)
      window.removeEventListener('pagehide', onPageHide)
      window.removeEventListener('pageshow', onPageShow)
    }
  }, [enabled])
}
