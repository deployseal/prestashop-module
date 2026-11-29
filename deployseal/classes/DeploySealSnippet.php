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
 * Renders the contract's script tag (section 1) exactly, in the attribute order every DeploySeal
 * install path uses:
 * <script src="https://cdn.deployseal.com/ds-widget.js" data-ds-site-key="..." data-ds-environment="..."
 * data-ds-build="..." data-ds-installer="prestashop-module/1.0.0" async></script>
 * Recommended attributes are omitted, never emitted empty. Every value is escaped.
 */
final class DeploySealSnippet
{
    /**
     * The tag, or an empty string when there is no site key.
     *
     * @param string $siteKey
     * @param string $environment already slugified
     * @param string $build already resolved
     * @param string $moduleVersion
     *
     * @return string
     */
    public static function build($siteKey, $environment, $build, $moduleVersion)
    {
        $key = trim((string) $siteKey);
        if ($key === '') {
            return '';
        }
        $tag = '<script src="' . self::attr(DeploySealContract::SCRIPT_URL) . '"';
        $tag .= ' data-ds-site-key="' . self::attr($key) . '"';
        $env = trim((string) $environment);
        if ($env !== '') {
            $tag .= ' data-ds-environment="' . self::attr($env) . '"';
        }
        $marker = trim((string) $build);
        if ($marker !== '') {
            $tag .= ' data-ds-build="' . self::attr($marker) . '"';
        }
        $tag .= ' data-ds-installer="' . self::attr(DeploySealContract::installer($moduleVersion)) . '"';

        return $tag . ' async></script>';
    }

    /**
     * @param string $value
     *
     * @return string
     */
    private static function attr($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
