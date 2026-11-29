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
 * The exact Origin values a browser sends for this shop (contract section 3):
 * scheme://host[:port], lower-cased, default port dropped, no path.
 */
final class DeploySealOrigins
{
    /**
     * @param string|null $url
     *
     * @return string|null
     */
    public static function fromUrl($url)
    {
        $parts = parse_url(trim((string) $url));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        return $scheme . '://' . $host . ($port === null ? '' : ':' . $port);
    }

    /**
     * Every origin the shop answers on, main address first: https on the SSL domain when SSL is on,
     * plus http on the plain domain while SSL is not used on every page; http only when SSL is off.
     * Distinct, nulls dropped. Other addresses of a shop redirect to its main address.
     *
     * @param Shop $shop
     *
     * @return string[]
     */
    public static function forShop(Shop $shop)
    {
        $idShop = (int) $shop->id;
        $ssl = (bool) Configuration::get('PS_SSL_ENABLED', null, null, $idShop);
        $everywhere = (bool) Configuration::get('PS_SSL_ENABLED_EVERYWHERE', null, null, $idShop);
        $urls = [];
        if ($ssl) {
            $urls[] = 'https://' . $shop->domain_ssl;
            if (!$everywhere) {
                $urls[] = 'http://' . $shop->domain;
            }
        } else {
            $urls[] = 'http://' . $shop->domain;
        }
        $origins = [];
        foreach ($urls as $url) {
            $origin = self::fromUrl($url);
            if ($origin !== null && !in_array($origin, $origins, true)) {
                $origins[] = $origin;
            }
        }

        return $origins;
    }
}
