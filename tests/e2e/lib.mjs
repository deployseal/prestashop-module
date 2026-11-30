// Helpers shared by verify.mjs (stub API) and verify-real.mjs (a real DeploySeal API).
//
// Env overrides:
//   DS_PS_URL        storefront base URL             (default http://localhost:8200)
//   DS_ADMIN_DIR     back office folder              (default: found in the container; PrestaShop 9
//                    gives it a random name at install)
//   DS_PS_CONTAINER  PrestaShop container            (default deployseal-ps-prestashop-1)
//   DS_DB_CONTAINER  MySQL container                 (default deployseal-ps-db-1)
//   DS_ADMIN_EMAIL / DS_ADMIN_PASSWORD               (as in docker-compose.yml)
//   DS_ZIP           module zip                      (default artifacts/deployseal-<MODULE_VERSION>.zip)
//   DS_INSTALL       upload (default) or cli
//
// Playwright: resolved from tests/e2e/node_modules when present (npm install there), otherwise
// from DS_E2E_NODE_MODULES, a node_modules folder that holds playwright or @playwright/test.

import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
export const repoRoot = path.resolve(here, '..', '..');

export function loadPlaywright() {
  const bases = [path.join(here, 'x.js')];
  if (process.env.DS_E2E_NODE_MODULES) bases.push(path.join(path.resolve(process.env.DS_E2E_NODE_MODULES), 'x.js'));
  for (const base of bases) {
    const req = createRequire(base);
    try { return req('playwright'); } catch {}
    try { return createRequire(fs.realpathSync(req.resolve('@playwright/test/package.json')))('playwright'); } catch {}
  }
  throw new Error('Playwright not found: run npm install in tests/e2e, or set DS_E2E_NODE_MODULES');
}

export const MODULE_VERSION = '1.0.0';
export const INSTALLER = `prestashop-module/${MODULE_VERSION}`;
export const BASE = (process.env.DS_PS_URL || 'http://localhost:8200').replace(/\/$/, '');
export const CONTAINER = process.env.DS_PS_CONTAINER || 'deployseal-ps-prestashop-1';
export const DB_CONTAINER = process.env.DS_DB_CONTAINER || 'deployseal-ps-db-1';
export const ADMIN_EMAIL = process.env.DS_ADMIN_EMAIL || 'admin@deployseal.test';
export const ADMIN_PASSWORD = process.env.DS_ADMIN_PASSWORD || 'Ds-e2e-Pass-2026';
export const ZIP = process.env.DS_ZIP || path.join(repoRoot, 'artifacts', `deployseal-${MODULE_VERSION}.zip`);
export const INSTALL_MODE = process.env.DS_INSTALL || 'upload';

export const log = (...a) => console.log(new Date().toISOString().slice(11, 19), ...a);
export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
export function assert(cond, msg) { if (!cond) throw new Error('ASSERTION FAILED: ' + msg); }
export const dockerExec = (container, script) =>
  execFileSync('docker', ['exec', '-u', 'www-data', container, 'sh', '-c', script], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
export const sql = (query) =>
  execFileSync('docker', ['exec', DB_CONTAINER, 'mysql', '-uroot', '-pprestashop', 'prestashop', '-N', '-e', query], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
// Real tags only: the settings page shows the tag HTML-escaped (&lt;script ...), which does not count.
export const countTags = (html) => (html.match(/<script[^>]*cdn\.deployseal\.com\/ds-widget\.js/g) || []).length;
export const headOf = (html) => html.match(/<head[\s\S]*?<\/head>/i)?.[0] || '';

export async function waitForShop(timeoutMs = 15 * 60 * 1000) {
  const start = Date.now();
  let last = '';
  while (Date.now() - start < timeoutMs) {
    try {
      const res = await fetch(BASE + '/');
      last = String(res.status);
      if (res.status === 200 && /prestashop/i.test(await res.text())) { log(`shop responding (${last})`); return; }
    } catch (e) { last = e.message; }
    await sleep(5000);
  }
  throw new Error('PrestaShop did not answer: ' + last);
}

export async function get(context, url) {
  const res = await context.request.get(url, { maxRedirects: 5 });
  return { status: res.status(), url: res.url(), html: await res.text() };
}

// The back office address: DS_ADMIN_DIR, or the folder the image renamed at the end of its install.
export async function adminBase() {
  if (process.env.DS_ADMIN_DIR) return `${BASE}/${process.env.DS_ADMIN_DIR}`;
  // The image renames the back office folder at the end of its install, after the storefront
  // already answers: wait until the install folder is gone, then read the name.
  for (let i = 0; i < 60 && dockerExec(CONTAINER, 'ls -d /var/www/html/install* 2>/dev/null || true').trim(); i++) await sleep(5000);
  const dir = dockerExec(CONTAINER, "cd /var/www/html && for d in admin*; do [ -f \"$d/index.php\" ] && [ \"$d\" != admin-api ] && echo \"$d\"; done").trim().split(/\s+/)[0];
  assert(dir, 'no back office folder found in the container');
  return `${BASE}/${dir}`;
}

// Signs in and returns the Module Manager and configuration page addresses.
export async function signIn(page, admin) {
  await page.goto(admin + '/');
  await page.locator('input[name="email"], #email').first().fill(ADMIN_EMAIL);
  await page.locator('input[type="password"]').first().fill(ADMIN_PASSWORD);
  await Promise.all([page.waitForNavigation(), page.locator('#submit_login, button[type="submit"]').first().click()]);
  await page.waitForLoadState('load');
  const tokenHref = await page.locator('a[href*="_token="]').first().getAttribute('href');
  const token = new URL(tokenHref, page.url()).searchParams.get('_token');
  assert(token, 'signed in but found no _token link: ' + page.url());
  // PrestaShop 8 renames a back office folder called "admin" on its first visit, so the folder read
  // before signing in can be stale: take it from the address the sign-in landed on.
  const landed = new URL(page.url()).pathname.split('/').filter(Boolean)[0];
  if (landed && /^admin/.test(landed)) admin = `${BASE}/${landed}`;
  return {
    admin,
    symfonyPage: `${admin}/index.php/improve/modules/manage?_token=${token}`,
    configureUrl: `${admin}/index.php/improve/modules/manage/action/configure/deployseal?_token=${token}`,
  };
}

// Removes any earlier copy, then installs the zip (Module Manager upload, or bin/console). Returns
// a line for the summary.
export async function installZip(page, symfonyPage) {
  assert(fs.existsSync(ZIP), `module zip not found: ${ZIP} (run build/build.ps1 first)`);
  dockerExec(CONTAINER, 'cd /var/www/html && (php bin/console prestashop:module uninstall deployseal >/dev/null 2>&1 || true) && rm -rf modules/deployseal var/deployseal-build-sha.txt');
  let how;
  if (INSTALL_MODE === 'upload') {
    await page.goto(symfonyPage);
    await page.locator('#page-header-desc-configuration-add_module').click();
    const chooser = page.waitForEvent('filechooser');
    await page.locator('.module-import-start-select-manual').click();
    await (await chooser).setFiles(ZIP);
    await page.locator('.module-import-success').waitFor({ state: 'visible', timeout: 120_000 });
    how = 'zip uploaded and installed through Module Manager, "Upload a module"';
  } else {
    execFileSync('docker', ['cp', ZIP, `${CONTAINER}:/tmp/deployseal.zip`]);
    dockerExec(CONTAINER, 'cd /var/www/html/modules && php -r \'$z=new ZipArchive; $z->open("/tmp/deployseal.zip") === true || exit(1); $z->extractTo("."); $z->close();\' && cd .. && php bin/console prestashop:module install deployseal');
    how = 'zip unpacked into modules/ and installed with bin/console';
  }
  assert(sql("SELECT COUNT(*) FROM ps_module WHERE name='deployseal' AND version='" + MODULE_VERSION + "'") === '1', 'module not installed at ' + MODULE_VERSION);
  return how;
}

// save(changes): loads the configuration page, applies changes, presses the Save of the form that
// holds the first changed field, and checks the confirmation.
export function makeSave(page, configureUrl) {
  return async function save(changes) {
    await page.goto(configureUrl);
    await page.waitForSelector('#deployseal-facts');
    const names = Object.keys(changes);
    for (const [name, value] of Object.entries(changes)) {
      if (typeof value === 'boolean') {
        if (await page.locator(`#${name}_on`).count() === 0) continue; // e.g. "Remove the stored API key" when none is stored
        await page.check(`#${name}_${value ? 'on' : 'off'}`, { force: true });
      } else if (name === 'DEPLOYSEAL_BUILD_SOURCE') await page.selectOption(`[name="${name}"]`, value);
      else await page.fill(`[name="${name}"]`, value);
    }
    const form = page.locator('form', { has: page.locator(`[name="${names[0]}"]`) });
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), form.locator('button[name="submitDeploySeal"]').first().click()]);
    assert(await page.locator('.alert-success', { hasText: 'Settings saved' }).count() > 0, 'save did not confirm: ' + page.url());
  };
}

// Presses "Send inventory now" and returns the notice the page shows.
export async function sendNow(page) {
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.locator('#deployseal-send-now').click()]);
  return (await page.locator('#deployseal-inventory-result').innerText().catch(() => '')).trim();
}
