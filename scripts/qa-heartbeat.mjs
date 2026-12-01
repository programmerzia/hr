// QA for the background heartbeat and the profile actions (1 Dec 2026 fixes). Checks:
// - the beat is a JSON fetch and never changes the address bar, even when the server answers 500;
// - a dropped session sends a visible tab to sign-in, and GET /heartbeat goes home;
// - HR does not see Edit or Reset password on an admin's profile, and a reset shows a strong temporary password.
// Usage: node scripts/qa-heartbeat.mjs   (QA_PORT, default 8198)
// WARNING: resets the local `vivacom_hr` database with `migrate:fresh --seed` first (unless E2E_NO_RESET=1).
import { execFileSync } from 'node:child_process'
import { mkdirSync } from 'node:fs'
import path from 'node:path'
import { clickText, launchBrowser, loginDemo, pathOf, root, startLaravel, wait } from './lib/laravel.mjs'

const PORT = Number(process.env.QA_PORT) || 8198
const shots = path.join(root, 'scripts', 'screens', 'heartbeat')
mkdirSync(shots, { recursive: true })
let failed = 0
const check = (ok, label, extra = '') => {
  if (!ok) failed++
  console.log(`${ok ? 'OK  ' : 'FAIL'} ${label}${extra ? ` (${extra})` : ''}`)
}

const { base, stop } = await startLaravel(PORT)
const browser = await launchBrowser()
const idOf = (code) =>
  execFileSync('php', ['artisan', 'tinker', `--execute=echo App\\Models\\Employee::where('code','${code}')->value('id');`], { cwd: root }).toString().trim()

try {
  // 1. Beats are JSON and the page stays put.
  const ctx = await browser.createBrowserContext()
  const page = await ctx.newPage()
  await page.setViewport({ width: 1440, height: 900 })
  const beats = []
  page.on('response', async (r) => {
    if (r.url().endsWith('/heartbeat') && r.request().method() === 'POST') beats.push({ status: r.status(), type: r.headers()['content-type'] ?? '' })
  })
  await loginDemo(base, page, 'Sadia Sultana')
  await page.goto(`${base}/my-day`, { waitUntil: 'networkidle0' })
  await wait(1500)
  check(beats.length > 0 && beats.every((b) => b.status === 200 && b.type.includes('application/json')), 'heartbeat is a JSON request answered 200', JSON.stringify(beats.slice(-2)))
  check((await pathOf(page)) === '/my-day', 'address bar stays on /my-day after a beat')

  // 2. The server fails a beat (as during the MySQL restart): nothing on screen changes.
  await page.setRequestInterception(true)
  let mode = 'fail500'
  page.on('request', (req) => {
    if (req.url().endsWith('/heartbeat') && req.method() === 'POST') {
      if (mode === 'fail500') return req.respond({ status: 500, contentType: 'text/html', body: '<h1>boom</h1>' })
      if (mode === 'expired') return req.respond({ status: 419, contentType: 'application/json', body: '{"message":"CSRF token mismatch."}' })
    }
    req.continue()
  })
  await wait(16000) // beatSoon skips if a beat went out in the last 15 s
  const before = beats.length
  await page.evaluate(() => window.dispatchEvent(new Event('online')))
  await wait(1500)
  const body = await page.evaluate(() => document.body.innerText)
  check(beats.length > before && beats.at(-1).status === 500, 'a failing beat was sent', JSON.stringify(beats.at(-1)))
  check((await pathOf(page)) === '/my-day' && !/Something went wrong|Method Not Allowed/.test(body), 'a 500 beat leaves the page and URL alone')
  await page.screenshot({ path: path.join(shots, '1-after-500-beat.png') })

  // 3. Session gone: the visible tab reloads, and with no session that lands on sign-in.
  mode = 'pass'
  await page.deleteCookie(...(await page.cookies()))
  await wait(16000)
  await page.evaluate(() => window.dispatchEvent(new Event('online')))
  await page.waitForFunction(() => location.pathname === '/login', { timeout: 10000 }).catch(() => {})
  check((await pathOf(page)) === '/login', 'expired session sends the tab to sign-in', await pathOf(page))

  // 4. A tab left on /heartbeat recovers.
  await loginDemo(base, page, 'Sadia Sultana')
  await page.goto(`${base}/heartbeat`, { waitUntil: 'networkidle0' })
  check((await pathOf(page)) === '/', 'GET /heartbeat lands on home', await pathOf(page))
  await ctx.close()

  // 5. HR on an admin profile: no Edit, no Reset password. On an employee: reset shows a strong password.
  const hrCtx = await browser.createBrowserContext()
  const hr = await hrCtx.newPage()
  await hr.setViewport({ width: 1440, height: 900 })
  await loginDemo(base, hr, 'Nasrin Akter')
  await hr.goto(`${base}/people/${idOf('VIV-101')}`, { waitUntil: 'networkidle0' })
  const more = await hr.$('[aria-label="More actions"]')
  let items = []
  if (more) {
    await more.click()
    await wait(300)
    items = await hr.evaluate(() => [...document.querySelectorAll('[role="menuitem"]')].map((e) => e.textContent.trim()))
  }
  const hasEdit = await hr.evaluate(() => [...document.querySelectorAll('header button')].some((b) => b.textContent.trim() === 'Edit'))
  check(!items.includes('Reset password') && !hasEdit, 'HR sees no Edit or Reset password on the managing director', JSON.stringify({ items, hasEdit }))
  await hr.screenshot({ path: path.join(shots, '2-hr-on-admin-profile.png') })

  await hr.goto(`${base}/people/${idOf('VIV-109')}`, { waitUntil: 'networkidle0' })
  await hr.click('[aria-label="More actions"]')
  await wait(300)
  await clickText(hr, 'Reset password', '[role="menuitem"]')
  await wait(300)
  await clickText(hr, 'Reset password', '[role="dialog"] button')
  await hr.waitForFunction(() => /Temporary password/.test(document.querySelector('[role="dialog"]')?.textContent ?? ''), { timeout: 8000 })
  const temp = await hr.evaluate(() => [...document.querySelectorAll('[role="dialog"] dd')].at(-1)?.textContent?.trim())
  check(/^[A-HJ-NP-Za-km-z2-9]{4}-[A-HJ-NP-Za-km-z2-9]{4}-[A-HJ-NP-Za-km-z2-9]{4}$/.test(temp ?? ''), 'reset shows a strong temporary password', temp)
  await hr.screenshot({ path: path.join(shots, '3-reset-dialog.png') })
  await hrCtx.close()

  // 6. The new password signs in and must be changed.
  const empCtx = await browser.createBrowserContext()
  const emp = await empCtx.newPage()
  await emp.goto(`${base}/login`, { waitUntil: 'networkidle0' })
  await emp.type('input[type="email"]', execFileSync('php', ['artisan', 'tinker', "--execute=echo App\\Models\\Employee::where('code','VIV-109')->value('email');"], { cwd: root }).toString().trim())
  await emp.type('input[type="password"]', temp)
  await clickText(emp, 'Sign in', 'button[type="submit"]')
  await emp.waitForFunction(() => location.pathname !== '/login', { timeout: 10000 }).catch(() => {})
  check((await pathOf(emp)) === '/account/password', 'temporary password signs in and asks for a new one', await pathOf(emp))
  await empCtx.close()
} catch (e) {
  failed++
  console.error('FAIL exception:', e)
} finally {
  await browser.close()
  stop()
}
console.log(failed ? `\n${failed} check(s) failed` : '\nAll checks passed')
process.exit(failed ? 1 : 0)
