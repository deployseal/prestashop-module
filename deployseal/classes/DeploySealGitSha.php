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
 * Reads and validates a commit SHA written by a deploy pipeline (contract section 4, rule 1).
 * First non-empty line, first token, lower-cased, 7 to 40 hex characters. Anything else is
 * rejected, so pointing the setting at another file never shows or emits that file's content.
 */
final class DeploySealGitSha
{
    /** Most bytes read from the file. */
    public const MAX_BYTES = 4096;

    /**
     * @param string|null $content
     *
     * @return string|null
     */
    public static function parse($content)
    {
        foreach (preg_split('/\r?\n/', (string) $content) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $tokens = preg_split('/\s+/', $line);
            $token = strtolower((string) $tokens[0]);

            return preg_match('/^[0-9a-f]{7,40}$/', $token) ? $token : null;
        }

        return null;
    }

    /**
     * Absolute path of a configured SHA file. Relative paths resolve from the shop root (_PS_ROOT_DIR_).
     *
     * @param string|null $path
     *
     * @return string empty when no path is configured
     */
    public static function resolvePath($path)
    {
        $path = str_replace('\\', '/', trim((string) $path));
        if ($path === '') {
            return '';
        }
        if ($path[0] === '/' || preg_match('#^[A-Za-z]:/#', $path)) {
            return $path;
        }

        return rtrim(str_replace('\\', '/', _PS_ROOT_DIR_), '/') . '/' . ltrim($path, '/');
    }

    /**
     * Reads and parses a SHA file; null when the path is empty, missing, unreadable or malformed. Never throws.
     *
     * @param string $absolutePath
     *
     * @return string|null
     */
    public static function tryReadFile($absolutePath)
    {
        if ($absolutePath === '' || strpos($absolutePath, '://') !== false
            || !@is_file($absolutePath) || !@is_readable($absolutePath)) {
            return null;
        }
        $handle = @fopen($absolutePath, 'rb');
        if ($handle === false) {
            return null;
        }
        $content = fread($handle, self::MAX_BYTES);
        fclose($handle);

        return $content === false ? null : self::parse($content);
    }

    /**
     * The first seven characters, the form used in "9.0.1+a1b2c3d".
     *
     * @param string $sha
     *
     * @return string
     */
    public static function short($sha)
    {
        return substr($sha, 0, DeploySealContract::SHORT_SHA_LENGTH);
    }
}
