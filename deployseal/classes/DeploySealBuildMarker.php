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
 * Composes the build marker (contract section 4): where "which code is running" comes from, and
 * what it resolves to right now.
 *
 * Sources:
 * - auto (default): PrestaShop version plus the short git SHA when the SHA file can be read
 *   ("9.0.1+a1b2c3d"), else the PrestaShop version alone.
 * - platform: the PrestaShop version, never a SHA.
 * - module: this module's version.
 * - git_sha: the SHA alone (rule 1, "prefer the commit"); nothing when it cannot be read.
 * - manual: a marker typed on the settings page.
 *
 * resolve() returns codes (description, warning) rather than sentences; the module class turns
 * them into translated text.
 */
final class DeploySealBuildMarker
{
    public const SOURCE_AUTO = 'auto';
    public const SOURCE_PLATFORM = 'platform';
    public const SOURCE_MODULE = 'module';
    public const SOURCE_GIT_SHA = 'git_sha';
    public const SOURCE_MANUAL = 'manual';

    /**
     * @return string[] in the order the settings page lists them
     */
    public static function sources()
    {
        return [self::SOURCE_AUTO, self::SOURCE_PLATFORM, self::SOURCE_MODULE, self::SOURCE_GIT_SHA, self::SOURCE_MANUAL];
    }

    /**
     * Rule 3: one token, no whitespace. Whitespace and control characters are removed; the app
     * snippet's placeholder counts as no marker.
     *
     * @param string|null $value
     *
     * @return string
     */
    public static function sanitize($value)
    {
        $value = (string) preg_replace('/[\s\x00-\x1F\x7F]+/u', '', (string) $value);
        if (strcasecmp($value, DeploySealContract::BUILD_PLACEHOLDER) === 0) {
            return '';
        }

        return $value;
    }

    /**
     * @param string $marker
     *
     * @return string at most 64 characters
     */
    public static function clamp($marker)
    {
        return substr((string) $marker, 0, DeploySealContract::BUILD_MARKER_MAX_LENGTH);
    }

    /**
     * @param array $settings DeploySealSettings::get()
     * @param string $moduleVersion
     *
     * @return array{marker:string,source:string,description:string,warning:string,sha_path:string,sha_found:bool}
     */
    public static function resolve(array $settings, $moduleVersion)
    {
        $source = in_array($settings[DeploySealSettings::BUILD_SOURCE], self::sources(), true)
            ? $settings[DeploySealSettings::BUILD_SOURCE] : self::SOURCE_AUTO;
        $shaPath = DeploySealGitSha::resolvePath($settings[DeploySealSettings::SHA_FILE]);
        $sha = $shaPath === '' ? null : DeploySealGitSha::tryReadFile($shaPath);
        $platform = self::sanitize(_PS_VERSION_);
        $result = [
            'marker' => '',
            'source' => $source,
            'description' => '',
            'warning' => '',
            'sha_path' => $shaPath,
            'sha_found' => $sha !== null,
        ];

        switch ($source) {
            case self::SOURCE_PLATFORM:
                $result['marker'] = $platform;
                $result['description'] = 'platform';
                break;
            case self::SOURCE_MODULE:
                $result['marker'] = self::sanitize($moduleVersion);
                $result['description'] = 'module';
                break;
            case self::SOURCE_GIT_SHA:
                if ($sha === null) {
                    $result['description'] = 'git_sha_missing';
                    $result['warning'] = 'git_sha_missing';
                } else {
                    $result['marker'] = $sha;
                    $result['description'] = 'git_sha';
                }
                break;
            case self::SOURCE_MANUAL:
                $manual = self::sanitize($settings[DeploySealSettings::MANUAL_BUILD]);
                if ($manual === '') {
                    $result['description'] = 'manual_empty';
                    $result['warning'] = 'manual_empty';
                } else {
                    $result['marker'] = $manual;
                    $result['description'] = 'manual';
                }
                break;
            default:
                if ($sha !== null) {
                    $result['marker'] = $platform . '+' . DeploySealGitSha::short($sha);
                    $result['description'] = 'auto_sha';
                } else {
                    $result['marker'] = $platform;
                    $result['description'] = 'auto_no_sha';
                    $result['warning'] = 'auto_no_sha';
                }
        }

        $result['marker'] = self::clamp($result['marker']);

        return $result;
    }
}
