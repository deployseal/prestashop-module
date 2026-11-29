# Changelog

All notable changes to the DeploySeal module for PrestaShop. Versions follow semantic versioning;
`$this->version` in `deployseal/deployseal.php` is the single source of the number.

## [1.0.0] - unreleased

First release.

- The DeploySeal tag in the front office `<head>` (hook `displayHeader`), exactly as the install
  contract's section 1 defines it, with `data-ds-installer="prestashop-module/1.0.0"`. Once per
  page; nothing when disabled or when there is no site key.
- In the back office only when "Also load in the back office" is on, and only for a signed-in
  employee (never on the sign-in page).
- Settings page in PrestaShop's own form style: Enabled, Site key, Environment label; Advanced with
  the build marker source (PrestaShop version plus git SHA, PrestaShop version, module version,
  git SHA from a file, manual), the SHA file, the manual marker and the API base; and "What this
  shop will send" with the exact origins, label, marker, tag and versions.
- Settings per shop under multistore.
- Platform inventory (contract section 6): installed modules, themes, PrestaShop and PHP, sent
  with an organisation API key on demand and about every six hours without a server cron.
- Uninstall removes every setting.
- Resending an unchanged inventory no longer grows the record: while the items, the site key, the
  PrestaShop version and the build marker are unchanged since the last send DeploySeal accepted,
  the send carries that send's `capturedAt` again, so DeploySeal answers 200 with the same
  snapshot. Any change is a new observation with a new time; a failed send keeps the earlier one.
- Ships `config.xml`, so a freshly uploaded module names itself "DeploySeal" in the module list and
  in its own inventory item (not "Module Deployseal").
- The setup steps on the settings page carry their numbers as text, so PrestaShop 9's admin theme
  shows them as PrestaShop 8 does.
