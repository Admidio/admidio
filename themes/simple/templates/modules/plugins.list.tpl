{* The whole list content, so the state toggle of a plugin without its own menu entry can replace
   it after an AJAX enable/disable without reloading the page. A plugin with a menu entry reloads
   the page outright instead, since the menu is not part of this fragment. *}
<div id="adm_plugins_list">
{if !$canManageInstallation}
    <div class="alert alert-info">{$l10n->get('SYS_PLUGINS_ARE_MANAGED_BY_THE_PARENT_ORGANIZATION')}</div>
{/if}
{* The plugins that threw while they were loaded. Without this they would merely be absent. *}
{if count($failures) > 0}
    <div class="alert alert-danger" id="adm_plugins_failures">
        <i class="bi bi-exclamation-circle-fill"></i> {$l10n->get('SYS_PLUGIN_LOAD_FAILED')}
        <ul class="mb-0">
            {foreach $failures as $failedPlugin => $failureReason}
                <li><strong>{$failedPlugin}</strong>: {$failureReason}</li>
            {/foreach}
        </ul>
    </div>
{/if}
{include 'sys-template-parts/plugins.crashed.tpl'}

<!-- for big screens: Table -->
<div class="d-none d-md-block">
    <div class="table-responsive" id="adm_plugins_table">
        <table id="adm_table_plugins" class="table table-condensed table-hover" style="max-width: 100%;">
            <thead>
                <tr>
                    <th style="width: 1%;">&nbsp;</th> {* the enabled switch *}
                    <th style="width: 20%; white-space: nowrap;">{$l10n->get('SYS_NAME')}</th>
                    <th>{$l10n->get('SYS_DESCRIPTION')}</th>
                    <th class="text-nowrap">{$l10n->get('SYS_VERSION')}</th>
                    <th>&nbsp;</th> {* actions *}
                </tr>
            </thead>
            {foreach $list as $pluginNode}
                <tbody>
                    <tr class="admidio-group-heading">
                        <td id="adm_plugin_group_{$pluginNode.id}" colspan="5">
                            <a id="adm_plugin_caret_{$pluginNode.id}" class="admidio-icon-link admidio-open-close-caret" data-target="adm_plugin_entries_{$pluginNode.id}">
                                <i class="bi bi-caret-down-fill"></i>
                            </a> {$pluginNode.name}
                        </td>
                    </tr>
                </tbody>
                <tbody id="adm_plugin_entries_{$pluginNode.id}">
                    {foreach $pluginNode.entries as $pluginEntry}
                        <tr id="adm_plugin_entry_{$pluginEntry.id}" data-uuid="{$pluginEntry.id}">
                            {* The switch displays the current state in every organization. *}
                            <td class="text-center">
                                {if $pluginEntry.toggle && $canManageInstallation}
                                    <a class="admidio-icon-link {$pluginEntry.toggle.class}" href="javascript:void(0);"
                                       onclick="{$pluginEntry.toggle.dataHref|escape:'html'}"
                                       data-prerelease-confirmation="{$pluginEntry.toggle.prereleaseConfirmation|escape:'html'}"
                                       data-bs-toggle="tooltip" title="{$pluginEntry.toggle.tooltip|escape:'html'}"
                                       aria-label="{$pluginEntry.toggle.tooltip|escape:'html'}">
                                        <i class="{$pluginEntry.toggle.icon} fs-5"></i></a>
                                {elseif $pluginEntry.toggle}
                                    <button type="button" class="btn p-0 border-0 text-body-secondary" disabled
                                            aria-label="{$pluginEntry.toggle.label|escape:'html'}">
                                        <i class="{$pluginEntry.toggle.icon} fs-5" aria-hidden="true"></i>
                                    </button>
                                {/if}
                            </td>
                            <td style="white-space: nowrap;">
                                {if $pluginEntry.icon neq ''}<i class="bi {$pluginEntry.icon}"></i>{/if}
                                <strong>{$pluginEntry.name}</strong>
                            </td>
                            <td>
                                {$pluginEntry.description}
                                {include 'modules/plugins.author.tpl' data=$pluginEntry}
                                {* Nothing is wrong with the plugin here, so this is not a diagnostic. *}
                                {foreach $pluginEntry.notes as $note}
                                    <div class="text-warning-emphasis"><small><i class="bi bi-info-circle"></i> {$note}</small></div>
                                {/foreach}
                                {* Developer diagnostics in English, not a translated message. *}
                                {foreach $pluginEntry.diagnostics as $diagnostic}
                                    <div class="text-danger"><small><code>{$diagnostic}</code></small></div>
                                {/foreach}
                            </td>
                            <td>
                                {include 'modules/plugins.version.tpl' data=$pluginEntry}
                            </td>
                            <td class="text-end">
                                {if $canManageInstallation}
                                    {include 'sys-template-parts/list.functions.tpl' listId='plugins' data=$pluginEntry}
                                {elseif $pluginEntry.actions}
                                    {include 'sys-template-parts/list.action.tpl' actionItem=$pluginEntry.actions[0] actionClass='admidio-icon-link'}
                                {/if}
                            </td>
                        </tr>
                    {/foreach}
                </tbody>
            {/foreach}
        </table>
    </div>
</div>

<!-- for small screens: Cards -->
<div class="d-block d-md-none admidio-margin-bottom">
    <div class="accordion" id="adm_plugins_accordion">
    {foreach $list as $pluginNode name=outer}
        <div class="accordion-item">
            <h2 class="accordion-header" id="heading_{$pluginNode.id}">
                <button class="accordion-button{if not ($smarty.foreach.outer.first)} collapsed{/if}" type="button" data-bs-toggle="collapse" data-bs-target="#collapse_{$pluginNode.id}" aria-expanded="{if $smarty.foreach.outer.first}true{else}false{/if}" aria-controls="collapse_{$pluginNode.id}">
                    {$pluginNode.name}
                </button>
            </h2>
            <div class="accordion-collapse collapse{if $smarty.foreach.outer.first} show{/if}" id="collapse_{$pluginNode.id}" aria-labelledby="heading_{$pluginNode.id}" data-bs-parent="#adm_plugins_accordion">
                <div class="accordion-body">
                {foreach $pluginNode.entries as $pluginEntry}
                    <div class="card admidio-accordion-field-group" id="adm_plugin_card_entry_{$pluginEntry.id}" data-uuid="{$pluginEntry.id}">
                        <div class="card-header">
                            {if $pluginEntry.toggle && $canManageInstallation}
                                <a class="admidio-icon-link {$pluginEntry.toggle.class}" href="javascript:void(0);"
                                   onclick="{$pluginEntry.toggle.dataHref|escape:'html'}"
                                   data-prerelease-confirmation="{$pluginEntry.toggle.prereleaseConfirmation|escape:'html'}"
                                   data-bs-toggle="tooltip" title="{$pluginEntry.toggle.tooltip|escape:'html'}"
                                   aria-label="{$pluginEntry.toggle.tooltip|escape:'html'}">
                                    <i class="{$pluginEntry.toggle.icon}"></i></a>
                            {elseif $pluginEntry.toggle}
                                <button type="button" class="btn p-0 border-0 text-body-secondary" disabled
                                        aria-label="{$pluginEntry.toggle.label|escape:'html'}">
                                    <i class="{$pluginEntry.toggle.icon}" aria-hidden="true"></i>
                                </button>
                            {/if}
                            {if $pluginEntry.icon neq ''}<i class="bi {$pluginEntry.icon}"></i>{/if} {$pluginEntry.name}
                            {if $canManageInstallation}
                                <div class="float-end">
                                    {include 'sys-template-parts/list.functions.tpl' listId='plugins' listRow=$pluginEntry cardActions=true data=['uuid' => "mobile_{$pluginEntry.id}", 'actions' => $pluginEntry.actions]}
                                </div>
                            {elseif $pluginEntry.actions}
                                <div class="float-end">
                                    {include 'sys-template-parts/list.action.tpl' actionItem=$pluginEntry.actions[0] actionClass='admidio-icon-link'}
                                </div>
                            {/if}
                        </div>
                        <div class="card-body">
                            <div id="adm_plugin_card_entry_{$pluginEntry.id}_description">
                                <strong>{$l10n->get('SYS_DESCRIPTION')}:</strong>
                                <p>{$pluginEntry.description}</p>
                                {include 'modules/plugins.author.tpl' data=$pluginEntry}
                                {foreach $pluginEntry.notes as $note}
                                    <p class="text-warning-emphasis"><small><i class="bi bi-info-circle"></i> {$note}</small></p>
                                {/foreach}
                                {foreach $pluginEntry.diagnostics as $diagnostic}
                                    <p class="text-danger"><small><code>{$diagnostic}</code></small></p>
                                {/foreach}
                            </div>
                            <div id="adm_plugin_card_entry_{$pluginEntry.id}_version">
                                <strong>{$l10n->get('SYS_VERSION')}:</strong>
                                <div>{include 'modules/plugins.version.tpl' data=$pluginEntry}</div>
                            </div>
                        </div>
                    </div>
                {/foreach}
                </div>
            </div>
        </div>
    {/foreach}
    </div>
</div>
</div>
