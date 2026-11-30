// End-to-end proof against a real PrestaShop in Docker (see docker-compose.yml):
//
//   1. waits for the shop, signs in to the back office,
//   2. uploads artifacts/deployseal-<version>.zip through Modules, Module Manager, "Upload a module"
//      (DS_INSTALL=cli installs it with bin/console instead), so the zip itself is what is proven,
//   3. configures it (test site key, label "staging") on the module's configuration page,
//   4. asserts the storefront <head> carries exactly one tag, byte for byte the contract's tag with
//      data-ds-installer="prestashop-module/<version>"; that the back office has none while "Also
//      load in the back office" is off and exactly one once it is on; that the back office sign-in
//      page never has it; and that Enabled off renders nothing,
//   5. build marker: each source (PrestaShop version + SHA, PrestaShop version, module version,
//      git SHA from a file, manual), shown on the page and emitted on the storefront; the
//      placeholder never emitted; a file that is not a SHA (/etc/passwd) never leaks,
//   6. starts a stub DeploySeal API on the host and points the API base at it through
//      host.docker.internal: the API key is never echoed, "Send inventory now" posts the request
//      the contract defines (checked field by field), 201 then 200 on the page; the scheduled-send
//      address answers 403 without its token and sends with it; and with the schedule on, a page
//      view makes the shop send by itself (no server cron),
//   7. uninstalls through bin/console and asserts every DEPLOYSEAL_ setting is gone and the tag too.
//
// Shared helpers, Playwright resolution and the env overrides they read are in lib.mjs. Here also:
//   DS_SCREENSHOT    output PNG                      (default artifacts/settings.png)
//   DS_STUB_PORT     host port of the stub API       (default 18200)
//   DS_STUB_HOST     how the container reaches the host (default host.docker.internal)

import http from 'node:http';
import path from 'node:path';
import fs from 'node:fs';
import {
  loadPlaywright, repoRoot, MODULE_VERSION, INSTALLER, BASE, CONTAINER, ZIP, log, sleep, assert, dockerExec, sql,
  countTags, headOf, get, waitForShop, adminBase, signIn, installZip, makeSave, sendNow,
} from './lib.mjs';

const { chromium } = loadPlaywright();
let ADMIN = '';
const SCREENSHOT = process.env.DS_SCREENSHOT || path.join(repoRoot, 'artifacts', 'settings.png');

const SITE_KEY = 'ls_test0000000000000000000000000000000';
const API_KEY = 'ds_test_e2e0000000000000000000000000000';
const STUB_PORT = Number(process.env.DS_STUB_PORT || 18200);
const STUB_BASE = `http://${process.env.DS_STUB_HOST || 'host.docker.internal'}:${STUB_PORT}`;
const LABEL = 'staging';
const SHA = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';
const SHA_FILE = 'var/deployseal-build-sha.txt';

const tag = (build) =>
  `<script src="https://cdn.deployseal.com/ds-widget.js" data-ds-site-key="${SITE_KEY}" data-ds-environment="${LABEL}"` +
  (build ? ` data-ds-build="${build}"` : '') + ` data-ds-installer="${INSTALLER}" async></script>`;

// A stand-in for api.deployseal.com: records every request and answers like the real endpoint.
// As in RecordInventorySnapshotCommand, one snapshot is the environment (site key) plus the items
// plus capturedAt: 201 for a new one, 200 with the same id only when all three match again.
function startStub() {
  const requests = [];
  const seen = new Map();
  const server = http.createServer((req, res) => {
    let raw = '';
    req.on('data', (c) => { raw += c; });
    req.on('end', () => {
      let body = null;
      try { body = JSON.parse(raw); } catch {}
      requests.push({ method: req.method, url: req.url, headers: req.headers, raw, body });
      const items = body && Array.isArray(body.items) ? body.items : null;
      if (req.method !== 'POST' || !/^\/api\/v1\/sites\/[^/]+\/inventory$/.test(req.url) || !items) {
        res.writeHead(400, { 'content-type': 'application/problem+json' });
        res.end(JSON.stringify({ status: 400, title: 'Invalid inventory snapshot.', errors: { items: ['stub'] } }));
        return;
      }
      const siteKey = decodeURIComponent(req.url.split('/')[4]);
      const fingerprint = JSON.stringify([siteKey, body.capturedAt, items.map((i) => [i.systemName, i.name, i.version, i.enabled])]);
      const existing = seen.get(fingerprint);
      const id = existing || `stub-${seen.size + 1}`;
      if (!existing) seen.set(fingerprint, id);
      res.writeHead(existing ? 200 : 201, { 'content-type': 'application/json' });
      res.end(JSON.stringify({ id, capturedAt: body.capturedAt, itemCount: items.length }));
    });
  });
  return new Promise((resolve, reject) => {
    server.on('error', reject);
    server.listen(STUB_PORT, '0.0.0.0', () => resolve({ requests, close: () => new Promise((r) => server.close(r)) }));
  });
}

async function main() {
  assert(fs.existsSync(ZIP), `module zip not found: ${ZIP} (run build/build.ps1 first)`);
  fs.mkdirSync(path.dirname(SCREENSHOT), { recursive: true });
  const browser = await chromium.launch();
  const context = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
  const anon = await browser.newContext();
  const page = await context.newPage();
  page.setDefaultTimeout(90_000);
  const summary = { base: BASE, zip: path.basename(ZIP), steps: [] };

  const shown = async (sel) => (await page.locator(sel).innerText()).trim();
  const storefront = async (url = BASE + '/') => (await get(anon, url)).html;

  try {
    // 1. Shop up, back office sign-in ----------------------------------------------------------------
    await waitForShop();
    ADMIN = await adminBase();
    const { symfonyPage, configureUrl, admin } = await signIn(page, ADMIN);
    ADMIN = admin;
    summary.admin = ADMIN;
    const save = makeSave(page, configureUrl);
    log('signed in to the back office');

    // 2. Install the zip --------------------------------------------------------------------------------
    summary.steps.push(await installZip(page, symfonyPage));
    const hooks = sql("SELECT GROUP_CONCAT(h.name ORDER BY h.name) FROM ps_hook_module hm JOIN ps_hook h ON h.id_hook=hm.id_hook JOIN ps_module m ON m.id_module=hm.id_module WHERE m.name='deployseal'");
    assert(/displayBackOfficeHeader/.test(hooks) && /displayHeader/.test(hooks), 'hooks registered: ' + hooks);
    summary.hooks = hooks;

    // Before configuration: nothing on the storefront.
    assert(countTags(await storefront()) === 0, 'an unconfigured module must render nothing');

    // 3. Configure ------------------------------------------------------------------------------------
    await save({ DEPLOYSEAL_ENABLED: true, DEPLOYSEAL_SITE_KEY: SITE_KEY, DEPLOYSEAL_ENV_LABEL: LABEL });
    const psVersion = (await page.locator('#deployseal-versions code').first().innerText()).trim();
    const origins = await page.locator('code.deployseal-origin').allTextContents();
    const defaultBuild = await shown('#deployseal-build');
    log('PrestaShop', psVersion, 'origins', JSON.stringify(origins), 'build', defaultBuild);
    assert(origins.includes(new URL(BASE).origin), `origins ${JSON.stringify(origins)} must include ${new URL(BASE).origin}`);
    assert(defaultBuild === psVersion, `default marker without a SHA file must be the PrestaShop version, got ${defaultBuild}`);
    assert(await shown('#deployseal-environment') === LABEL, 'declared label');
    assert(await shown('#deployseal-snippet') === tag(psVersion), `settings page tag:\n  got  ${await shown('#deployseal-snippet')}\n  want ${tag(psVersion)}`);
    assert(await page.locator('#deployseal-build-warning').count() === 1, 'no SHA: the page must warn that the marker will not change between deployments');
    summary.psVersion = psVersion;
    summary.origins = origins;
    summary.settingsPageTag = await shown('#deployseal-snippet');
    // The setup steps carry their numbers as text: PrestaShop 9's admin theme strips list numbering.
    const steps = (await page.locator('#deployseal-steps li').allInnerTexts()).map((t) => t.trim());
    assert(steps.length === 4 && steps.every((t, i) => t.startsWith(`${i + 1}. `)), 'setup steps must show 1. to 4.: ' + JSON.stringify(steps.map((t) => t.slice(0, 12))));

    // 4. Storefront, back office, sign-in page, disabled ---------------------------------------------
    for (const url of [BASE + '/', BASE + '/index.php?controller=contact', BASE + '/index.php?controller=search&s=a']) {
      const html = await storefront(url);
      assert(headOf(html).includes(tag(psVersion)), `${url}: <head> lacks the exact tag; saw ${(html.match(/<script[^>]*ds-widget[^>]*>/i) || ['<none>'])[0]}`);
      assert(countTags(html) === 1, `${url}: the tag must appear exactly once, saw ${countTags(html)}`);
    }
    summary.storefrontTag = tag(psVersion);
    assert(countTags((await get(context, symfonyPage)).html) === 0, 'back office (Module Manager) must not carry the tag by default');
    assert(countTags((await get(context, configureUrl)).html) === 0, 'back office (configuration page) must not carry the tag by default');
    await save({ DEPLOYSEAL_LOAD_IN_BO: true });
    for (const url of [symfonyPage, configureUrl]) {
      const html = (await get(context, url)).html;
      assert(countTags(html) === 1 && headOf(html).includes(tag(psVersion)), `with the back office switch on, ${url} must carry the exact tag once in <head> (saw ${countTags(html)})`);
    }
    const signInPage = await get(anon, ADMIN + '/index.php?controller=AdminLogin');
    assert(countTags(signInPage.html) === 0, 'the back office sign-in page must never carry the tag');
    await save({ DEPLOYSEAL_LOAD_IN_BO: false });
    assert(countTags((await get(context, symfonyPage)).html) === 0, 'back office must drop the tag once the switch is off');
    await save({ DEPLOYSEAL_ENABLED: false });
    assert(countTags(await storefront()) === 0, 'Enabled off must render nothing');
    assert(await page.locator('#deployseal-not-enabled').count() === 1, 'the page must say the tag is not rendered yet');
    await save({ DEPLOYSEAL_ENABLED: true });
    summary.steps.push('storefront <head> has the exact tag once on three pages; back office none by default, once with the switch on; sign-in page never; Enabled off renders nothing');

    // 5. Build marker sources ---------------------------------------------------------------------------
    const markerCase = async (changes, want, what) => {
      await save(changes);
      const got = await page.locator('#deployseal-build code, code#deployseal-build').count() ? await shown('#deployseal-build') : '';
      assert(got === want, `${what}: page shows ${JSON.stringify(got)}, want ${JSON.stringify(want)}`);
      const html = await storefront();
      assert(headOf(html).includes(tag(want)) && countTags(html) === 1, `${what}: storefront did not emit ${tag(want)}`);
      return `${what} -> ${want || '(no data-ds-build)'}`;
    };
    dockerExec(CONTAINER, `printf '%s\\n' '${SHA}' > /var/www/html/${SHA_FILE}`);
    const markers = [];
    markers.push(await markerCase({ DEPLOYSEAL_BUILD_SOURCE: 'auto', DEPLOYSEAL_SHA_FILE: SHA_FILE }, `${psVersion}+${SHA.slice(0, 7)}`, 'auto with SHA file'));
    assert(await page.locator('#deployseal-sha-status.text-success').count() === 1, 'SHA file must show as found');
    markers.push(await markerCase({ DEPLOYSEAL_BUILD_SOURCE: 'platform' }, psVersion, 'PrestaShop version'));
    markers.push(await markerCase({ DEPLOYSEAL_BUILD_SOURCE: 'module' }, MODULE_VERSION, 'module version'));
    markers.push(await markerCase({ DEPLOYSEAL_BUILD_SOURCE: 'git_sha' }, SHA, 'git SHA from a file'));
    markers.push(await markerCase({ DEPLOYSEAL_BUILD_SOURCE: 'manual', DEPLOYSEAL_MANUAL_BUILD: 'rel-2026.11.29' }, 'rel-2026.11.29', 'manual'));
    markers.push(await markerCase({ DEPLOYSEAL_BUILD_SOURCE: 'manual', DEPLOYSEAL_MANUAL_BUILD: 'REPLACE-WITH-BUILD-MARKER' }, '', 'manual placeholder'));
    assert(!(await storefront()).includes('data-ds-build'), 'the placeholder must never be emitted');
    markers.push(await markerCase({ DEPLOYSEAL_BUILD_SOURCE: 'git_sha', DEPLOYSEAL_SHA_FILE: '/etc/passwd' }, '', 'SHA file that is not a SHA (/etc/passwd)'));
    assert(!(await page.content()).includes('root:x') && !(await storefront()).includes('root:'), 'content of a non-SHA file must never appear');
    assert(await page.locator('#deployseal-sha-status.text-danger').count() === 1, 'a non-SHA file must show as not valid');
    markers.push(await markerCase({ DEPLOYSEAL_BUILD_SOURCE: 'auto', DEPLOYSEAL_SHA_FILE: '', DEPLOYSEAL_MANUAL_BUILD: '' }, psVersion, 'back to the default'));
    summary.markers = markers;
    summary.steps.push('build marker: every source shown on the page and emitted on the storefront; placeholder never; /etc/passwd never leaks');

    // 6. Inventory against a stub API on the host -------------------------------------------------------
    const stub = await startStub();
    try {
      log(`stub DeploySeal API on ${STUB_BASE}`);
      await page.goto(configureUrl);
      assert(await page.locator('#deployseal-inventory-notready').count() === 1, 'without an API key the page must say the inventory is not ready');
      await save({ DEPLOYSEAL_API_KEY: API_KEY, DEPLOYSEAL_API_BASE: STUB_BASE, DEPLOYSEAL_INV_SCHEDULE: false });
      assert(await page.inputValue('[name="DEPLOYSEAL_API_KEY"]') === '', 'the API key box must stay empty');
      assert(!(await page.content()).includes(API_KEY), 'the stored API key must not appear anywhere on the page');
      assert(/A key is stored: •+0000\./.test(await page.locator('form').filter({ has: page.locator('[name="DEPLOYSEAL_API_KEY"]') }).innerText()), 'the page must say a key is stored, masked');
      await save({ DEPLOYSEAL_API_KEY: '' });
      assert(sql("SELECT value FROM ps_configuration WHERE name='DEPLOYSEAL_API_KEY'") === API_KEY, 'an empty API key box must keep the stored key');
      const endpoint = await shown('#deployseal-inventory-endpoint');
      assert(endpoint === `${STUB_BASE}/api/v1/sites/${SITE_KEY}/inventory`, 'endpoint shown: ' + endpoint);
      const shownCount = Number(await shown('#deployseal-inventory-count'));
      await page.screenshot({ path: SCREENSHOT, fullPage: true });

      const notice1 = await sendNow(page);
      assert(stub.requests.length === 1, `stub expected one request, got ${stub.requests.length} (page said: ${notice1})`);
      const r = stub.requests[0];
      assert(r.method === 'POST' && r.url === `/api/v1/sites/${SITE_KEY}/inventory`, `request: ${r.method} ${r.url}`);
      assert(r.headers.authorization === `Bearer ${API_KEY}`, 'authorization: ' + r.headers.authorization);
      assert(/^application\/json/.test(r.headers['content-type'] || ''), 'content-type: ' + r.headers['content-type']);
      assert(r.body && Object.keys(r.body).join(',') === 'platform,platformVersion,buildMarker,capturedAt,items', 'body keys: ' + (r.body && Object.keys(r.body)));
      assert(r.body.platform === 'prestashop', 'platform: ' + r.body.platform);
      assert(r.body.platformVersion === psVersion, `platformVersion ${r.body.platformVersion}`);
      assert(r.body.buildMarker === psVersion, `buildMarker ${r.body.buildMarker}`);
      const age = Date.now() - Date.parse(r.body.capturedAt);
      assert(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/.test(r.body.capturedAt) && age > -120_000 && age < 10 * 60_000, 'capturedAt: ' + r.body.capturedAt);
      assert(Array.isArray(r.body.items) && r.body.items.length === shownCount && r.body.items.length <= 500, `items sent ${r.body.items.length}, shown ${shownCount}`);
      for (const item of r.body.items) {
        assert(Object.keys(item).join(',') === 'systemName,name,version,enabled', 'item keys: ' + Object.keys(item));
        assert(typeof item.systemName === 'string' && item.systemName.length > 0 && item.systemName.length <= 128, 'systemName: ' + item.systemName);
        assert(typeof item.name === 'string' && item.name.length > 0 && item.name.length <= 200, 'name: ' + item.name);
        assert(typeof item.version === 'string' && item.version.length > 0 && item.version.length <= 32, 'version: ' + item.version);
        assert(typeof item.enabled === 'boolean', 'enabled: ' + item.enabled);
        assert(/^(module|theme|core|runtime):/.test(item.systemName), 'prefix: ' + item.systemName);
      }
      const names = r.body.items.map((i) => i.systemName);
      const sorted = names.slice().sort((a, b) => Buffer.compare(Buffer.from(a), Buffer.from(b)));
      assert(sorted.join('\n') === names.join('\n'), 'items must be sorted by systemName (byte order)');
      assert(new Set(names).size === names.length, 'systemNames must be unique');
      const find = (n) => r.body.items.find((i) => i.systemName === n);
      assert(find('module:deployseal')?.enabled === true && find('module:deployseal').version === MODULE_VERSION, 'the module must report itself: ' + JSON.stringify(find('module:deployseal')));
      assert(find('module:deployseal').name === 'DeploySeal', 'the module must name itself DeploySeal right after the upload (config.xml): ' + find('module:deployseal').name);
      assert(find('core:prestashop')?.version === psVersion, 'core:prestashop item');
      assert(/^\d+\.\d+\.\d+/.test(find('runtime:php')?.version || ''), 'runtime:php item');
      assert(r.body.items.some((i) => i.systemName.startsWith('theme:') && i.enabled), 'the active theme must be reported');
      assert(/HTTP 201/.test(notice1) && notice1.includes(`${r.body.items.length} items`), 'the page must show the 201 and the count: ' + notice1);
      summary.inventoryRequest = {
        url: r.url, platform: r.body.platform, platformVersion: r.body.platformVersion, buildMarker: r.body.buildMarker,
        capturedAt: r.body.capturedAt, itemCount: r.body.items.length,
        modules: r.body.items.filter((i) => i.systemName.startsWith('module:')).length,
        themes: r.body.items.filter((i) => i.systemName.startsWith('theme:')).map((i) => `${i.systemName} ${i.version}${i.enabled ? ' (active)' : ''}`),
        sample: [find('module:deployseal'), find('core:prestashop'), find('runtime:php')],
      };

      const notice2 = await sendNow(page);
      assert(stub.requests.length === 2 && /HTTP 200/.test(notice2) && /already on record/.test(notice2), 'second send must show the 200 as already on record: ' + notice2);
      const resent = stub.requests[1].body;
      assert(resent.capturedAt === r.body.capturedAt, `an unchanged resend must carry the same capturedAt: ${r.body.capturedAt} then ${resent.capturedAt}`);
      assert(JSON.stringify(resent.items) === JSON.stringify(r.body.items), 'an unchanged resend must carry the same items');
      summary.notices = [notice1, notice2];
      summary.resendCapturedAt = `${r.body.capturedAt} then ${resent.capturedAt} (same, 200)`;

      // The scheduled-send address: 403 without its token, sends with it.
      const cronUrl = await shown('#deployseal-cron-url');
      const bad = await fetch(cronUrl.replace(/token=[0-9a-f]+/, 'token=0000'));
      assert(bad.status === 403 && stub.requests.length === 2, `a wrong token must be a 403 and send nothing (got ${bad.status})`);
      const good = await fetch(cronUrl);
      const goodBody = await good.json();
      assert(good.status === 200 && goodBody.ok === true && stub.requests.length === 3, `the scheduled-send address must send: ${good.status} ${JSON.stringify(goodBody)}`);
      assert(stub.requests[2].body.capturedAt === r.body.capturedAt && goodBody.status === 200, `the scheduled send of an unchanged shop must resend the same capturedAt (got ${stub.requests[2].body.capturedAt}, HTTP ${goodBody.status})`);

      // A change is a new observation: a new capturedAt and a 201. Back again is new once more.
      await save({ DEPLOYSEAL_BUILD_SOURCE: 'module' });
      const notice3 = await sendNow(page);
      const changed = stub.requests[3].body;
      assert(/HTTP 201/.test(notice3) && changed.buildMarker === MODULE_VERSION && changed.capturedAt !== r.body.capturedAt, `a changed build marker must be a new observation (201, new capturedAt): ${notice3} ${changed.capturedAt}`);
      await save({ DEPLOYSEAL_BUILD_SOURCE: 'auto' });
      const notice4 = await sendNow(page);
      assert(/HTTP 201/.test(notice4) && stub.requests[4].body.capturedAt !== r.body.capturedAt && stub.requests[4].body.capturedAt !== changed.capturedAt, 'back to the earlier marker is a new observation with a new capturedAt: ' + notice4);
      // A failed send keeps the observation accepted before: the next send resends its capturedAt.
      const accepted = stub.requests[4].body.capturedAt;
      await save({ DEPLOYSEAL_API_BASE: 'http://127.0.0.1:9' });
      const failedNotice = await sendNow(page);
      assert(/could not reach/.test(failedNotice) && stub.requests.length === 5, 'a send to a closed port must fail as unreachable: ' + failedNotice);
      await save({ DEPLOYSEAL_API_BASE: STUB_BASE });
      const notice5 = await sendNow(page);
      assert(/HTTP 200/.test(notice5) && stub.requests[5].body.capturedAt === accepted, `after a failed send the next one must resend the accepted capturedAt ${accepted}: ${notice5} ${stub.requests[5]?.body?.capturedAt}`);
      const sent = stub.requests.length;

      // Schedule on: a page view makes the shop send by itself (its own request to that address).
      await save({ DEPLOYSEAL_INV_SCHEDULE: true });
      await page.goto(configureUrl); // in case the header hook ran before the save on that request
      const waitFor = async (n, what) => { for (let i = 0; i < 40 && stub.requests.length < n; i++) await sleep(500); assert(stub.requests.length >= n, what); };
      await waitFor(sent + 1, 'with the schedule on, the shop must send by itself after a page view (back office)');
      sql("UPDATE ps_configuration SET value='0' WHERE name='DEPLOYSEAL_INV_NEXT'");
      await storefront();
      await waitFor(sent + 2, 'with a send due, a storefront page view must make the shop send by itself');
      await sleep(1500); // the scheduled-send address books the next send after the stub has answered
      const nextDue = Number(sql("SELECT value FROM ps_configuration WHERE name='DEPLOYSEAL_INV_NEXT'"));
      const hoursAhead = (nextDue - Date.now() / 1000) / 3600;
      assert(hoursAhead > 5.9 && hoursAhead <= 6.01, `the next send must be booked six hours ahead, got ${hoursAhead.toFixed(2)} h`);
      await storefront();
      await sleep(2000);
      assert(stub.requests.length === sent + 2, 'a page view while no send is due must not send');
      await page.goto(configureUrl);
      assert(/Next send due after/.test(await page.locator('#deployseal-facts').innerText()), 'the page must show when the next send is due');
      summary.steps.push(`inventory: ${r.body.items.length} items posted with the bearer key (201, then 200 with the same capturedAt; a change is a new capturedAt and 201; a failed send keeps the accepted capturedAt); scheduled-send address 403 without token; schedule on: shop sent by itself from a back office and a storefront page view, next send booked ${hoursAhead.toFixed(2)} h ahead, no send while not due`);
    } finally {
      await stub.close();
    }

    // 7. Uninstall ------------------------------------------------------------------------------------
    dockerExec(CONTAINER, 'cd /var/www/html && php bin/console prestashop:module uninstall deployseal');
    const left = sql("SELECT COUNT(*) FROM ps_configuration WHERE name LIKE 'DEPLOYSEAL\\_%'");
    assert(left === '0', `uninstall must remove every setting, ${left} left`);
    assert(countTags(await storefront()) === 0, 'after uninstall the storefront must carry no tag');
    summary.steps.push('uninstall removed every DEPLOYSEAL_ setting and the tag');

    console.log('\nVERIFIED\n' + JSON.stringify(summary, null, 2));
  } catch (e) {
    try { await page.screenshot({ path: path.join(path.dirname(SCREENSHOT), 'failure.png'), fullPage: true }); } catch {}
    console.error('\nFAILED:', e.message, '\nat', page.url());
    process.exitCode = 1;
  } finally {
    await browser.close();
  }
}

main();
