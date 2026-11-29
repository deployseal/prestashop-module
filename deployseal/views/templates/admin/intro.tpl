{**
 * DeploySeal for PrestaShop
 *
 * @author    DeploySeal
 * @copyright 2026 DeploySeal
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
<div class="panel" id="deployseal-intro">
  <h3><i class="icon-info-circle"></i> {l s='DeploySeal' d='Modules.Deployseal.Admin'}</h3>
  <p>{l s='DeploySeal loads a small tester widget on your shop, so testers can report issues on the page during a review and your readiness report can prove which environment and build were tested. Only two settings are required: Enabled and Site key. Everything else already has a sensible default.' d='Modules.Deployseal.Admin'}</p>
  <ol id="deployseal-steps" class="list-unstyled" style="list-style: none; padding-left: 0;">
    <li><strong class="deployseal-step-number">1.</strong> {l s='In DeploySeal, create an environment for this shop and register the origins shown under "What this shop will send".' d='Modules.Deployseal.Admin'} <a href="{$ds_app_url|escape:'htmlall':'UTF-8'}" target="_blank" rel="noopener noreferrer">{l s='Open DeploySeal' d='Modules.Deployseal.Admin'}</a></li>
    <li><strong class="deployseal-step-number">2.</strong> {l s='Paste the public key of that environment into Site key.' d='Modules.Deployseal.Admin'}</li>
    <li><strong class="deployseal-step-number">3.</strong> {l s='Turn Enabled on and save.' d='Modules.Deployseal.Admin'}</li>
    <li><strong class="deployseal-step-number">4.</strong> {l s='Check: open the shop, then see that the environment shows as Live in DeploySeal. Remove any DeploySeal snippet pasted into the theme or another module, or DeploySeal will warn that two install paths are live.' d='Modules.Deployseal.Admin'}</li>
  </ol>
</div>
