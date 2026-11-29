<?php

/**
 * DeploySeal for PrestaShop
 *
 * Loads the DeploySeal tester widget on the shop, as the DeploySeal install contract defines it.
 *
 * @author    DeploySeal
 * @copyright 2026 DeploySeal
 * @license   https://opensource.org/licenses/MIT MIT License
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Constants fixed by the DeploySeal install contract (docs/INSTALL_CONTRACT.md, v1.5).
 * Every install path shares these numbers; the contract changes first.
 */
final class DeploySealContract
{
    /** The only supported loader URL (section 1). */
    public const SCRIPT_URL = 'https://cdn.deployseal.com/ds-widget.js';

    /** The DeploySeal API host the inventory is posted to (section 6). Advanced setting. */
    public const DEFAULT_API_BASE = 'https://api.deployseal.com';

    /** The install path this module declares in data-ds-installer (section 2). */
    public const INSTALLER_PREFIX = 'prestashop-module/';

    /** Installer value: at most 48 characters of [a-z0-9.-/] (section 2). */
    public const INSTALLER_MAX_LENGTH = 48;

    /** Environment label: at most 32 characters of [a-z0-9-] (section 2). */
    public const ENVIRONMENT_LABEL_MAX_LENGTH = 32;

    /** Build marker: one token, no whitespace, at most 64 characters (sections 2 and 4). */
    public const BUILD_MARKER_MAX_LENGTH = 64;

    /** The app snippet's placeholder; never emitted as a marker (section 2). */
    public const BUILD_PLACEHOLDER = 'REPLACE-WITH-BUILD-MARKER';

    /** Length of the short SHA appended to a version marker ("9.0.1+a1b2c3d"). */
    public const SHORT_SHA_LENGTH = 7;

    /** Site keys are "ls_" plus 37 characters; legacy "ds_" keys stay valid. Stored up to this length. */
    public const SITE_KEY_MAX_LENGTH = 64;

    /** Inventory limits (section 6). */
    public const INVENTORY_MAX_ITEMS = 500;
    public const INVENTORY_SYSTEM_NAME_MAX = 128;
    public const INVENTORY_NAME_MAX = 200;
    public const INVENTORY_VERSION_MAX = 32;
    public const PLATFORM_VERSION_MAX_LENGTH = 32;

    /** Platform identifier every PrestaShop install reports (section 6). */
    public const PLATFORM = 'prestashop';

    /** Period of the scheduled inventory send, in seconds (six hours). */
    public const INVENTORY_PERIOD_SECONDS = 21600;

    /** Where the installer creates environments and reads the Live / Stale / Not seen state (section 7.5). */
    public const APP_URL = 'https://deployseal.com/sites';

    /** Public documentation. */
    public const DOCS_URL = 'https://deployseal.com/docs';

    /**
     * The data-ds-installer value for a module version: prestashop-module/1.0.0.
     *
     * @param string $version
     *
     * @return string
     */
    public static function installer($version)
    {
        $value = Tools::strtolower(self::INSTALLER_PREFIX . trim((string) $version));
        $value = (string) preg_replace('#[^a-z0-9./-]#', '', $value);

        return Tools::substr($value, 0, self::INSTALLER_MAX_LENGTH);
    }
}
