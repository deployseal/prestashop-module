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
 * The scheduled-send address: index.php?fc=module&module=deployseal&controller=cron&token=...
 * The module asks it to send when a send is due (no server cron needed); a cron job may call it too.
 * Answers JSON; anything without the right token is a 403 and sends nothing.
 */
class DeploySealCronModuleFrontController extends ModuleFrontController
{
    /** @var bool */
    public $ssl = false;

    public function init()
    {
        parent::init();
        // No page layout: the answer is JSON. Set here because the controller's constructor sets
        // $ajax from the request.
        $this->ajax = true;
    }

    public function displayAjax()
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');

        $idShop = (int) $this->context->shop->id;
        $token = (string) Tools::getValue('token');
        if (!($this->module instanceof DeploySeal) || !hash_equals($this->module->cronToken($idShop), $token)) {
            header('HTTP/1.1 403 Forbidden');
            $this->ajaxRender(json_encode(['ok' => false]));

            return;
        }

        // The module's own request gives up after half a second; the send carries on.
        ignore_user_abort(true);
        $result = $this->module->runScheduledSend($this->context->shop);
        $this->ajaxRender(json_encode(['ok' => (bool) $result['ok'], 'status' => (int) $result['status']]));
    }
}
