/**
 * Captures the README screenshots from the running Docker environment with
 * Playwright. Nothing is installed on the host or in the project.
 *
 * Prerequisites: `docker compose up -d` in docker-local/, and a demo tenant
 * with the acronym DK: an Owner, a Cashier assigned to a branch with an open
 * shift and two terminals, and a platform user. Credentials come from
 * environment variables. Run from the project root:
 *
 *   docker run --rm --network host -v "$PWD:/repo" -w /tmp \
 *     -u "$(id -u):$(id -g)" -e HOME=/tmp \
 *     -e OWNER_EMAIL=... -e OWNER_PASSWORD=... \
 *     -e CASHIER_EMAIL=... -e CASHIER_PASSWORD=... \
 *     -e PLATFORM_EMAIL=... -e PLATFORM_PASSWORD=... [-e QR_PATH=/order/dk/...] \
 *     mcr.microsoft.com/playwright:v1.65.2-noble \
 *     sh -c "npm i --silent playwright@1.65.2 && cp /repo/docs/images/capture.mjs . && node capture.mjs /repo/docs/images"
 *
 * Host networking is used because pages load their assets from the Vite dev
 * server on localhost:5173 as well as the app on localhost:80.
 */
import { chromium } from 'playwright'

const outDir = process.argv[2] ?? '.'
const base = process.env.BASE_URL ?? 'http://localhost'
const env = (name) => {
  const value = process.env[name]
  if (!value) throw new Error(`Missing environment variable ${name}`)
  return value
}

const browser = await chromium.launch()

async function newPage(viewport = { width: 1440, height: 900 }) {
  const context = await browser.newContext({ viewport, locale: 'en-MY', timezoneId: 'Asia/Kuala_Lumpur' })
  return context.newPage()
}

async function shot(page, name, options = {}) {
  await page.waitForLoadState('networkidle')
  await page.waitForTimeout(800) // let charts and transitions settle
  await page.screenshot({ path: `${outDir}/${name}.png`, ...options })
  console.log(`saved ${name}.png`)
}

async function filamentSignIn(page, panel, email, password) {
  await page.goto(`${base}/${panel}/login`)
  await page.locator('input[type="email"]').fill(email)
  await page.locator('input[type="password"]').fill(password)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await page.waitForURL((url) => !url.pathname.endsWith('/login'))
}

// --- Public website ---------------------------------------------------------
const site = await newPage()
await site.goto(`${base}/`)
await shot(site, 'landing-page')

// --- Platform console -------------------------------------------------------
const platform = await newPage()
await platform.goto(`${base}/platform/login`)
await shot(platform, 'platform-sign-in')
await filamentSignIn(platform, 'platform', env('PLATFORM_EMAIL'), env('PLATFORM_PASSWORD'))
await shot(platform, 'platform-dashboard')
// The list is searched for the demo tenant so that no other local tenant appears.
await platform.goto(`${base}/platform/tenants`)
await platform.locator('.fi-ta-search-field input').fill('Demo')
await platform.waitForTimeout(1500)
await shot(platform, 'platform-tenants')
await platform.goto(`${base}/platform/plans`)
await shot(platform, 'platform-plans')

// --- Business admin, as the Owner -------------------------------------------
const admin = await newPage()
await admin.goto(`${base}/admin/login`)
await shot(admin, 'admin-sign-in')
await filamentSignIn(admin, 'admin', env('OWNER_EMAIL'), env('OWNER_PASSWORD'))
await shot(admin, 'tenant-dashboard')
for (const [path, name] of [
  ['branches', 'branch-management'],
  ['terminals', 'terminal-management'],
  ['users', 'staff-management'],
  ['products', 'catalogue-products'],
  ['reports', 'reports'],
]) {
  await admin.goto(`${base}/admin/${path}`)
  await shot(admin, name)
}

// --- Staff POS, as the Cashier ----------------------------------------------
const pos = await newPage()
await pos.goto(`${base}/pos/login`)
await pos.getByLabel('Company acronym').fill('DK')
await pos.getByRole('button').first().click()
await pos.locator('input[name="email"]').fill(env('CASHIER_EMAIL'))
await pos.locator('input[name="password"]').fill(env('CASHIER_PASSWORD'))
await pos.getByRole('button').last().click()
await pos.waitForURL((url) => url.pathname.startsWith('/pos/terminal'))
await pos.getByText('Front Counter').click()
await pos.locator('form button[type="submit"]').last().click()
await pos.waitForURL((url) => url.pathname === '/pos' || url.pathname === '/pos/')
await shot(pos, 'staff-pos-tables')
await pos.getByRole('button', { name: /^T1\b/ }).click()
await pos.getByRole('button', { name: 'Menu', exact: true }).click()
await shot(pos, 'staff-pos')
await pos.getByRole('button', { name: 'Kitchen display' }).click()
await pos.getByRole('button', { name: 'Start preparing' }).first().waitFor()
await shot(pos, 'kitchen-display')

// --- Customer QR menu on a phone (QR_PATH: a demo table's /order/... path) ---
if (process.env.QR_PATH) {
  const phone = await newPage({ width: 390, height: 844 })
  await phone.goto(`${base}${process.env.QR_PATH}`)
  await shot(phone, 'qr-ordering-mobile')
}

await browser.close()
