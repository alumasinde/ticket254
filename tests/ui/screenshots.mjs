// Walks every main screen on desktop and phone widths and saves screenshots.
// Run by .github/workflows/ui-screenshots.yml against a demo database
// (php hd demo:seed-kenya). Locally:
//   npm install --no-save --prefix tests/ui playwright
//   npx --prefix tests/ui playwright install chromium
//   BASE_URL=http://127.0.0.1:8099 DEMO_PASSWORD=... node tests/ui/screenshots.mjs
// Exits 1 if a page returns 4xx/5xx, logs a browser error or scrolls sideways.
import { chromium } from 'playwright';
import fs from 'node:fs';

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const OUT = process.env.OUT_DIR || 'storage/screenshots';
const FORMAT = process.env.SHOT_FORMAT === 'jpeg' ? 'jpeg' : 'png';
const PASS = process.env.DEMO_PASSWORD || '';
const OWNER = 'peter.kamau@jamii-fresh.example';
const AGENT = 'brian.otieno@jamii-fresh.example';
fs.mkdirSync(OUT, { recursive: true });

const sizes = { desktop: { width: 1366, height: 900 }, phone: { width: 390, height: 844 } };
const issues = [];

async function login(page, email) {
  await page.goto(BASE + '/login');
  await page.fill('#email', email);
  await page.fill('#password', PASS);
  await Promise.all([page.waitForURL(/\/app/), page.click('form:has(#password) button[type=submit]')]);
}

// Pictures show one screen (what a person sees first) unless full is true.
// The sideways-scroll check always covers the whole page.
async function shot(page, name, size, full = false) {
  await page.waitForLoadState('networkidle');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  if (overflow > 1) issues.push(`${name} [${size}] scrolls sideways by ${overflow}px`);
  await page.screenshot({
    path: `${OUT}/${name}-${size}.${FORMAT === 'jpeg' ? 'jpg' : 'png'}`,
    fullPage: full,
    ...(FORMAT === 'jpeg' ? { type: 'jpeg', quality: 78 } : {}),
  });
}

async function visit(page, path, name, size, full = false) {
  await page.goto(BASE + path);
  await shot(page, name, size, full);
}

const browser = await chromium.launch();
for (const [size, viewport] of Object.entries(sizes)) {
  const context = await browser.newContext({
    viewport,
    deviceScaleFactor: size === 'phone' ? 2 : 1,
    locale: 'en-KE',
    timezoneId: 'Africa/Nairobi',
  });
  const page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error') issues.push(`[${size}] console error: ${m.text()} on ${page.url()}`); });
  page.on('response', (r) => {
    if (r.status() >= 400 && !r.url().endsWith('/favicon.ico')) issues.push(`[${size}] HTTP ${r.status()} ${r.url()}`);
  });

  // Requester
  await visit(page, '/', '01-home', size);
  await visit(page, '/request/jamii-fresh', '02-request-form', size);
  await page.fill('#requester_name', 'Wanjiku Mwangi');
  await page.fill('#requester_email', `wanjiku.${size}@customers.example`);
  await page.fill('#requester_phone', '+254 712 345 678');
  await page.selectOption('#site_id', { index: 1 });
  await page.selectOption('#category_id', { index: 1 });
  await page.fill('#subject', 'Card machine not working at Thika Road');
  await page.fill('#description', 'The card machine at till 2 shows "Connection error" for every card since 9am.');
  await shot(page, '03-request-filled', size, true);
  await Promise.all([page.waitForLoadState('networkidle'), page.click('form[data-submit-once] button[type=submit]')]);
  await shot(page, '04-request-sent', size);
  const track = page.locator('a[href*="/track/"]').first();
  if (await track.count()) {
    await page.goto(new URL(await track.getAttribute('href'), BASE).href);
    await shot(page, '05-tracking', size);
    await page.fill('textarea', 'Till 2 is still down. Tills 1 and 3 work.');
    await Promise.all([page.waitForLoadState('networkidle'), page.click('form[data-submit-once] button[type=submit]')]);
    await shot(page, '06-tracking-replied', size);
  } else {
    issues.push(`[${size}] the confirmation page has no tracking link`);
  }
  await visit(page, '/request/pwani-beach?lang=sw', '07-request-form-swahili', size);
  await visit(page, '/status', '08-status', size);

  // Workspace owner
  await visit(page, '/login', '10-login', size);
  await login(page, OWNER);
  await visit(page, '/app', '11-dashboard', size);
  if (size === 'phone') {
    const menu = page.getByRole('button', { name: /open navigation/i });
    if (await menu.isVisible()) { await menu.click(); await page.waitForTimeout(400); await shot(page, '11-navigation-menu', size); await page.keyboard.press('Escape'); }
  }
  await visit(page, '/app/tickets', '12-queue', size);
  await visit(page, '/app/tickets?unassigned=1', '13-queue-unassigned', size);
  await visit(page, '/app/tickets?overdue=1', '14-queue-overdue', size);
  await visit(page, '/app/tickets?q=till', '15-queue-search', size);
  await page.goto(BASE + '/app/tickets?status=in_progress');
  const ticket = page.locator('a[href*="/app/tickets/HD-"]').first();
  await page.goto(new URL(await ticket.getAttribute('href'), BASE).href);
  await shot(page, '16-ticket', size, size === 'desktop');
  const reply = page.locator('#body');
  if (await reply.count()) {
    await reply.fill('A technician from the IT team will be at the branch by 2pm today.');
    await reply.scrollIntoViewIfNeeded();
    await shot(page, '16-ticket-reply', size);
  }
  await visit(page, '/app/tickets/create', '17-new-ticket', size);
  await visit(page, '/app/members', '20-members', size);
  await visit(page, '/app/teams', '21-teams', size);
  await visit(page, '/app/categories', '22-categories-and-sites', size);
  await visit(page, '/app/settings', '23-settings', size, true);
  await visit(page, '/app/audit', '24-audit-log', size);
  await visit(page, '/platform', '30-platform-overview', size);
  await visit(page, '/platform/tenants', '31-platform-workspaces', size);
  await visit(page, '/platform/tenants/2', '32-platform-workspace', size);
  await visit(page, '/platform/health', '33-platform-health', size);

  // Agent
  await context.clearCookies();
  await login(page, AGENT);
  await visit(page, '/app', '18-agent-dashboard', size);
  await visit(page, '/app/tickets?mine=1', '19-agent-my-tickets', size);
  await context.close();
}
await browser.close();

fs.writeFileSync(`${OUT}/issues.txt`, issues.length ? issues.join('\n') + '\n' : 'No issues found.\n');
console.log(issues.length ? issues.join('\n') : 'No issues found.');
if (process.env.GITHUB_ACTIONS) {
  for (const issue of issues) console.log(`::warning title=UI issue::${issue.replace(/\n/g, ' ')}`);
}
process.exit(issues.length ? 1 : 0);
