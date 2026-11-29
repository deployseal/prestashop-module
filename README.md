# DeploySeal for PrestaShop

A PrestaShop module that loads the [DeploySeal](https://deployseal.com) tester widget on the
storefront and declares **which environment** the page belongs to and **which build** is running,
so the readiness report can prove what was tested during a review. It is one of the DeploySeal
install paths and obeys the DeploySeal install contract exactly. The tag it renders is

```html
<script src="https://cdn.deployseal.com/ds-widget.js" data-ds-site-key="ls_..." data-ds-environment="staging" data-ds-build="9.2.1+a1b2c3d" data-ds-installer="prestashop-module/1.0.0" async></script>
```

placed in `<head>`, once per page, on the front office only. It is never in the back office unless
you turn on "Also load in the back office", and never on the back office sign-in page.
`data-ds-installer` names this module and its version as the install path, so DeploySeal records it
and warns when a pasted snippet is still live on the same environment. Remove any snippet from your
theme or another module once the module is enabled.

With an organisation API key it also reports the **platform inventory**: every installed module
with its version and whether it is enabled on the shop, every theme, and the PrestaShop and PHP
versions. The readiness report can then print exactly what was installed when a release was tested
(install contract section 6).

## Requirements

| | |
|---|---|
| PrestaShop | 8.0 to 9.x (`ps_versions_compliancy` min `8.0.0`, max `9.99.99`). Proven end to end in Docker on 9.2.1 (PHP 8.5.13) and 8.2.9 (PHP 8.1.34). |
| PHP | whatever your PrestaShop needs: 7.2 to 8.1 for PrestaShop 8, 8.1 to 8.5 for PrestaShop 9. `php -l` runs on 7.2, 7.4, 8.1, 8.3, 8.4 and 8.5. |
| PHP extensions | `curl` (PrestaShop requires it anyway), only for the inventory. |
| Multistore | supported: settings per shop. |

No Composer runtime dependencies. `composer.json` holds development tooling only (the PrestaShop
coding standard).

## Install (shop administrator)

1. Download `deployseal-<version>.zip` from the [latest release](../../releases/latest).
2. Back office, **Modules**, **Module Manager**, **Upload a module**, drop the zip. PrestaShop
   installs it.
3. Press **Configure** (or find "DeploySeal" in the module list). Only two settings are required:
   **Enabled** and **Site key**.
4. In DeploySeal, register the origins the page shows under "What this shop will send" on the
   environment, and check that it shows as Live after you open the shop.

## Settings

| Setting | Where | Default | Meaning |
|---|---|---|---|
| Enabled | Essentials | off | Nothing is rendered while off. |
| Site key | Essentials | empty | The environment's public key (`ls_...`, legacy `ds_...`). Nothing is rendered while empty. One key per environment: a staging copy of the shop gets its own. |
| Environment label | Essentials | guessed | The declared label (`data-ds-environment`), slugified to `[a-z0-9-]`, at most 32 characters. Empty uses the guess: `staging` when the shop's host contains staging, uat, test, dev, qa, sandbox, preprod or localhost, else `production`. |
| Build marker source | Advanced | PrestaShop version plus git SHA | See below. |
| Git SHA file | Advanced | empty | A file your deployment writes the commit into. Relative paths start at the shop's root folder. |
| Manual build marker | Advanced | empty | Used by the Manual source. |
| Also load in the back office | Advanced | off | Adds the tag to back office pages for signed-in employees. |
| API base | Advanced | `https://api.deployseal.com` | Where the inventory is sent. Only for self-hosted DeploySeal. |
| DeploySeal API key | Platform inventory | empty | Organisation key with the Write scope. Stored in PrestaShop's configuration table, never shown again (the page shows a masked form), and an empty box keeps the stored key. A "Remove the stored API key" switch deletes it. |
| Send inventory on a schedule | Platform inventory | off | About every six hours (see "Scheduled send"). |

With multistore on, the settings follow the shop chosen in the multistore menu: choose one shop to
give it its own site key and see its own origins and tag; "All shops" edits the values every shop
inherits.

### Build marker (contract section 4)

| Source | Marker | Example |
|---|---|---|
| PrestaShop version plus git SHA (default) | `_PS_VERSION_` plus `+` and the first 7 characters of the SHA when the SHA file holds one; else the version alone, with a warning on the page | `9.2.1+a1b2c3d` |
| PrestaShop version | `_PS_VERSION_` | `9.2.1` |
| Module version | this module's version | `1.0.0` |
| Git SHA from a file | the full SHA, or no `data-ds-build` at all when none can be read | `a1b2c3d4e5f6...` |
| Manual | the typed value | `rel-2026.11.29` |

The SHA file is read the same way as by the WordPress plugin: at most 4 KB, first non-empty line,
first token, lower-cased, and it must match `^[0-9a-f]{7,40}$`. Anything else counts as no SHA, so
pointing the setting at another file never shows or sends that file's content. Whitespace and
control characters are removed from any marker, it is cut at 64 characters, and the app snippet's
placeholder `REPLACE-WITH-BUILD-MARKER` is never emitted.

### What the page shows (contract section 7)

"What this shop will send" lists the shop's exact origins (scheme, host and port, from the shop
URL and the SSL settings), the declared label, the exact marker and where it comes from (and
whether the SHA file was found), the PrestaShop, theme, PHP and module versions, the exact tag it
renders with `data-ds-installer` included, the reminder to remove a pasted snippet, a link to
DeploySeal for the Live / Stale / Not seen state, and the inventory facts (item count,
fingerprint, endpoint, last send, next scheduled send and the scheduled-send address).

## What it sends

**The tag** goes to every visitor's browser. It carries the public site key, the label, the
marker and the installer value. The widget then talks to DeploySeal from the browser, as with the
pasted snippet.

**The inventory** (only with an API key) is sent from the server, never from the browser:
`POST {API base}/api/v1/sites/{site key}/inventory` with `Authorization: Bearer {API key}` and

```json
{
  "platform": "prestashop",
  "platformVersion": "9.2.1",
  "buildMarker": "9.2.1+a1b2c3d",
  "capturedAt": "2026-11-29T21:30:00.123Z",
  "items": [
    { "systemName": "core:prestashop", "name": "PrestaShop", "version": "9.2.1", "enabled": true },
    { "systemName": "module:deployseal", "name": "DeploySeal", "version": "1.0.0", "enabled": true },
    { "systemName": "runtime:php", "name": "PHP", "version": "8.4.15", "enabled": true },
    { "systemName": "theme:hummingbird", "name": "Hummingbird", "version": "2.0.0", "enabled": true }
  ]
}
```

Items: every installed module (`module:{technical name}`, enabled when it is active and enabled on
this shop), every theme on disk (`theme:{folder}`, enabled for the shop's theme and its parent),
`core:prestashop` and `runtime:php`. Items are trimmed to the contract's limits, unique, sorted by
`systemName` in byte order, at most 500. Nothing else is sent: no settings, no customers, no orders.
A resend of an unchanged list does not grow the record: DeploySeal treats the same items at the same
`capturedAt` as one snapshot, so while the items, site key, PrestaShop version and build marker are
unchanged since the last accepted send, the module sends that send's `capturedAt` again and the API
answers 200 instead of 201. Any change gets a new time; a failed send keeps the earlier one.

### Scheduled send: no server cron needed

PrestaShop has no built-in scheduler (its "Cron tasks manager" module still needs a server cron or
its paid web service), so the module schedules itself the way WP-Cron does:

1. When the schedule is on and a send is due, the next page view (front office, or a back office
   page of a signed-in employee) books the slot for ten minutes and, as the page finishes, makes
   one request to the shop's own scheduled-send address with a half-second timeout. A visitor is
   never held up for longer than that, and only once per send.
2. That address (`index.php?fc=module&module=deployseal&controller=cron&token=...`, a front
   controller) carries on after the half-second, sends the inventory and books the next send six
   hours later. Without its secret token it answers 403 and sends nothing. The token is derived
   from a random secret created at install and differs per shop.
3. If the host blocks requests from the server to itself, or the shop is in maintenance mode (the
   address then answers with the maintenance page unless the server's own IP is in the maintenance
   IP list), call the address shown on the settings page from a cron job about every six hours.

## Contract points this module implements

- Section 1: exactly one tag, in `<head>` (hook `displayHeader`, which the theme prints in
  `<head>`), `async`, the one CDN URL, attributes in the shared order, every value escaped with
  `htmlspecialchars(ENT_QUOTES)`, recommended attributes omitted when empty, nothing at all without
  a site key or while disabled.
- Section 2: `data-ds-installer="prestashop-module/{version}"`, the registered value.
- Section 3: the exact origins are shown next to the key.
- Section 4: every marker source in the contract, default PrestaShop version plus git SHA.
- Section 6: the inventory as above, optional, server to server, API key held as a secret.
- Section 7: everything in the list is on the settings page.

## Development

```
./build/build.ps1                                  # artifacts/deployseal-<version>.zip, top folder deployseal/
docker compose up -d --wait                        # PrestaShop 9.2.1 + MySQL 8.4 on http://localhost:8200
node tests/e2e/verify.mjs                          # the end-to-end proof
docker compose down -v
```

`build/build.ps1` also checks the rules this repository can check by itself: an `index.php` in
every folder, the licence header in every PHP and template file, the `_PS_VERSION_` guard in every
PHP file that is not an `index.php`, and no en or em dashes.

To test PrestaShop 8 instead: `PS_IMAGE=prestashop/prestashop:8-apache docker compose up -d --wait`
(after `docker compose down -v`). The compose project is called `deployseal-ps`; Apache inside the
container also listens on 8200 (`docker/apache-8200.conf`), so the shop's own address works from the
host and from inside the container and the scheduled send can be proven as it runs on a real host.
The image gives the back office folder a random name at install (verify.mjs finds it; by hand:
`docker exec deployseal-ps-prestashop-1 sh -c 'ls -d /var/www/html/admin*'`); sign in with
`admin@deployseal.test` and the password in `docker-compose.yml` (a throwaway local shop). The
image's start script exits once after its first install, and `restart: unless-stopped` brings it
back up.

**How `verify.mjs` finds Playwright.** It first tries `tests/e2e/node_modules` (run `npm install`
in `tests/e2e`, as CI does). Otherwise it uses `DS_E2E_NODE_MODULES`, a `node_modules` folder that
holds `playwright` or `@playwright/test`; for `@playwright/test` it resolves `playwright` from the
real path of that package. For example:

```
DS_E2E_NODE_MODULES=/path/to/node_modules node tests/e2e/verify.mjs
```

The script installs the zip through Module Manager's "Upload a module" (set `DS_INSTALL=cli` to
install it with `bin/console` instead), configures it, checks the storefront, the back office and
the sign-in page, every marker source, the inventory request field by field against a stub API on
the host, the scheduled-send address and the schedule itself, and finally uninstalls and checks
that every setting is gone. The helpers it shares with `verify-real.mjs` are in `tests/e2e/lib.mjs`.

**Against a real DeploySeal API.** `tests/e2e/verify-real.mjs` proves the module against a running
DeploySeal API instead of the stub: the inventory (201, then 200 with the same snapshot, read back),
the readable 401 and 404, the heartbeat the production widget sends from the storefront (every call
to `api.deployseal.com` is forwarded to the local API, so nothing reaches production), what the
environment records, and that a wrong origin is refused. Start the shop with
`docker compose -f docker-compose.yml -f docker-compose.real.yml up -d --wait` (it joins the API's
Docker network, `ds-real` by default), then run it with `DS_SEED` naming the seed JSON of that API
(described at the top of the script; the keys are never printed or written to the repository).

**Coding standard.** `composer install` then `vendor/bin/php-cs-fixer fix --dry-run --diff` runs
PrestaShop's own rules (`prestashop/php-dev-tools`, `.php-cs-fixer.dist.php`). Without PHP on the
machine: `docker run --rm -v "$PWD:/app" -w /app composer:2 sh -c "composer install && vendor/bin/php-cs-fixer fix --dry-run"`.

**CI** (`.github/workflows/ci.yml`): `php -l` on six PHP versions, the coding standard, the zip
build and layout check, and `verify.mjs` against PrestaShop 9.2.1 and 8.
**Release** (`.github/workflows/release.yml`): pushing a `v*` tag that matches `$this->version`
builds the zip and attaches it and `SHA256SUMS.txt` to the GitHub release.

## Licence

MIT, see [LICENSE](LICENSE). The PrestaShop Addons checklist requires that a module be compatible
with PrestaShop's OSL (core) and AFL (modules) licences and names MIT among the accepted ones; MIT
is also what the other DeploySeal install paths use.
