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
 * The declared environment label (contract section 2): lower-case, [a-z0-9-], at most 32 characters.
 */
final class DeploySealEnvironmentLabel
{
    /** Host name fragments that mark a non-production shop. */
    public const NON_PRODUCTION_HINTS = ['staging', 'uat', 'test', 'dev', 'qa', 'sandbox', 'preprod', 'localhost'];

    /**
     * Accents stripped, lower-cased, every run of other characters becomes one hyphen, no leading
     * or trailing hyphen, cut at 32. Empty when nothing survives.
     *
     * @param string|null $value
     *
     * @return string
     */
    public static function slugify($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $value = strtolower(Tools::replaceAccentedChars($value));
        $value = trim((string) preg_replace('/[^a-z0-9]+/', '-', $value), '-');
        if (strlen($value) > DeploySealContract::ENVIRONMENT_LABEL_MAX_LENGTH) {
            $value = rtrim(substr($value, 0, DeploySealContract::ENVIRONMENT_LABEL_MAX_LENGTH), '-');
        }

        return $value;
    }

    /**
     * Default label guessed from the shop's host: "staging" when it carries a non-production hint,
     * else "production". The installer sees the value and can change it.
     *
     * @param string|null $host
     *
     * @return string
     */
    public static function deriveFromHost($host)
    {
        $host = strtolower(trim((string) $host));
        if ($host === '') {
            return 'production';
        }
        foreach (self::NON_PRODUCTION_HINTS as $hint) {
            if (strpos($host, $hint) !== false) {
                return 'staging';
            }
        }

        return 'production';
    }
}
