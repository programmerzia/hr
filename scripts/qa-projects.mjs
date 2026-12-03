// QA for the projects upgrade (docs/12): New project dialog, assigning anyone, time tracking, estimates, managers.
// Usage: node scripts/qa-projects.mjs   (QA_PORT, default 8196)
// WARNING: resets the local `vivacom_hr` database with `migrate:fresh --seed` first (unless E2E_NO_RESET=1).
import { execFileSync } from 'node:child_process'
import { mkdirSync } from 'node:fs'
import path from 'node:path'
import { clickText, launchBrowser, loginDemo, root, startLaravel, track, wait } from './lib/laravel.mjs'

process.env.APP_DEBUG = 'false' // errors behave as in production
const shots = path.join(root, 'scripts', 'screens', 'projects')
mkdirSync(shots, { recursive: true })
let failed = 0
const check = (ok, label, extra = '') => {
  if (!ok) failed++
  console.log(`${ok ? 'OK  ' : 'FAIL'} ${label}${extra ? ` (${extra})` : ''}`)
}
const db = (code) => execFileSync('php', ['artisan', 'tinker', `--execute=${code}`], { cwd: root }).toString().trim()

const { base, stop } = await startLaravel(Number(process.env.QA_PORT) || 8196)
const browser = await launchBrowser()
const bad = []
const session = async (name) => {
  const page = await (await browser.createBrowserContext()).newPage()
  await page.setViewport({ width: 1440, height: 950 })
  const errors = track(page)
  page.on('response', (r) => r.status() >= 400 && bad.push(`${name} ${r.request().method()} ${r.url().replace(base, '')} ${r.status()}`))
  await loginDemo(base, page, name)
  return { page, errors }
}
const go = async (page, url) => {
  await page.goto(base + url, { waitUntil: 'networkidle0' })
  await wait(300)
}
const shot = (page, name) => page.screenshot({ path: path.join(shots, `${name}.png`) })
const text = (page) => page.evaluate(() => document.body.innerText)
/** Control inside the open dialog by its label text. */
const field = async (page, label) => {
  const h = await page.evaluateHandle((l) => {
    const d = [...document.querySelectorAll('[role=dialog]')].at(-1) ?? document
    const lab = [...d.querySelectorAll('label')].find((x) => x.textContent.replace('*', '').trim() === l)
    return (lab && document.getElementById(lab.htmlFor)) ?? d.querySelector(`[aria-label="${l}"]`)
  }, label)
  if (!h.asElement()) throw new Error(`no field "${label}"`)
  return h.asElement()
}
const retype = async (page, el, value) => {
  await el.focus()
  await page.keyboard.down('Control')
  await page.keyboard.press('a')
  await page.keyboard.up('Control')
  await page.keyboard.press('Backspace')
  if (value) await page.keyboard.type(value)
}
const value = (el) => el.evaluate((e) => e.value)

try {
  const { page, errors } = await session('Farhana Yasmin') // team lead without company-wide access
  // 1. New project
  await go(page, '/projects')
  await clickText(page, 'New project', 'button')
  await wait(300)
  await (await field(page, 'Name')).type('Batobaye Accounting')
  check((await value(await field(page, 'Key'))) === 'BA', 'key is suggested from the name', await value(await field(page, 'Key')))
  check(/19\s*\/\s*120/.test(await text(page)), 'name shows its character count')
  await retype(page, await field(page, 'Key'), 'bato2')
  const add = await field(page, 'Add person')
  const manager = await add.evaluate((s) => [...s.options].find((o) => o.text === 'Nusrat Jahan').value)
  await add.select(manager)
  await wait(200)
  await (await field(page, 'Role of Nusrat Jahan')).select('manager')
  await shot(page, '01-new-project')
  await clickText(page, 'Create project', 'button')
  await page.waitForFunction(() => location.pathname === '/projects/BATO2/board', { timeout: 8000 })
  check(true, 'project opens its board')

  // 2. Quick add, two in a row
  const quick = await page.$('[aria-label="Quick add to To do"]')
  await quick.type('New Requirements')
  await page.keyboard.press('Enter')
  await wait(1500)
  await page.keyboard.type('Second task')
  await page.keyboard.press('Enter')
  await wait(1500)
  check(/BATO2-1[\s\S]*BATO2-2/.test(await text(page)), 'quick add makes two tasks without touching the mouse')
  await shot(page, '02-board')

  // 3. Drawer: estimate formats, Escape, invalid, closing while a field is focused
  await go(page, '/projects/BATO2/board?task=BATO2-1')
  await retype(page, await field(page, 'Estimate'), '8h 30m')
  await page.keyboard.press('Enter')
  await wait(1000)
  check(/of 8h 30m/.test(await text(page)), 'estimate 8h 30m is saved')
  await retype(page, await field(page, 'Estimate'), '99999999999')
  await page.keyboard.press('Tab')
  await wait(800)
  check(/1,000|1000/.test(await text(page)) && /of 8h 30m/.test(await text(page)), 'a huge estimate is refused with a message')
  await shot(page, '03-estimate-error')
  await (await field(page, 'Estimate')).focus()
  await page.keyboard.press('Escape')
  await wait(300)
  check((await value(await field(page, 'Estimate'))) === '8h 30m' && page.url().includes('task='), 'Escape restores the estimate and keeps the drawer open')
  await retype(page, await field(page, 'Estimate'), '6')
  await page.click('[aria-label="Close task"]')
  await wait(1500)
  check(!page.url().includes('task=') && db("echo App\\Models\\Task::whereHas('project', fn($q) => $q->where('key','BATO2'))->where('number',1)->value('estimate_minutes');") === '360', 'closing right after typing still saves the estimate')

  // 4. Assign someone who is not on the project
  await go(page, '/projects/BATO2/board?task=BATO2-1')
  await (await field(page, 'Assignee')).click()
  await wait(300)
  const options = await page.evaluate(() => [...document.querySelectorAll('[role=option]')].map((o) => o.textContent.trim()))
  check(options.length >= 9 && options.some((o) => o.includes('Sadia Sultana')), 'every employee is in the assignee list', `${options.length} options`)
  await shot(page, '04-assignee')
  await clickText(page, 'Sadia Sultana', '[role=option]')
  await wait(1200)

  // 5. Timer and manual time
  await clickText(page, 'Start timer', 'button')
  await wait(3200)
  const clock = await page.evaluate(() => document.querySelector('[role=timer]')?.textContent)
  check(!!clock && clock !== '00:00:00', 'the timer runs', clock ?? 'no clock; ' + ((await text(page)).match(/Starts counting[^\n]*/)?.[0] ?? ''))
  await clickText(page, 'Log time', 'button')
  await wait(200)
  await (await field(page, 'Duration')).type('1h 30m')
  await (await field(page, 'Note')).type('Call with the client')
  await clickText(page, 'Save', '[aria-label="Log time"] button')
  await wait(1200)
  check(/Call with the client/.test(await text(page)) && /1h 30m of 6h/.test(await text(page)), 'manual time is listed and added to the total')
  await shot(page, '05-drawer')
  await clickText(page, 'Stop timer', 'button')
  await wait(1000)
  check(/Start timer/.test(await text(page)), 'the timer stops')

  // 6. List, bulk, overview, settings
  await go(page, '/projects/BATO2/list')
  await page.click('[aria-label="Select all tasks"]')
  await wait(300)
  await shot(page, '06-list-bulk')
  await go(page, '/projects/BATO2/overview')
  await shot(page, '07-overview')
  await clickText(page, 'Project settings', 'button')
  await wait(400)
  await shot(page, '08-settings')
  await go(page, '/projects')
  await shot(page, '09-projects')
  check(errors.length === 0, 'no console errors for the lead', errors.slice(0, 3).join(' | '))

  // 7. The assigned non-member can open and estimate; the manager can manage
  const sadia = await session('Sadia Sultana')
  await go(sadia.page, '/my-tasks')
  check(/New Requirements/.test(await text(sadia.page)), 'the task is in My tasks of the assignee')
  await shot(sadia.page, '10-my-tasks')
  await go(sadia.page, '/projects/BATO2/board?task=BATO2-1')
  await retype(sadia.page, await field(sadia.page, 'Estimate'), '7')
  await sadia.page.keyboard.press('Tab')
  await wait(1000)
  check(/of 7h 0m/.test(await text(sadia.page)), 'the assignee can change the estimate')
  await go(sadia.page, '/inbox')
  check(/assigned BATO2-1 to you/.test(await text(sadia.page)), 'the assignee was told in the inbox')
  const nj = await session('Nusrat Jahan')
  await go(nj.page, '/projects/BATO2/board')
  await clickText(nj.page, 'Project settings', 'button')
  await wait(400)
  check(/Save details/.test(await text(nj.page)), 'a member with the Manager role can edit the project')
  check(sadia.errors.length + nj.errors.length === 0, 'no console errors for members', [...sadia.errors, ...nj.errors].slice(0, 3).join(' | '))

  // 8. Narrow screen
  await page.setViewport({ width: 390, height: 844 })
  await go(page, '/projects/BATO2/board?task=BATO2-1')
  await shot(page, '11-drawer-mobile')
  check(bad.length === 0, 'no failed requests', bad.slice(0, 5).join(' | '))
} catch (e) {
  failed++
  console.log('FAIL script stopped:', e.message)
  for (const c of browser.browserContexts()) for (const p of await c.pages()) if (p.url().startsWith(base)) await shot(p, 'crash')
} finally {
  await browser.close()
  stop()
}
console.log(failed ? `${failed} failed` : 'all passed')
process.exit(failed ? 1 : 0)
