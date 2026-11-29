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
 * Platform inventory snapshot (contract section 6): which modules and themes, at which versions,
 * were installed when a release was tested. Read from the shop, posted server to server to
 * POST {api base}/api/v1/sites/{site key}/inventory with Authorization: Bearer {API key}.
 *
 * Results are arrays of codes and numbers; the module class turns them into translated text.
 */
final class DeploySealInventory
{
    /**
     * Installed modules (enabled = active and enabled on this shop), every theme on disk (enabled =
     * the shop's theme or its parent), PrestaShop itself and the PHP runtime.
     *
     * @param Shop $shop
     *
     * @return array[]
     */
    public static function collectItems(Shop $shop)
    {
        $items = [];
        $rows = Db::getInstance()->executeS(
            'SELECT m.`name`, m.`version`, m.`active`, IF(ms.`id_module` IS NULL, 0, 1) AS in_shop'
            . ' FROM `' . _DB_PREFIX_ . 'module` m'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'module_shop` ms ON (ms.`id_module` = m.`id_module` AND ms.`id_shop` = ' . (int) $shop->id . ')'
            . ' ORDER BY m.`name`'
        );
        foreach (is_array($rows) ? $rows : [] as $row) {
            $name = (string) $row['name'];
            $items[] = self::item('module:' . $name, self::moduleDisplayName($name), (string) $row['version'], ((int) $row['active'] === 1) && ((int) $row['in_shop'] === 1));
        }

        $active = (string) $shop->theme_name;
        $themes = self::themes();
        $inUse = [$active];
        if (isset($themes[$active]) && $themes[$active]['parent'] !== '') {
            $inUse[] = $themes[$active]['parent'];
        }
        foreach ($themes as $dir => $theme) {
            $items[] = self::item('theme:' . $dir, $theme['name'], $theme['version'], in_array($dir, $inUse, true));
        }

        $items[] = self::item('core:' . DeploySealContract::PLATFORM, 'PrestaShop', _PS_VERSION_, true);
        $items[] = self::item('runtime:php', 'PHP', PHP_VERSION, true);

        return $items;
    }

    /**
     * Themes on disk: folder name => display name, version and parent, read from config/theme.yml.
     *
     * @return array<string,array{name:string,version:string,parent:string}>
     */
    public static function themes()
    {
        $out = [];
        $dirs = glob(rtrim(_PS_ALL_THEMES_DIR_, '/\\') . '/*', GLOB_ONLYDIR);
        foreach (is_array($dirs) ? $dirs : [] as $dir) {
            $file = $dir . '/config/theme.yml';
            if (!is_file($file)) {
                continue;
            }
            $yaml = (string) Tools::file_get_contents($file);
            $out[basename($dir)] = [
                'name' => self::yamlScalar($yaml, 'display_name', basename($dir)),
                'version' => self::yamlScalar($yaml, 'version', '0'),
                'parent' => self::yamlScalar($yaml, 'parent', ''),
            ];
        }
        ksort($out);

        return $out;
    }

    /**
     * A top-level scalar from theme.yml ("version: 2.1.0"), without a YAML dependency.
     *
     * @param string $yaml
     * @param string $key
     * @param string $default
     *
     * @return string
     */
    private static function yamlScalar($yaml, $key, $default)
    {
        if (preg_match('/^' . preg_quote($key, '/') . ':[ \t]*(.+?)[ \t]*$/m', $yaml, $m)) {
            $value = trim($m[1], " \t\"'");

            return $value === '' || $value === '~' || $value === 'null' ? $default : $value;
        }

        return $default;
    }

    /**
     * @param string $name technical name
     *
     * @return string
     */
    private static function moduleDisplayName($name)
    {
        if (!method_exists('Module', 'getModuleName')) {
            return $name;
        }
        try {
            $display = Module::getModuleName($name);
            if (is_string($display) && trim($display) !== '') {
                return $display;
            }
        } catch (Exception $e) {
            // Fall through to the technical name.
        } catch (Throwable $e) {
            // Fall through to the technical name.
        }

        return $name;
    }

    /**
     * One item in the contract's key order.
     *
     * @return array
     */
    private static function item($systemName, $name, $version, $enabled)
    {
        return [
            'systemName' => (string) $systemName,
            'name' => (string) $name,
            'version' => (string) $version,
            'enabled' => (bool) $enabled,
        ];
    }

    /**
     * Trims and clamps every field to the contract's limits, drops items without a system name,
     * keeps the first of any duplicate, sorts by systemName (byte order) and caps the list at 500.
     *
     * @param array[] $items
     *
     * @return array[]
     */
    public static function canonicalize(array $items)
    {
        $seen = [];
        $cleaned = [];
        foreach ($items as $item) {
            $systemName = substr(trim((string) $item['systemName']), 0, DeploySealContract::INVENTORY_SYSTEM_NAME_MAX);
            if ($systemName === '' || isset($seen[$systemName])) {
                continue;
            }
            $seen[$systemName] = true;
            $name = self::cut(trim(strip_tags((string) $item['name'])), DeploySealContract::INVENTORY_NAME_MAX);
            $version = self::cut(trim((string) $item['version']), DeploySealContract::INVENTORY_VERSION_MAX);
            $cleaned[] = self::item($systemName, $name === '' ? $systemName : $name, $version === '' ? '0' : $version, !empty($item['enabled']));
        }
        usort($cleaned, function ($a, $b) {
            $byName = strcmp($a['systemName'], $b['systemName']);

            return $byName !== 0 ? $byName : strcmp($a['version'], $b['version']);
        });

        return array_slice($cleaned, 0, DeploySealContract::INVENTORY_MAX_ITEMS);
    }

    /**
     * Cuts a UTF-8 string to a number of characters without splitting one.
     */
    private static function cut($value, $max)
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $max, 'UTF-8') : substr($value, 0, $max);
    }

    /**
     * Compact JSON, slashes and Unicode unescaped.
     *
     * @param mixed $value
     *
     * @return string
     */
    public static function json($value)
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The snapshot the next send would carry.
     *
     * Idempotency (contract section 6): DeploySeal answers 200 with the existing snapshot only for
     * the same items at the same capturedAt on the same environment. capturedAt is therefore the
     * time this state of the shop was first observed: while the items, the site key, the
     * PrestaShop version and the build marker are unchanged since the last send DeploySeal
     * accepted, the snapshot carries that send's capturedAt again, so the six-hourly send never
     * grows the record. Any change is a new observation with a new capturedAt.
     *
     * @param array|null $accepted the observation DeploySeal last accepted for this shop:
     *                             ['observation' => sha256, 'captured_at' => ISO 8601]
     *
     * @return array{body:array,items_json:string,sha256:string,observation:string}
     */
    public static function snapshot(array $settings, Shop $shop, $moduleVersion, $accepted = null)
    {
        $items = self::canonicalize(self::collectItems($shop));
        $itemsJson = self::json($items);
        $sha256 = hash('sha256', $itemsJson);
        $marker = DeploySealBuildMarker::resolve($settings, $moduleVersion);
        $version = substr(DeploySealBuildMarker::sanitize(_PS_VERSION_), 0, DeploySealContract::PLATFORM_VERSION_MAX_LENGTH);
        $version = $version === '' ? 'unknown' : $version;
        $observation = hash('sha256', $sha256 . "\n" . trim($settings[DeploySealSettings::SITE_KEY]) . "\n" . $version . "\n" . $marker['marker']);
        if (is_array($accepted) && isset($accepted['observation'], $accepted['captured_at'])
            && $accepted['observation'] === $observation) {
            // Unchanged since the last send DeploySeal accepted: the same observation, so its time.
            $capturedAt = (string) $accepted['captured_at'];
        } else {
            $now = microtime(true);
            $capturedAt = gmdate('Y-m-d\TH:i:s', (int) $now) . sprintf('.%03dZ', (int) (($now - floor($now)) * 1000));
        }

        return [
            'body' => [
                'platform' => DeploySealContract::PLATFORM,
                'platformVersion' => $version,
                'buildMarker' => $marker['marker'] === '' ? null : $marker['marker'],
                'capturedAt' => $capturedAt,
                'items' => $items,
            ],
            'items_json' => $itemsJson,
            'sha256' => $sha256,
            'observation' => $observation,
        ];
    }

    /**
     * @return string
     */
    public static function endpoint(array $settings)
    {
        return DeploySealSettings::sanitizeApiBase($settings[DeploySealSettings::API_BASE])
            . '/api/v1/sites/' . rawurlencode(trim($settings[DeploySealSettings::SITE_KEY])) . '/inventory';
    }

    /**
     * @return bool true when both keys are present
     */
    public static function canSend(array $settings)
    {
        return trim($settings[DeploySealSettings::SITE_KEY]) !== '' && trim($settings[DeploySealSettings::API_KEY]) !== '';
    }

    /**
     * Sends the snapshot. Never throws; one retry on a transport failure, none on an HTTP answer.
     * When DeploySeal accepts it (200 or 201) the result carries 'accepted', the observation and
     * capturedAt DeploySeal now holds, for the caller to keep; a failed send has none, so the
     * observation accepted before stays.
     *
     * @param array|null $accepted see snapshot()
     *
     * @return array{ok:bool,status:int,error:string,detail:string,id:string,item_count:int,at:int}
     */
    public static function send(array $settings, Shop $shop, $moduleVersion, $accepted = null)
    {
        if (!self::canSend($settings)) {
            return self::failure('not_ready');
        }
        if (!function_exists('curl_init')) {
            return self::failure('no_curl');
        }
        $url = self::endpoint($settings);
        $snapshot = self::snapshot($settings, $shop, $moduleVersion, $accepted);
        $body = self::json($snapshot['body']);
        $headers = [
            'Authorization: Bearer ' . trim($settings[DeploySealSettings::API_KEY]),
            'Accept: application/json',
            'Content-Type: application/json; charset=utf-8',
        ];

        $response = self::post($url, $headers, $body);
        if ($response['transport_error'] !== '') {
            $response = self::post($url, $headers, $body);
        }
        if ($response['transport_error'] !== '') {
            $result = self::failure('transport');
            $result['detail'] = $url . ': ' . $response['transport_error'];

            return $result;
        }

        $result = self::interpret($response['status'], $response['body']);
        if ($result['ok']) {
            $result['accepted'] = ['observation' => $snapshot['observation'], 'captured_at' => $snapshot['body']['capturedAt']];
        }

        return $result;
    }

    /**
     * @return array{status:int,body:string,transport_error:string}
     */
    private static function post($url, array $headers, $body)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $responseBody = curl_exec($ch);
        $error = $responseBody === false ? (string) curl_error($ch) : '';
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['status' => $status, 'body' => $responseBody === false ? '' : (string) $responseBody, 'transport_error' => $error];
    }

    /**
     * Turns the API's answer into a result.
     *
     * @param int $code
     * @param string $body
     *
     * @return array
     */
    public static function interpret($code, $body)
    {
        $data = json_decode((string) $body, true);
        if ($code === 200 || $code === 201) {
            return [
                'ok' => true,
                'status' => $code,
                'error' => '',
                'detail' => '',
                'id' => is_array($data) && isset($data['id']) ? (string) $data['id'] : '',
                'item_count' => is_array($data) && isset($data['itemCount']) ? (int) $data['itemCount'] : -1,
                'at' => time(),
            ];
        }
        $result = self::failure('http');
        $result['status'] = (int) $code;
        if (!in_array($code, [401, 403, 404, 429], true)) {
            $detail = '';
            if (is_array($data)) {
                $detail = isset($data['detail']) ? (string) $data['detail'] : (isset($data['title']) ? (string) $data['title'] : '');
                if (isset($data['errors']) && is_array($data['errors'])) {
                    foreach ($data['errors'] as $field => $errors) {
                        $detail .= ' ' . $field . ': ' . (is_array($errors) ? (string) reset($errors) : (string) $errors);
                        break;
                    }
                }
            }
            $result['detail'] = trim($detail) === '' ? substr(strip_tags((string) $body), 0, 300) : trim($detail);
        }

        return $result;
    }

    /**
     * @param string $error code
     *
     * @return array
     */
    private static function failure($error)
    {
        return ['ok' => false, 'status' => 0, 'error' => $error, 'detail' => '', 'id' => '', 'item_count' => -1, 'at' => time()];
    }
}
