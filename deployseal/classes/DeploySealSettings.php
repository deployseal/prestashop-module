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
 * The module's settings in PrestaShop's Configuration table. Configuration::get() and
 * Configuration::updateValue() follow the shop context, so with multistore on every shop can hold
 * its own values and the "All shops" values are the default the shops inherit.
 */
final class DeploySealSettings
{
    public const ENABLED = 'DEPLOYSEAL_ENABLED';
    public const SITE_KEY = 'DEPLOYSEAL_SITE_KEY';
    public const ENV_LABEL = 'DEPLOYSEAL_ENV_LABEL';
    public const BUILD_SOURCE = 'DEPLOYSEAL_BUILD_SOURCE';
    public const SHA_FILE = 'DEPLOYSEAL_SHA_FILE';
    public const MANUAL_BUILD = 'DEPLOYSEAL_MANUAL_BUILD';
    public const LOAD_IN_BO = 'DEPLOYSEAL_LOAD_IN_BO';
    public const API_BASE = 'DEPLOYSEAL_API_BASE';
    public const API_KEY = 'DEPLOYSEAL_API_KEY';
    public const INV_SCHEDULE = 'DEPLOYSEAL_INV_SCHEDULE';
    /** Last send result (JSON), per shop. */
    public const INV_LAST = 'DEPLOYSEAL_INV_LAST';
    /** The observation DeploySeal last accepted and its capturedAt (JSON), per shop. */
    public const INV_ACCEPTED = 'DEPLOYSEAL_INV_ACCEPTED';
    /** Unix time the next scheduled send is due, per shop. */
    public const INV_NEXT = 'DEPLOYSEAL_INV_NEXT';
    /** Random secret behind the scheduled-send address, created at install. */
    public const CRON_SECRET = 'DEPLOYSEAL_CRON_SECRET';

    /**
     * Every key the module writes; uninstall deletes all of them in every shop.
     *
     * @return string[]
     */
    public static function allKeys()
    {
        return [
            self::ENABLED, self::SITE_KEY, self::ENV_LABEL, self::BUILD_SOURCE, self::SHA_FILE,
            self::MANUAL_BUILD, self::LOAD_IN_BO, self::API_BASE, self::API_KEY, self::INV_SCHEDULE,
            self::INV_LAST, self::INV_ACCEPTED, self::INV_NEXT, self::CRON_SECRET,
        ];
    }

    /**
     * Defaults: only the site key and Enabled need a value; everything else is already sensible.
     *
     * @return array
     */
    public static function defaults()
    {
        return [
            self::ENABLED => '0',
            self::SITE_KEY => '',
            self::ENV_LABEL => '',
            self::BUILD_SOURCE => DeploySealBuildMarker::SOURCE_AUTO,
            self::SHA_FILE => '',
            self::MANUAL_BUILD => '',
            self::LOAD_IN_BO => '0',
            self::API_BASE => DeploySealContract::DEFAULT_API_BASE,
            self::API_KEY => '',
            self::INV_SCHEDULE => '0',
        ];
    }

    /**
     * The settings for a shop (null: the current context), defaults filled in.
     *
     * @param int|null $idShop
     *
     * @return array
     */
    public static function get($idShop = null)
    {
        $out = [];
        foreach (self::defaults() as $key => $default) {
            $value = $idShop === null
                ? Configuration::get($key)
                : Configuration::get($key, null, Shop::getGroupFromShop((int) $idShop), (int) $idShop);
            $out[$key] = ($value === false || $value === null) ? $default : (string) $value;
        }

        return $out;
    }

    /**
     * Site key as stored: whitespace removed, at most 64 characters.
     *
     * @param string $value
     *
     * @return string
     */
    public static function sanitizeSiteKey($value)
    {
        $value = (string) preg_replace('/\s+/', '', (string) $value);
        $value = (string) preg_replace('/[^A-Za-z0-9_\-]/', '', $value);

        return substr($value, 0, DeploySealContract::SITE_KEY_MAX_LENGTH);
    }

    /**
     * API base without a trailing slash; the default when blank or not an absolute http(s) URL.
     *
     * @param string $value
     *
     * @return string
     */
    public static function sanitizeApiBase($value)
    {
        $value = rtrim(trim((string) $value), '/');
        if ($value === '' || !preg_match('~^https?://[^\s/?#]+(/[^\s?#]*)?$~i', $value) || !Validate::isAbsoluteUrl($value)) {
            return DeploySealContract::DEFAULT_API_BASE;
        }

        return $value;
    }

    /**
     * The label the tag declares: the saved one, else the guess from the shop's host.
     *
     * @param array $settings
     * @param Shop $shop
     *
     * @return string
     */
    public static function effectiveEnvironmentLabel(array $settings, Shop $shop)
    {
        $label = DeploySealEnvironmentLabel::slugify($settings[self::ENV_LABEL]);

        return $label !== '' ? $label : self::derivedEnvironmentLabel($shop);
    }

    /**
     * @param Shop $shop
     *
     * @return string
     */
    public static function derivedEnvironmentLabel(Shop $shop)
    {
        return DeploySealEnvironmentLabel::deriveFromHost((string) $shop->domain);
    }

    /**
     * True when the key does not look like a DeploySeal environment key ("ls_", legacy "ds_").
     *
     * @param string $key
     *
     * @return bool
     */
    public static function siteKeyLooksWrong($key)
    {
        $key = trim((string) $key);

        return $key !== '' && strpos($key, 'ls_') !== 0 && strpos($key, 'ds_') !== 0;
    }

    /**
     * The stored API key for display: never the key, only that one is stored and its last four characters.
     *
     * @param string $key
     *
     * @return string
     */
    public static function maskApiKey($key)
    {
        $key = (string) $key;
        if ($key === '') {
            return '';
        }

        return str_repeat("\xE2\x80\xA2", 12) . (strlen($key) > 12 ? substr($key, -4) : '');
    }
}
