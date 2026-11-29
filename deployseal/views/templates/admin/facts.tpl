{**
 * DeploySeal for PrestaShop
 *
 * What the shop will send: everything section 7 of the DeploySeal install contract asks for.
 *
 * @author    DeploySeal
 * @copyright 2026 DeploySeal
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
<div class="panel" id="deployseal-facts">
  <h3><i class="icon-eye"></i> {l s='What this shop will send' d='Modules.Deployseal.Admin'}</h3>
  {if $ds_multistore_all}
    <div class="alert alert-warning" id="deployseal-multistore-notice">{l s='You are editing the settings every shop inherits. Choose one shop in the multistore menu to see its own origins and tag, or to give it its own site key.' d='Modules.Deployseal.Admin'}</div>
  {/if}
  <p class="help-block">{l s='Compare these values with the environment in DeploySeal. Origins must match exactly. Copy the build marker exactly as shown into the release identifier of the review.' d='Modules.Deployseal.Admin'}</p>
  <table class="table" id="deployseal-facts-table">
    <tbody>
      <tr>
        <th>{l s='Shop' d='Modules.Deployseal.Admin'}</th>
        <td><span id="deployseal-shop">{$ds_shop_name|escape:'htmlall':'UTF-8'}</span></td>
      </tr>
      <tr>
        <th>{l s='Origins to register' d='Modules.Deployseal.Admin'}</th>
        <td id="deployseal-origins">
          {if empty($ds_origins)}
            <span class="text-danger">{l s='No origin could be read from the shop URL. Check Shop Parameters, General, Maintenance and the shop URL settings.' d='Modules.Deployseal.Admin'}</span>
          {else}
            {foreach from=$ds_origins item=origin}
              <div><code class="deployseal-origin">{$origin|escape:'htmlall':'UTF-8'}</code></div>
            {/foreach}
          {/if}
          <p class="help-block">{l s='Taken from the shop URL and the SSL settings. Other addresses of this shop redirect to its main address. If visitors reach the shop on another scheme, host or port, register that too.' d='Modules.Deployseal.Admin'}</p>
        </td>
      </tr>
      <tr>
        <th>{l s='Declared environment label' d='Modules.Deployseal.Admin'}</th>
        <td>
          <code id="deployseal-environment">{$ds_label|escape:'htmlall':'UTF-8'}</code>
          {if !$ds_label_saved}
            <p class="help-block">{l s='Guessed from the shop address. Set Environment label above to change it.' d='Modules.Deployseal.Admin'}</p>
          {/if}
        </td>
      </tr>
      <tr>
        <th>{l s='Build marker emitted now' d='Modules.Deployseal.Admin'}</th>
        <td>
          {if $ds_marker == ''}
            <span class="text-danger" id="deployseal-build">{l s='None: the data-ds-build attribute is left out' d='Modules.Deployseal.Admin'}</span>
          {else}
            <code id="deployseal-build">{$ds_marker|escape:'htmlall':'UTF-8'}</code>
          {/if}
          <p class="help-block">{l s='Source:' d='Modules.Deployseal.Admin'} <span id="deployseal-build-source">{$ds_marker_source|escape:'htmlall':'UTF-8'}</span></p>
          {if $ds_sha_path != ''}
            <p class="help-block">{l s='Git SHA file:' d='Modules.Deployseal.Admin'} <code id="deployseal-sha-path">{$ds_sha_path|escape:'htmlall':'UTF-8'}</code>
              {if $ds_sha_found}
                <span class="text-success" id="deployseal-sha-status">{l s='found, holds a valid SHA' d='Modules.Deployseal.Admin'}</span>
              {else}
                <span class="text-danger" id="deployseal-sha-status">{l s='missing, unreadable or not a valid SHA' d='Modules.Deployseal.Admin'}</span>
              {/if}
            </p>
          {/if}
          {if $ds_marker_warning != ''}
            <div class="alert alert-warning" id="deployseal-build-warning">{$ds_marker_warning|escape:'htmlall':'UTF-8'}</div>
          {/if}
        </td>
      </tr>
      <tr>
        <th>{l s='Versions' d='Modules.Deployseal.Admin'}</th>
        <td id="deployseal-versions">
          PrestaShop <code>{$ds_ps_version|escape:'htmlall':'UTF-8'}</code>
          &middot; {l s='theme' d='Modules.Deployseal.Admin'} <code>{$ds_theme|escape:'htmlall':'UTF-8'}</code>
          &middot; PHP <code>{$ds_php_version|escape:'htmlall':'UTF-8'}</code>
          &middot; {l s='module' d='Modules.Deployseal.Admin'} <code>{$ds_module_version|escape:'htmlall':'UTF-8'}</code>
        </td>
      </tr>
      <tr>
        <th>{l s='Tag that will be rendered' d='Modules.Deployseal.Admin'}</th>
        <td>
          {if $ds_snippet == ''}
            <span class="help-block" id="deployseal-snippet">{l s='Nothing is rendered until a site key is entered.' d='Modules.Deployseal.Admin'}</span>
          {else}
            <pre><code id="deployseal-snippet">{$ds_snippet|escape:'htmlall':'UTF-8'}</code></pre>
            {if !$ds_enabled}
              <div class="alert alert-warning" id="deployseal-not-enabled">{l s='The module is not enabled, so this tag is not rendered yet.' d='Modules.Deployseal.Admin'}</div>
            {/if}
          {/if}
          {if $ds_key_looks_wrong}
            <div class="alert alert-warning" id="deployseal-site-key-warning">{l s='DeploySeal keys start with "ls_" (legacy keys with "ds_"). Check that you copied the public key of the environment.' d='Modules.Deployseal.Admin'}</div>
          {/if}
          <p class="help-block">{l s='Placed in the head of every front office page, once.' d='Modules.Deployseal.Admin'}
            {if $ds_load_in_bo}{l s='Also in the back office, for signed-in employees.' d='Modules.Deployseal.Admin'}{else}{l s='Not in the back office.' d='Modules.Deployseal.Admin'}{/if}
          </p>
          <p class="help-block">{l s='This must be the only DeploySeal tag on the page: remove any snippet pasted into the theme or another module, or DeploySeal will warn that two install paths are live.' d='Modules.Deployseal.Admin'}</p>
        </td>
      </tr>
      <tr>
        <th>{l s='Live, Stale or Not seen' d='Modules.Deployseal.Admin'}</th>
        <td>
          <a href="{$ds_app_url|escape:'htmlall':'UTF-8'}" target="_blank" rel="noopener noreferrer" id="deployseal-app-link">{l s='Open DeploySeal to see whether this environment is Live, Stale or Not seen' d='Modules.Deployseal.Admin'}</a>
          &middot; <a href="{$ds_docs_url|escape:'htmlall':'UTF-8'}" target="_blank" rel="noopener noreferrer">{l s='Documentation' d='Modules.Deployseal.Admin'}</a>
        </td>
      </tr>
      <tr>
        <th>{l s='Inventory items' d='Modules.Deployseal.Admin'}</th>
        <td>
          <code id="deployseal-inventory-count">{$ds_inv_count|intval}</code>
          ({l s='enabled:' d='Modules.Deployseal.Admin'} <span id="deployseal-inventory-enabled">{$ds_inv_enabled|intval}</span>)
          <p class="help-block">{l s='Fingerprint:' d='Modules.Deployseal.Admin'} <code id="deployseal-inventory-sha">sha256:{$ds_inv_sha|escape:'htmlall':'UTF-8'}</code></p>
          <p class="help-block">{l s='Sent to:' d='Modules.Deployseal.Admin'} <code id="deployseal-inventory-endpoint">{$ds_inv_endpoint|escape:'htmlall':'UTF-8'}</code></p>
          {if !$ds_inv_can_send}
            <div class="alert alert-info" id="deployseal-inventory-notready">{l s='To send the inventory, enter the site key and a DeploySeal API key (Write scope) and save.' d='Modules.Deployseal.Admin'}</div>
          {/if}
          {if $ds_inv_last != ''}
            <p id="deployseal-inventory-last" class="{if $ds_inv_last_ok}text-success{else}text-danger{/if}">{l s='Last send:' d='Modules.Deployseal.Admin'} {$ds_inv_last|escape:'htmlall':'UTF-8'} ({$ds_inv_last_at|escape:'htmlall':'UTF-8'})</p>
          {/if}
        </td>
      </tr>
      <tr>
        <th>{l s='Scheduled send' d='Modules.Deployseal.Admin'}</th>
        <td>
          {if $ds_inv_schedule}
            <span id="deployseal-schedule-state">{l s='On.' d='Modules.Deployseal.Admin'}</span>
            {if $ds_inv_next_at != ''}{l s='Next send due after' d='Modules.Deployseal.Admin'} <span id="deployseal-schedule-next">{$ds_inv_next_at|escape:'htmlall':'UTF-8'}</span>.{else}{l s='Due on the next page view.' d='Modules.Deployseal.Admin'}{/if}
          {else}
            <span id="deployseal-schedule-state">{l s='Off.' d='Modules.Deployseal.Admin'}</span>
          {/if}
          <p class="help-block">{l s='No server cron is needed. When a send is due, the next page view of the shop asks the address below to send, in a separate request, so the visitor is not held up. If your host blocks requests from the server to itself, or the shop is in maintenance mode, call this address from a cron job about every six hours instead. Keep it private.' d='Modules.Deployseal.Admin'}</p>
          <code id="deployseal-cron-url">{$ds_cron_url|escape:'htmlall':'UTF-8'}</code>
        </td>
      </tr>
    </tbody>
  </table>
</div>
