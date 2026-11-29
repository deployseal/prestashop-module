// End-to-end proof against a REAL DeploySeal API (not the stub verify.mjs uses):
//
//   1. inventory: installs the zip, configures the module with a real environment key, label
//      "prestashop", the API base as the shop container reaches the API, and a real organisation
//      API key; presses "Send inventory now" twice (201, then 200 with the same snapshot and the same
//      capturedAt), reads the snapshot back from the host, then checks the readable 401 (wrong API
//      key) and 404 (site key of no environment),
//   2. heartbeat: loads the shop's front page; the tag loads the production widget from the CDN (a
//      read), and every request the widget makes to https://api.deployseal.com is answered by
//      forwarding it, method, path, query, body and headers (Origin included), to the real API on
//      the host. Nothing reaches production: any other *.deployseal.com request is aborted and
//      counted as a failure,
//   3. reads the environment back with the owner session and prints what DeploySeal recorded,
//   4. sends the same heartbeat from Node with a wrong Origin and expects a refusal.
//
// It prints a PASS or FAIL line per check and exits 1 when any fails. Secrets are never printed and
// never written to a file.
//
// Usage:
//   ./build/build.ps1
//   docker compose -f docker-compose.yml -f docker-compose.real.yml up -d --wait
//   $env:DS_SEED = "<path>\seed.json"; node tests/e2e/verify-real.mjs
//   docker compose -f docker-compose.yml -f docker-compose.real.yml down -v
//
// DS_SEED names a JSON file: { api, apiInNetwork, apiKey, accessToken, email, password, siteId,
// environments: { <name>: { id, publicKey, allowedOrigins } } }. DS_REAL_ENVIRONMENT picks the
// environment (default PrestaShop). Shared helpers and their env overrides are in lib.mjs.

import fs from 'node:fs';
import {
  loadPlaywright, MODULE_VERSION, INSTALLER, BASE, CONTAINER, log, sleep, sql, dockerExec, countTags,
  waitForShop, adminBase, signIn, installZip, makeSave, sendNow,
} from './lib.mjs';

const { chromium } = loadPlaywright();

if (!process.env.DS_SEED) throw new Error('Set DS_SEED to the seed JSON of the real DeploySeal API.');
const seed = JSON.parse(fs.readFileSync(process.env.DS_SEED, 'utf8'));
const ENV_NAME = process.env.DS_REAL_ENVIRONMENT || 'PrestaShop';
const env = seed.environments?.[ENV_NAME];
if (!env?.publicKey) throw new Error(`The seed has no environment ${ENV_NAME}.`);
const API = seed.api.replace(/\/$/, '');
const API_IN_NETWORK = seed.apiInNetwork.replace(/\/$/, '');
const SITE_KEY = env.publicKey;
const LABEL = 'prestashop';
const WRONG_ORIGIN = 'http://localhost:9999';

let failures = 0;
let passes = 0;
function check(cond, msg) {
  console.log(`${cond ? 'PASS' : 'FAIL'}  ${msg}`);
  if (cond) passes++; else failures++;
  return !!cond;
}
// Setup steps must hold or nothing after them means anything.
function must(cond, msg) { if (!cond) throw new Error('SETUP FAILED: ' + msg); }

const apiFetch = (p, opts = {}) => fetch(API + p, opts);
const asJson = async (r) => { const t = await r.text(); try { return JSON.parse(t); } catch { return t; } };
const accepted = () => { try { return JSON.parse(sql("SELECT value FROM ps_configuration WHERE name='DEPLOYSEAL_INV_ACCEPTED'") || 'null'); } catch { return null; } };

async function ownerToken() {
  let token = seed.accessToken;
  const probe = await apiFetch(`/api/sites/${seed.siteId}/environments`, { headers: { Authorization: `Bearer ${token}` } });
  if (probe.status !== 401 || !seed.email) return token;
  log('the seed access token has expired; signing in again as the owner');
  const r = await apiFetch('/api/auth/login', {
    method: 'POST', headers: { 'content-type': 'application/json' },
    body: JSON.stringify({ email: seed.email, password: seed.password }),
  });
  const body = await asJson(r);
  token = body?.accessToken || body?.token || body?.data?.accessToken;
  must(token, 'owner sign-in returned a token (HTTP ' + r.status + ')');
  return token;
}

let openBrowser = null;

async function main() {
  await waitForShop();
  const health = await apiFetch('/health').catch(() => null);
  log(`real API ${API} (${API_IN_NETWORK} from the container), answers on the host: ${health ? 'HTTP ' + health.status : 'no'}; environment ${ENV_NAME} ${SITE_KEY}`);

  const browser = (openBrowser = await chromium.launch());
  const admin = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
  const page = await admin.newPage();
  page.setDefaultTimeout(90_000);
  const { symfonyPage, configureUrl } = await signIn(page, await adminBase());
  log(await installZip(page, symfonyPage));
  const save = makeSave(page, configureUrl);
  const text = async (sel) => (await page.locator(sel).innerText()).trim();

  // --- 1. Inventory, for real ------------------------------------------------------------------------
  console.log('\n# 1. Inventory');
  await save({ DEPLOYSEAL_ENABLED: true, DEPLOYSEAL_SITE_KEY: SITE_KEY, DEPLOYSEAL_ENV_LABEL: LABEL });
  await save({ DEPLOYSEAL_API_KEY: seed.apiKey, DEPLOYSEAL_API_BASE: API_IN_NETWORK, DEPLOYSEAL_INV_SCHEDULE: false });
  must(sql("SELECT value FROM ps_configuration WHERE name='DEPLOYSEAL_API_KEY'") === seed.apiKey, 'API key saved');
  const psVersion = (await page.locator('#deployseal-versions code').first().innerText()).trim();
  const marker = await text('#deployseal-build');
  const endpoint = await text('#deployseal-inventory-endpoint');
  log(`settings page: PrestaShop ${psVersion} | marker ${marker} | label ${await text('#deployseal-environment')} | ${endpoint}`);
  check(endpoint === `${API_IN_NETWORK}/api/v1/sites/${SITE_KEY}/inventory`, 'settings page shows the real endpoint: ' + endpoint);

  const first = await sendNow(page);
  const acc1 = accepted();
  log('send 1:', first);
  check(/HTTP 201/.test(first), 'first send: the real API answers 201');
  const snapId = (first.match(/snapshot ([0-9a-f-]{8,})/i) || [])[1];
  const sentCount = Number((first.match(/HTTP \d+\. (\d+) items/) || [])[1]);
  const second = await sendNow(page);
  const acc2 = accepted();
  log('send 2:', second);
  const snapId2 = (second.match(/snapshot ([0-9a-f-]{8,})/i) || [])[1];
  check(/HTTP 200/.test(second) && snapId && snapId2 === snapId, `second send: 200 with the same snapshot (${snapId} / ${snapId2})`);
  check(acc1?.captured_at && acc2?.captured_at === acc1.captured_at, `the resend carried the same capturedAt: ${acc1?.captured_at} then ${acc2?.captured_at}`);

  const listRes = await apiFetch(`/api/v1/sites/${SITE_KEY}/inventory?limit=5`, { headers: { Authorization: `Bearer ${seed.apiKey}` } });
  const list = await asJson(listRes);
  const rows = Array.isArray(list) ? list : list?.items || list?.snapshots || [];
  log(`read-back: HTTP ${listRes.status}, ${rows.length} snapshot(s):`,
    JSON.stringify(rows.map((s) => ({ id: s.id, platform: s.platform, platformVersion: s.platformVersion, buildMarker: s.buildMarker, capturedAt: s.capturedAt, itemCount: s.itemCount ?? s.items?.length }))));
  const snap = rows.find((s) => s.id === snapId);
  check(listRes.status === 200 && snap, 'read-back from the host lists the snapshot ' + snapId);
  if (snap) {
    const own = (snap.items || []).find((i) => i.systemName === 'module:deployseal');
    const count = snap.itemCount ?? snap.items?.length;
    check(snap.platform === 'prestashop', 'platform: ' + snap.platform);
    check(snap.platformVersion === psVersion, 'platformVersion: ' + snap.platformVersion);
    check(snap.buildMarker === marker, `buildMarker: ${snap.buildMarker} (settings page: ${marker})`);
    check(count === sentCount && snap.items?.length === sentCount, `item count: ${count}, items listed ${snap.items?.length}, module reported ${sentCount}`);
    check(own?.name === 'DeploySeal' && own?.version === MODULE_VERSION && own?.enabled === true, "the module's own item: " + JSON.stringify(own));
    check(Date.parse(snap.capturedAt) === Date.parse(acc1?.captured_at), `recorded capturedAt ${snap.capturedAt} is the one the module sent (${acc1?.captured_at})`);
    const since = rows.filter((s) => Date.parse(s.capturedAt) >= Date.parse(snap.capturedAt)).length;
    check(rows[0]?.id === snapId && since === 1, `the second send did not grow the record (${since} snapshot captured since the first send, newest ${rows[0]?.id})`);
  }

  await save({ DEPLOYSEAL_API_KEY: 'ds_live_' + 'x'.repeat(40) });
  const wrongKey = await sendNow(page);
  log('wrong API key:', wrongKey);
  check(/HTTP 401\. The API key was not accepted/.test(wrongKey), 'wrong API key: the readable 401 message');

  const noSuchKey = 'ls_' + '0'.repeat(37);
  await save({ DEPLOYSEAL_API_KEY: seed.apiKey });
  await save({ DEPLOYSEAL_SITE_KEY: noSuchKey });
  const notFound = await sendNow(page);
  log('site key of no environment:', notFound);
  check(/HTTP 404\. No environment of the API key.s organisation has this site key/.test(notFound), 'site key of no environment: the readable 404 message');
  await save({ DEPLOYSEAL_SITE_KEY: SITE_KEY });
  must(sql("SELECT value FROM ps_configuration WHERE name='DEPLOYSEAL_SITE_KEY'") === SITE_KEY, 'real site key restored');
  check(accepted()?.captured_at === acc1?.captured_at, 'the failed sends kept the accepted capturedAt ' + accepted()?.captured_at);

  // --- 2. Heartbeat, for real --------------------------------------------------------------------------
  console.log('\n# 2. Heartbeat');
  const front = await browser.newContext({ serviceWorkers: 'block' });
  const forwarded = [];
  const strays = [];
  await front.route(/^https?:\/\/([^/]+\.)?deployseal\.com(\/|$)/i, async (route) => {
    const req = route.request();
    const u = new URL(req.url());
    if (u.protocol === 'https:' && u.host === 'cdn.deployseal.com' && req.method() === 'GET') return route.continue();
    if (u.protocol !== 'https:' || u.host !== 'api.deployseal.com') { strays.push(req.method() + ' ' + req.url()); return route.abort(); }
    const headers = { ...(await req.allHeaders()) };
    for (const h of ['host', 'content-length', 'connection', 'accept-encoding', 'cookie']) delete headers[h];
    for (const h of Object.keys(headers)) if (h.startsWith(':')) delete headers[h];
    const body = req.postDataBuffer();
    const entry = { method: req.method(), path: u.pathname + u.search, origin: headers.origin, body: body ? body.toString('utf8') : null };
    forwarded.push(entry);
    try {
      const r = await fetch(API + u.pathname + u.search, { method: req.method(), headers, body: body && req.method() !== 'GET' && req.method() !== 'HEAD' ? body : undefined, redirect: 'manual' });
      const out = {};
      r.headers.forEach((v, k) => { if (!['content-encoding', 'content-length', 'transfer-encoding', 'connection'].includes(k)) out[k] = v; });
      const buf = Buffer.from(await r.arrayBuffer());
      entry.status = r.status;
      entry.response = buf.toString('utf8').slice(0, 300);
      await route.fulfill({ status: r.status, headers: out, body: buf });
    } catch (e) {
      entry.status = 'forward failed: ' + e.message;
      await route.abort();
    }
  });
  const others = [];
  front.on('request', (r) => { const h = new URL(r.url()).host; if (!/^localhost(:\d+)?$/.test(h) && !/deployseal\.com$/.test(h)) others.push(r.url()); });
  const fpage = await front.newPage();
  fpage.on('pageerror', (e) => log('page error:', e.message));
  const widgetLoaded = fpage.waitForResponse((r) => r.url().startsWith('https://cdn.deployseal.com/ds-widget.js'), { timeout: 30000 }).catch(() => null);
  await fpage.goto(BASE + '/');
  const head = await fpage.content();
  check(countTags(head) === 1 && head.includes(`data-ds-site-key="${SITE_KEY}"`) && head.includes(`data-ds-environment="${LABEL}"`) && head.includes(`data-ds-build="${marker}"`) && head.includes(`data-ds-installer="${INSTALLER}"`), 'front page carries the tag with the real key, label, marker and installer');
  const w = await widgetLoaded;
  check(w && w.status() === 200, 'production widget loaded from the CDN: ' + (w ? 'HTTP ' + w.status() : 'not loaded'));
  for (let i = 0; i < 80 && !forwarded.some((f) => f.path.startsWith('/api/widget/heartbeat') && f.status); i++) await sleep(250);
  await sleep(1500);
  for (const f of forwarded) log(`forwarded ${f.method} ${f.path} (Origin ${f.origin}) -> ${f.status}`);
  const hb = forwarded.find((f) => f.method === 'POST' && f.path.startsWith('/api/widget/heartbeat'));
  let hbBody = null;
  try { hbBody = JSON.parse(hb?.body); } catch {}
  log('heartbeat body:', JSON.stringify(hbBody));
  check(hb, 'heartbeat POST /api/widget/heartbeat sent and forwarded to the real API');
  check(hb?.origin === new URL(BASE).origin, 'heartbeat Origin: ' + hb?.origin);
  check(hbBody?.siteKey === SITE_KEY, 'heartbeat siteKey is the real key: ' + hbBody?.siteKey);
  check(hbBody?.environment === LABEL, 'heartbeat environment: ' + hbBody?.environment);
  check(hbBody?.build === marker, `heartbeat build: ${hbBody?.build} (settings page: ${marker})`);
  check(hbBody?.installer === INSTALLER, 'heartbeat installer: ' + hbBody?.installer);
  check(typeof hb?.status === 'number' && hb.status >= 200 && hb.status < 300, `the real API accepted it: HTTP ${hb?.status} ${hb?.response || ''}`);
  check(strays.length === 0, 'no request to *.deployseal.com other than the CDN and the forwarded API: ' + (strays.join(', ') || 'none'));
  if (others.length) log('other outside requests (not DeploySeal):', [...new Set(others.map((u) => new URL(u).host))].join(', '));
  await front.close();

  // --- 3. What DeploySeal recorded ---------------------------------------------------------------------
  console.log('\n# 3. What DeploySeal recorded');
  const token = await ownerToken();
  const envRes = await apiFetch(`/api/sites/${seed.siteId}/environments`, { headers: { Authorization: `Bearer ${token}` } });
  const envs = await asJson(envRes);
  const list3 = Array.isArray(envs) ? envs : envs?.items || envs?.environments || [];
  const rec = list3.find((e) => e.id === env.id || e.publicKey === SITE_KEY);
  check(envRes.status === 200 && rec, `GET /api/sites/{siteId}/environments: HTTP ${envRes.status}, environment ${ENV_NAME} found`);
  if (rec) {
    const fields = ['name', 'isVerified', 'lastHeartbeatAt', 'lastSeenInstaller', 'lastSeenInstallerAt', 'lastSeenBuild', 'lastSeenEnvironmentLabel', 'lastSeenWidgetVersion', 'previousInstaller', 'previousInstallerAt', 'allowedOrigins'];
    for (const f of fields) console.log(`      ${f}: ${JSON.stringify(rec[f])}`);
    check(rec.lastSeenInstaller === INSTALLER, 'last seen installer: ' + rec.lastSeenInstaller);
    check(rec.lastSeenBuild === marker, 'last seen build: ' + rec.lastSeenBuild);
    check(rec.lastSeenEnvironmentLabel === LABEL, 'last seen environment label: ' + rec.lastSeenEnvironmentLabel);
    check(rec.lastHeartbeatAt && Math.abs(Date.parse(rec.lastHeartbeatAt) - Date.now()) < 5 * 60_000, 'last heartbeat time is recent: ' + rec.lastHeartbeatAt);
    check(rec.isVerified === true, 'environment verified: ' + rec.isVerified);
  }

  // --- 4. Wrong origin is refused ------------------------------------------------------------------------
  console.log('\n# 4. Wrong origin');
  const before = rec?.lastHeartbeatAt;
  await sleep(1100); // so a recorded heartbeat could not land on the same timestamp
  const wrong = await apiFetch('/api/widget/heartbeat', {
    method: 'POST', headers: { 'content-type': 'application/json', Origin: WRONG_ORIGIN },
    body: hb?.body || JSON.stringify({ siteKey: SITE_KEY, pageUrl: BASE + '/', environment: LABEL, build: marker, installer: INSTALLER }),
  });
  const wrongBody = (await wrong.text()).slice(0, 300);
  log(`heartbeat from ${WRONG_ORIGIN}: HTTP ${wrong.status} ${wrongBody}`);
  check(wrong.status >= 400 && wrong.status < 500, `the real API refuses the same heartbeat from ${WRONG_ORIGIN}: HTTP ${wrong.status}`);
  const after = await asJson(await apiFetch(`/api/sites/${seed.siteId}/environments`, { headers: { Authorization: `Bearer ${token}` } }));
  const rec2 = (Array.isArray(after) ? after : after?.items || after?.environments || []).find((e) => e.id === env.id || e.publicKey === SITE_KEY);
  check(rec2 && rec2.lastHeartbeatAt === before, 'and records nothing: last heartbeat time unchanged ' + rec2?.lastHeartbeatAt);

  // The real API key leaves the shop: uninstall removes every setting.
  dockerExec(CONTAINER, 'cd /var/www/html && php bin/console prestashop:module uninstall deployseal >/dev/null 2>&1 || true');
  console.log(`\n${failures ? 'FAILED' : 'ALL PASSED'}: ${passes} passed, ${failures} failed, on PrestaShop ${psVersion}`);
  if (failures) process.exitCode = 1;
}

main()
  .catch((e) => { console.error(e.message || e); process.exitCode = 1; })
  .finally(async () => { if (openBrowser) await openBrowser.close().catch(() => {}); });
