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

require_once __DIR__ . '/classes/DeploySealContract.php';
require_once __DIR__ . '/classes/DeploySealGitSha.php';
require_once __DIR__ . '/classes/DeploySealEnvironmentLabel.php';
require_once __DIR__ . '/classes/DeploySealOrigins.php';
require_once __DIR__ . '/classes/DeploySealSnippet.php';
require_once __DIR__ . '/classes/DeploySealBuildMarker.php';
require_once __DIR__ . '/classes/DeploySealSettings.php';
require_once __DIR__ . '/classes/DeploySealInventory.php';

/**
 * The module: the tag in the front office head (displayHeader), optionally in the back office head
 * (displayBackOfficeHeader), the configuration page, and the platform inventory.
 */
class DeploySeal extends Module
{
    /** How long a due scheduled send is held for the request to the shop itself before it is tried again. */
    public const SCHEDULE_CLAIM_SECONDS = 600;

    /** @var bool one tag per page */
    private static $tagRendered = false;

    public function __construct()
    {
        $this->name = 'deployseal';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'DeploySeal';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.99.99'];

        parent::__construct();

        $this->displayName = $this->trans('DeploySeal', [], 'Modules.Deployseal.Admin');
        $this->description = $this->trans('Loads the DeploySeal tester widget on your shop so testers can report issues during a review, and declares which environment and build they are testing.', [], 'Modules.Deployseal.Admin');
        $this->confirmUninstall = $this->trans('Remove DeploySeal and all of its settings from this shop?', [], 'Modules.Deployseal.Admin');
    }

    public function isUsingNewTranslationSystem()
    {
        return true;
    }

    public function install()
    {
        if (!parent::install()
            || !$this->registerHook('displayHeader')
            || !$this->registerHook('displayBackOfficeHeader')) {
            return false;
        }
        foreach (DeploySealSettings::defaults() as $key => $value) {
            if (Configuration::getGlobalValue($key) === false) {
                Configuration::updateGlobalValue($key, $value);
            }
        }
        if (!Configuration::getGlobalValue(DeploySealSettings::CRON_SECRET)) {
            Configuration::updateGlobalValue(DeploySealSettings::CRON_SECRET, bin2hex(random_bytes(32)));
        }

        return true;
    }

    public function uninstall()
    {
        foreach (DeploySealSettings::allKeys() as $key) {
            Configuration::deleteByName($key);
        }

        return parent::uninstall();
    }

    // ---------------------------------------------------------------------------------------------
    // The tag
    // ---------------------------------------------------------------------------------------------

    /**
     * Front office <head>.
     */
    public function hookDisplayHeader($params)
    {
        $this->scheduleInventoryIfDue();

        return $this->renderTag();
    }

    /**
     * Back office <head>: only for a signed-in employee, only when "Also load in the back office" is on.
     */
    public function hookDisplayBackOfficeHeader($params)
    {
        if (!isset($this->context->employee) || !Validate::isLoadedObject($this->context->employee)
            || !$this->context->employee->isLoggedBack()) {
            return '';
        }
        $this->scheduleInventoryIfDue();
        if (Configuration::get(DeploySealSettings::LOAD_IN_BO) !== '1') {
            return '';
        }

        return $this->renderTag();
    }

    /**
     * @return string the tag once per page, or nothing (disabled, no site key, already rendered)
     */
    private function renderTag()
    {
        if (self::$tagRendered) {
            return '';
        }
        $settings = DeploySealSettings::get();
        if ($settings[DeploySealSettings::ENABLED] !== '1') {
            return '';
        }
        $tag = $this->tagFor($settings, $this->context->shop);
        if ($tag === '') {
            return '';
        }
        self::$tagRendered = true;

        return "\n" . $tag . "\n";
    }

    /**
     * @return string the exact tag these settings render on this shop
     */
    private function tagFor(array $settings, Shop $shop)
    {
        $marker = DeploySealBuildMarker::resolve($settings, $this->version);

        return DeploySealSnippet::build(
            $settings[DeploySealSettings::SITE_KEY],
            DeploySealSettings::effectiveEnvironmentLabel($settings, $shop),
            $marker['marker'],
            $this->version
        );
    }

    // ---------------------------------------------------------------------------------------------
    // Scheduled inventory: no server cron needed
    // ---------------------------------------------------------------------------------------------

    /**
     * The secret part of the scheduled-send address of a shop.
     *
     * @param int $idShop
     *
     * @return string
     */
    public function cronToken($idShop)
    {
        $secret = (string) Configuration::getGlobalValue(DeploySealSettings::CRON_SECRET);
        if ($secret === '') {
            $secret = _COOKIE_KEY_;
        }

        return substr(hash_hmac('sha256', 'deployseal-inventory|' . (int) $idShop, $secret), 0, 32);
    }

    /**
     * @param int $idShop
     *
     * @return string the scheduled-send address of a shop
     */
    public function cronUrl($idShop)
    {
        return $this->context->link->getModuleLink($this->name, 'cron', ['token' => $this->cronToken($idShop)], null, null, (int) $idShop);
    }

    /**
     * When the schedule is on and a send is due, holds the slot for ten minutes and, once the page
     * is done, asks the shop's own scheduled-send address to send (a request with a half-second
     * timeout, so a visitor is never held up for longer). The address sends and books the next
     * send six hours later. Owners whose host blocks such requests can call the address from a cron.
     */
    private function scheduleInventoryIfDue()
    {
        $settings = DeploySealSettings::get();
        if ($settings[DeploySealSettings::INV_SCHEDULE] !== '1' || !DeploySealInventory::canSend($settings)) {
            return;
        }
        $idShop = (int) $this->context->shop->id;
        if ((int) $this->shopValue(DeploySealSettings::INV_NEXT, $idShop) > time()) {
            return;
        }
        $this->setShopValue(DeploySealSettings::INV_NEXT, (string) (time() + self::SCHEDULE_CLAIM_SECONDS), $idShop);
        register_shutdown_function([__CLASS__, 'requestScheduledSend'], $this->cronUrl($idShop));
    }

    /**
     * @param string $url
     */
    public static function requestScheduledSend($url)
    {
        if (!function_exists('curl_init')) {
            return;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT_MS => 500,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        curl_exec($ch);
        curl_close($ch);
    }

    /**
     * Sends the inventory of a shop and books the next send. Called by the scheduled-send address.
     *
     * @param Shop $shop
     *
     * @return array the result
     */
    public function runScheduledSend(Shop $shop)
    {
        $settings = DeploySealSettings::get((int) $shop->id);
        $result = DeploySealInventory::send($settings, $shop, $this->version, $this->acceptedObservation((int) $shop->id));
        $this->rememberResult($result, (int) $shop->id);
        $this->setShopValue(DeploySealSettings::INV_NEXT, (string) (time() + DeploySealContract::INVENTORY_PERIOD_SECONDS), (int) $shop->id);

        return $result;
    }

    /**
     * Per-shop bookkeeping values: stored for the shop when multistore is on, globally otherwise.
     */
    private function shopValue($key, $idShop)
    {
        if (Shop::isFeatureActive()) {
            return Configuration::get($key, null, Shop::getGroupFromShop($idShop), $idShop);
        }

        return Configuration::getGlobalValue($key);
    }

    private function setShopValue($key, $value, $idShop)
    {
        if (Shop::isFeatureActive()) {
            Configuration::updateValue($key, $value, false, Shop::getGroupFromShop($idShop), $idShop);
        } else {
            Configuration::updateGlobalValue($key, $value);
        }
    }

    /**
     * Stores a send result for the page and, when DeploySeal accepted the send, the observation
     * and capturedAt it now holds (a failed send keeps the one before).
     */
    private function rememberResult(array $result, $idShop)
    {
        if (!empty($result['ok']) && isset($result['accepted']) && is_array($result['accepted'])) {
            $this->setShopValue(DeploySealSettings::INV_ACCEPTED, json_encode($result['accepted']), $idShop);
        }
        unset($result['accepted']);
        $this->setShopValue(DeploySealSettings::INV_LAST, json_encode($result), $idShop);
    }

    /**
     * @param int $idShop
     *
     * @return array|null the observation DeploySeal last accepted for this shop
     */
    private function acceptedObservation($idShop)
    {
        $accepted = json_decode((string) $this->shopValue(DeploySealSettings::INV_ACCEPTED, $idShop), true);

        return is_array($accepted) && isset($accepted['observation'], $accepted['captured_at'])
            && is_string($accepted['observation']) && is_string($accepted['captured_at']) ? $accepted : null;
    }

    // ---------------------------------------------------------------------------------------------
    // Configuration page
    // ---------------------------------------------------------------------------------------------

    public function getContent()
    {
        $output = '';
        if (Tools::isSubmit('submitDeploySealSendInventory')) {
            $output .= $this->processSendNow();
        } elseif (Tools::isSubmit('submitDeploySeal')) {
            $output .= $this->processSave();
        }

        $settings = DeploySealSettings::get();
        $shop = $this->context->shop;

        return $output
            . $this->renderIntro()
            . $this->renderForm('essentials', [$this->essentialsForm()], $settings)
            . $this->renderFacts($settings, $shop)
            . $this->renderForm('advanced', [$this->advancedForm($shop), $this->inventoryForm($settings)], $settings);
    }

    /**
     * Saves the fields the submitted form carries; the other form's fields keep their values.
     *
     * @return string
     */
    private function processSave()
    {
        $errors = [];
        $before = DeploySealSettings::get();
        $put = function ($key, $value) {
            Configuration::updateValue($key, $value);
        };

        if (Tools::getIsset(DeploySealSettings::ENABLED)) {
            $put(DeploySealSettings::ENABLED, (int) Tools::getValue(DeploySealSettings::ENABLED) === 1 ? '1' : '0');
        }
        if (Tools::getIsset(DeploySealSettings::SITE_KEY)) {
            $put(DeploySealSettings::SITE_KEY, DeploySealSettings::sanitizeSiteKey(Tools::getValue(DeploySealSettings::SITE_KEY)));
        }
        if (Tools::getIsset(DeploySealSettings::ENV_LABEL)) {
            $put(DeploySealSettings::ENV_LABEL, DeploySealEnvironmentLabel::slugify(Tools::getValue(DeploySealSettings::ENV_LABEL)));
        }
        if (Tools::getIsset(DeploySealSettings::BUILD_SOURCE)) {
            $source = (string) Tools::getValue(DeploySealSettings::BUILD_SOURCE);
            $put(DeploySealSettings::BUILD_SOURCE, in_array($source, DeploySealBuildMarker::sources(), true) ? $source : DeploySealBuildMarker::SOURCE_AUTO);
        }
        if (Tools::getIsset(DeploySealSettings::SHA_FILE)) {
            $path = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) Tools::getValue(DeploySealSettings::SHA_FILE)));
            $put(DeploySealSettings::SHA_FILE, substr($path, 0, 255));
        }
        if (Tools::getIsset(DeploySealSettings::MANUAL_BUILD)) {
            $put(DeploySealSettings::MANUAL_BUILD, DeploySealBuildMarker::clamp(DeploySealBuildMarker::sanitize(Tools::getValue(DeploySealSettings::MANUAL_BUILD))));
        }
        if (Tools::getIsset(DeploySealSettings::LOAD_IN_BO)) {
            $put(DeploySealSettings::LOAD_IN_BO, (int) Tools::getValue(DeploySealSettings::LOAD_IN_BO) === 1 ? '1' : '0');
        }
        if (Tools::getIsset(DeploySealSettings::API_BASE)) {
            $raw = trim((string) Tools::getValue(DeploySealSettings::API_BASE));
            $base = DeploySealSettings::sanitizeApiBase($raw);
            if ($raw !== '' && rtrim($raw, '/') !== $base) {
                $errors[] = $this->trans('The API base must be an absolute http or https address. The default address is used instead.', [], 'Modules.Deployseal.Admin');
            }
            $put(DeploySealSettings::API_BASE, $base);
        }
        if ((int) Tools::getValue('DEPLOYSEAL_API_KEY_CLEAR') === 1) {
            $put(DeploySealSettings::API_KEY, '');
        } elseif (Tools::getIsset(DeploySealSettings::API_KEY)) {
            $key = trim((string) preg_replace('/\s+/', '', (string) Tools::getValue(DeploySealSettings::API_KEY)));
            if ($key !== '') {
                $put(DeploySealSettings::API_KEY, substr($key, 0, 200));
            }
        }
        if (Tools::getIsset(DeploySealSettings::INV_SCHEDULE)) {
            $on = (int) Tools::getValue(DeploySealSettings::INV_SCHEDULE) === 1;
            $put(DeploySealSettings::INV_SCHEDULE, $on ? '1' : '0');
            if ($on && $before[DeploySealSettings::INV_SCHEDULE] !== '1') {
                // Turned on: the first scheduled send is due on the next page view.
                $this->setShopValue(DeploySealSettings::INV_NEXT, '0', (int) $this->context->shop->id);
            }
        }

        $out = $this->displayConfirmation($this->trans('Settings saved.', [], 'Modules.Deployseal.Admin'));
        foreach ($errors as $error) {
            $out .= $this->displayError(htmlspecialchars($error, ENT_QUOTES, 'UTF-8'));
        }

        return $out;
    }

    /**
     * "Send inventory now": sends with the stored settings and shows the answer.
     *
     * @return string
     */
    private function processSendNow()
    {
        $shop = $this->context->shop;
        $result = DeploySealInventory::send(DeploySealSettings::get(), $shop, $this->version, $this->acceptedObservation((int) $shop->id));
        $this->rememberResult($result, (int) $shop->id);
        $message = htmlspecialchars($this->inventoryMessage($result), ENT_QUOTES, 'UTF-8');

        return '<div id="deployseal-inventory-result">'
            . ($result['ok'] ? $this->displayConfirmation($message) : $this->displayError($message))
            . '</div>';
    }

    /**
     * A send result in words.
     *
     * @return string
     */
    public function inventoryMessage(array $r)
    {
        if (!empty($r['ok'])) {
            $params = [
                '%code%' => (int) $r['status'],
                '%count%' => (int) $r['item_count'] < 0 ? '?' : (string) (int) $r['item_count'],
                '%id%' => (string) $r['id'],
            ];
            if ((int) $r['status'] === 201) {
                return $this->trans('Inventory sent: HTTP %code%. %count% items recorded as snapshot %id%, a new observation.', $params, 'Modules.Deployseal.Admin');
            }

            return $this->trans('Inventory sent: HTTP %code%. %count% items, already on record as snapshot %id%.', $params, 'Modules.Deployseal.Admin');
        }
        switch (isset($r['error']) ? $r['error'] : '') {
            case 'not_ready':
                return $this->trans('Inventory not sent: enter the site key and a DeploySeal API key (Write scope) and save before sending.', [], 'Modules.Deployseal.Admin');
            case 'no_curl':
                return $this->trans('Inventory not sent: the PHP curl extension is not available on this server.', [], 'Modules.Deployseal.Admin');
            case 'transport':
                return $this->trans('Inventory not sent: could not reach %detail%', ['%detail%' => (string) $r['detail']], 'Modules.Deployseal.Admin');
        }
        switch ((int) $r['status']) {
            case 401:
                return $this->trans('Inventory not sent: HTTP 401. The API key was not accepted (unknown or revoked). Paste a current key.', [], 'Modules.Deployseal.Admin');
            case 403:
                return $this->trans('Inventory not sent: HTTP 403. The API key does not carry the Write scope this call needs.', [], 'Modules.Deployseal.Admin');
            case 404:
                return $this->trans('Inventory not sent: HTTP 404. No environment of the API key\'s organisation has this site key. Check that both keys belong to the same DeploySeal organisation.', [], 'Modules.Deployseal.Admin');
            case 429:
                return $this->trans('Inventory not sent: HTTP 429. Too many requests; the scheduled send will try again later.', [], 'Modules.Deployseal.Admin');
        }

        return $this->trans('Inventory not sent: HTTP %code%. %detail%', ['%code%' => (int) $r['status'], '%detail%' => (string) $r['detail']], 'Modules.Deployseal.Admin');
    }

    /**
     * @return string
     */
    private function renderIntro()
    {
        $this->context->smarty->assign([
            'ds_app_url' => DeploySealContract::APP_URL,
        ]);

        return $this->display(__FILE__, 'views/templates/admin/intro.tpl');
    }

    /**
     * "What this shop will send": everything contract section 7 asks for.
     *
     * @return string
     */
    private function renderFacts(array $settings, Shop $shop)
    {
        $marker = DeploySealBuildMarker::resolve($settings, $this->version);
        $themes = DeploySealInventory::themes();
        $theme = (string) $shop->theme_name;
        $snapshot = DeploySealInventory::snapshot($settings, $shop, $this->version, $this->acceptedObservation((int) $shop->id));
        $items = $snapshot['body']['items'];
        $enabledCount = 0;
        foreach ($items as $item) {
            $enabledCount += $item['enabled'] ? 1 : 0;
        }
        $last = json_decode((string) $this->shopValue(DeploySealSettings::INV_LAST, (int) $shop->id), true);
        $next = (int) $this->shopValue(DeploySealSettings::INV_NEXT, (int) $shop->id);
        $dateFormat = $this->context->language->date_format_full;

        $this->context->smarty->assign([
            'ds_multistore_all' => Shop::isFeatureActive() && Shop::getContext() !== Shop::CONTEXT_SHOP,
            'ds_shop_name' => (string) $shop->name,
            'ds_origins' => DeploySealOrigins::forShop($shop),
            'ds_label' => DeploySealSettings::effectiveEnvironmentLabel($settings, $shop),
            'ds_label_derived' => DeploySealSettings::derivedEnvironmentLabel($shop),
            'ds_label_saved' => $settings[DeploySealSettings::ENV_LABEL] !== '',
            'ds_marker' => $marker['marker'],
            'ds_marker_source' => $this->markerDescription($marker['description']),
            'ds_marker_warning' => $this->markerWarning($marker['warning']),
            'ds_sha_path' => $marker['sha_path'],
            'ds_sha_found' => $marker['sha_found'],
            'ds_ps_version' => _PS_VERSION_,
            'ds_php_version' => PHP_VERSION,
            'ds_theme' => $theme . (isset($themes[$theme]) ? ' ' . $themes[$theme]['version'] : ''),
            'ds_module_version' => $this->version,
            'ds_snippet' => $this->tagFor($settings, $shop),
            'ds_enabled' => $settings[DeploySealSettings::ENABLED] === '1',
            'ds_load_in_bo' => $settings[DeploySealSettings::LOAD_IN_BO] === '1',
            'ds_key_looks_wrong' => DeploySealSettings::siteKeyLooksWrong($settings[DeploySealSettings::SITE_KEY]),
            'ds_app_url' => DeploySealContract::APP_URL,
            'ds_docs_url' => DeploySealContract::DOCS_URL,
            'ds_inv_count' => count($items),
            'ds_inv_enabled' => $enabledCount,
            'ds_inv_sha' => $snapshot['sha256'],
            'ds_inv_endpoint' => DeploySealInventory::endpoint($settings),
            'ds_inv_can_send' => DeploySealInventory::canSend($settings),
            'ds_inv_schedule' => $settings[DeploySealSettings::INV_SCHEDULE] === '1',
            'ds_inv_last' => is_array($last) ? $this->inventoryMessage($last) : '',
            'ds_inv_last_ok' => is_array($last) && !empty($last['ok']),
            'ds_inv_last_at' => is_array($last) && !empty($last['at']) ? date($dateFormat, (int) $last['at']) : '',
            'ds_inv_next_at' => $next > time() ? date($dateFormat, $next) : '',
            'ds_cron_url' => $this->cronUrl((int) $shop->id),
        ]);

        return $this->display(__FILE__, 'views/templates/admin/facts.tpl');
    }

    private function markerDescription($code)
    {
        switch ($code) {
            case 'platform':
                return $this->trans('the PrestaShop version', [], 'Modules.Deployseal.Admin');
            case 'module':
                return $this->trans('the version of this module', [], 'Modules.Deployseal.Admin');
            case 'git_sha':
                return $this->trans('the git SHA in the file below', [], 'Modules.Deployseal.Admin');
            case 'git_sha_missing':
                return $this->trans('the git SHA, which could not be read, so no marker is emitted', [], 'Modules.Deployseal.Admin');
            case 'manual':
                return $this->trans('the manual marker', [], 'Modules.Deployseal.Admin');
            case 'manual_empty':
                return $this->trans('the manual marker, which is empty, so no marker is emitted', [], 'Modules.Deployseal.Admin');
            case 'auto_sha':
                return $this->trans('the PrestaShop version plus the short git SHA', [], 'Modules.Deployseal.Admin');
            default:
                return $this->trans('the PrestaShop version (no git SHA could be read, so there is no "+sha" part)', [], 'Modules.Deployseal.Admin');
        }
    }

    private function markerWarning($code)
    {
        switch ($code) {
            case 'git_sha_missing':
                return $this->trans('The build marker source is "Git SHA from a file" but no SHA could be read. The data-ds-build attribute is left out until the file exists and its first line holds a 7 to 40 character hex SHA.', [], 'Modules.Deployseal.Admin');
            case 'manual_empty':
                return $this->trans('The build marker source is "Manual" but the manual marker is empty. The data-ds-build attribute is left out.', [], 'Modules.Deployseal.Admin');
            case 'auto_no_sha':
                return $this->trans('No git SHA could be read, so the marker will not change between deployments of the same PrestaShop version. Point "Git SHA file" under Advanced at a file your deployment writes the commit into.', [], 'Modules.Deployseal.Admin');
            default:
                return '';
        }
    }

    /**
     * @param string $id
     * @param array $forms
     * @param array $settings
     *
     * @return string
     */
    private function renderForm($id, array $forms, array $settings)
    {
        $values = $settings;
        $values[DeploySealSettings::API_KEY] = '';
        $values['DEPLOYSEAL_API_KEY_CLEAR'] = 0;
        $values[DeploySealSettings::API_BASE] = DeploySealSettings::sanitizeApiBase($settings[DeploySealSettings::API_BASE]);

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->table = 'deployseal_' . $id;
        $helper->identifier = 'id_deployseal';
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->submit_action = 'submitDeploySeal';
        $helper->show_toolbar = false;
        $helper->tpl_vars = [
            'fields_value' => $values,
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        return $helper->generateForm($forms);
    }

    private function switchValues()
    {
        return [
            ['id' => 'active_on', 'value' => 1, 'label' => $this->trans('Yes', [], 'Modules.Deployseal.Admin')],
            ['id' => 'active_off', 'value' => 0, 'label' => $this->trans('No', [], 'Modules.Deployseal.Admin')],
        ];
    }

    private function essentialsForm()
    {
        return ['form' => [
            'legend' => ['title' => $this->trans('Essentials', [], 'Modules.Deployseal.Admin'), 'icon' => 'icon-cogs'],
            'input' => [
                [
                    'type' => 'switch',
                    'label' => $this->trans('Enabled', [], 'Modules.Deployseal.Admin'),
                    'name' => DeploySealSettings::ENABLED,
                    'is_bool' => true,
                    'values' => $this->switchValues(),
                    'desc' => $this->trans('Render the DeploySeal widget tag on the shop. Nothing is rendered while this is off.', [], 'Modules.Deployseal.Admin'),
                ],
                [
                    'type' => 'text',
                    'label' => $this->trans('Site key', [], 'Modules.Deployseal.Admin'),
                    'name' => DeploySealSettings::SITE_KEY,
                    'class' => 'fixed-width-xxl',
                    'placeholder' => 'ls_...',
                    'desc' => $this->trans('The environment\'s public key. It starts with "ls_" (legacy keys start with "ds_"). It is not a secret: it only works from the environment\'s registered origins. One key per environment: a staging copy of this shop gets its own.', [], 'Modules.Deployseal.Admin'),
                ],
                [
                    'type' => 'text',
                    'label' => $this->trans('Environment label', [], 'Modules.Deployseal.Admin'),
                    'name' => DeploySealSettings::ENV_LABEL,
                    'class' => 'fixed-width-xl',
                    'maxlength' => 64,
                    'desc' => $this->trans('The label this shop declares, for example "staging". Leave it empty to use the guess from the shop\'s address. Lower-case letters, digits and hyphens, up to 32 characters. It is a declaration, not an identifier: the site key decides where evidence lands.', [], 'Modules.Deployseal.Admin'),
                ],
            ],
            'submit' => ['title' => $this->trans('Save', [], 'Modules.Deployseal.Admin'), 'id' => 'deployseal-save-essentials'],
        ]];
    }

    private function advancedForm(Shop $shop)
    {
        $sources = [
            DeploySealBuildMarker::SOURCE_AUTO => $this->trans('PrestaShop version plus git SHA when one can be read (for example 9.0.1+a1b2c3d)', [], 'Modules.Deployseal.Admin'),
            DeploySealBuildMarker::SOURCE_PLATFORM => $this->trans('PrestaShop version only (for example 9.0.1)', [], 'Modules.Deployseal.Admin'),
            DeploySealBuildMarker::SOURCE_MODULE => $this->trans('Module version (for example 1.0.0)', [], 'Modules.Deployseal.Admin'),
            DeploySealBuildMarker::SOURCE_GIT_SHA => $this->trans('Git SHA from a file (the file below)', [], 'Modules.Deployseal.Admin'),
            DeploySealBuildMarker::SOURCE_MANUAL => $this->trans('Manual (typed below)', [], 'Modules.Deployseal.Admin'),
        ];
        $options = [];
        foreach ($sources as $value => $label) {
            $options[] = ['id' => $value, 'name' => $label];
        }

        return ['form' => [
            'legend' => ['title' => $this->trans('Advanced', [], 'Modules.Deployseal.Admin'), 'icon' => 'icon-wrench'],
            'input' => [
                [
                    'type' => 'select',
                    'label' => $this->trans('Build marker source', [], 'Modules.Deployseal.Admin'),
                    'name' => DeploySealSettings::BUILD_SOURCE,
                    'options' => ['query' => $options, 'id' => 'id', 'name' => 'name'],
                    'desc' => $this->trans('Where the "which code is running" marker comes from. Prefer a git SHA when your deployment can write one.', [], 'Modules.Deployseal.Admin'),
                ],
                [
                    'type' => 'text',
                    'label' => $this->trans('Git SHA file', [], 'Modules.Deployseal.Admin'),
                    'name' => DeploySealSettings::SHA_FILE,
                    'class' => 'fixed-width-xxl',
                    'placeholder' => 'var/build-sha.txt',
                    'desc' => $this->trans('A file your deployment writes the commit SHA into: 7 to 40 hex characters on its first line. Relative paths start at the shop\'s root folder. Only a valid SHA is ever read from it.', [], 'Modules.Deployseal.Admin'),
                ],
                [
                    'type' => 'text',
                    'label' => $this->trans('Manual build marker', [], 'Modules.Deployseal.Admin'),
                    'name' => DeploySealSettings::MANUAL_BUILD,
                    'class' => 'fixed-width-xxl',
                    'maxlength' => 64,
                    'desc' => $this->trans('Used when the source is "Manual". One word with no spaces, up to 64 characters. Change it on every deployment.', [], 'Modules.Deployseal.Admin'),
                ],
                [
                    'type' => 'switch',
                    'label' => $this->trans('Also load in the back office', [], 'Modules.Deployseal.Admin'),
                    'name' => DeploySealSettings::LOAD_IN_BO,
                    'is_bool' => true,
                    'values' => $this->switchValues(),
                    'desc' => $this->trans('Off by default. Turn it on only if testers need to report issues inside the back office too. The back office sign-in page never loads the widget.', [], 'Modules.Deployseal.Admin'),
                ],
                [
                    'type' => 'text',
                    'label' => $this->trans('API base', [], 'Modules.Deployseal.Admin'),
                    'name' => DeploySealSettings::API_BASE,
                    'class' => 'fixed-width-xxl',
                    'desc' => $this->trans('The DeploySeal API the platform inventory is sent to. Leave it at https://api.deployseal.com unless you host DeploySeal yourself.', [], 'Modules.Deployseal.Admin'),
                ],
            ],
            'submit' => ['title' => $this->trans('Save', [], 'Modules.Deployseal.Admin'), 'id' => 'deployseal-save-advanced'],
        ]];
    }

    private function inventoryForm(array $settings)
    {
        $stored = $settings[DeploySealSettings::API_KEY] !== '';
        $inputs = [
            [
                'type' => 'password',
                'label' => $this->trans('DeploySeal API key', [], 'Modules.Deployseal.Admin'),
                'name' => DeploySealSettings::API_KEY,
                'class' => 'fixed-width-xxl',
                'desc' => $stored
                    ? $this->trans('A key is stored: %masked%. Leave the box empty to keep it.', ['%masked%' => DeploySealSettings::maskApiKey($settings[DeploySealSettings::API_KEY])], 'Modules.Deployseal.Admin')
                    : $this->trans('An organisation API key with the Write scope (in DeploySeal: Settings, Integrations, API keys). It is only used to send the platform inventory, from this server to DeploySeal.', [], 'Modules.Deployseal.Admin'),
            ],
        ];
        if ($stored) {
            $inputs[] = [
                'type' => 'switch',
                'label' => $this->trans('Remove the stored API key', [], 'Modules.Deployseal.Admin'),
                'name' => 'DEPLOYSEAL_API_KEY_CLEAR',
                'is_bool' => true,
                'values' => $this->switchValues(),
            ];
        }
        $inputs[] = [
            'type' => 'switch',
            'label' => $this->trans('Send inventory on a schedule', [], 'Modules.Deployseal.Admin'),
            'name' => DeploySealSettings::INV_SCHEDULE,
            'is_bool' => true,
            'values' => $this->switchValues(),
            'desc' => $this->trans('Send the inventory about every six hours, so the readiness report can show exactly what was installed while a review was tested. Needs the site key and the API key. No server cron is needed: see "Scheduled send" above.', [], 'Modules.Deployseal.Admin'),
        ];

        return ['form' => [
            'legend' => ['title' => $this->trans('Platform inventory', [], 'Modules.Deployseal.Admin'), 'icon' => 'icon-list'],
            'description' => $this->trans('DeploySeal can record which modules and themes, at which versions, were installed when a release was tested. Only the shop itself can provide this. What is sent: every installed module (technical name, name, version, enabled or not), every theme on disk, the PrestaShop and PHP versions and the build marker. Nothing else: no settings, no customers, no orders.', [], 'Modules.Deployseal.Admin'),
            'input' => $inputs,
            'submit' => ['title' => $this->trans('Save', [], 'Modules.Deployseal.Admin'), 'id' => 'deployseal-save-inventory'],
            'buttons' => [[
                'type' => 'submit',
                'name' => 'submitDeploySealSendInventory',
                'id' => 'deployseal-send-now',
                'title' => $this->trans('Send inventory now', [], 'Modules.Deployseal.Admin'),
                'icon' => 'process-icon-upload',
                'class' => 'pull-right',
            ]],
        ]];
    }
}
