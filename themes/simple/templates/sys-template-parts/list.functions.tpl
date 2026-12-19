{* Lists show at most two icons; cards show all icons from md and use a menu on phones.
   An action with 'pinned' => true is shown as an icon in a list from md in addition to the first one,
   for something the user should not overlook, such as an available update. *}
{assign var=isCard value=$cardActions|default:false}
{* Plugins may change the actions of a list through the list_row_actions hook, which needs the listId.
   A template that has to know the filtered actions beforehand (e.g. to decide whether to render the
   action area at all) calls list_actions itself and passes the result as filteredActions. *}
{if isset($filteredActions)}
    {assign var=rowActions value=$filteredActions}
{else}
    {list_actions actions=$data.actions|default:[] listId=$listId|default:'' row=$listRow|default:$data assign='rowActions'}
{/if}
{if count($rowActions) > 0}
    {assign var=actionCount value=count($rowActions)}
    {* the actions that stay in the menu of a list from md, to hide an empty menu there *}
    {assign var=menuOnlyCount value=0}
    {foreach $rowActions as $actionItem}
        {if !$actionItem@first && empty($actionItem.pinned)}{assign var=menuOnlyCount value=$menuOnlyCount+1}{/if}
    {/foreach}
    <div class="admidio-functions d-inline-flex align-items-center text-nowrap">
        {foreach $rowActions as $actionItem}
            {if $isCard || $actionCount <= 2 || $actionItem@first || !empty($actionItem.pinned)}
            {assign var=actionClass value='admidio-icon-link'}
            {if $isCard || $actionCount > 2}{assign var=actionClass value='d-none d-md-inline-flex admidio-icon-link'}{/if}
            {include 'sys-template-parts/list.action.tpl' actionItem=$actionItem actionClass=$actionClass}
            {/if}
        {/foreach}
        {if $isCard || $actionCount > 2}
        <div class="dropdown{if $isCard || $menuOnlyCount === 0} d-md-none{/if}">
            <a id="adm_dropdown_menu_button_{$data.uuid}" class="admidio-icon-link" href="#" role="button" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" aria-label="{$l10n->get('SYS_MORE')}">
                <i class="bi bi-three-dots" data-bs-toggle="tooltip"></i></a>
            <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="adm_dropdown_menu_button_{$data.uuid}">
                {foreach $rowActions as $actionItem}
                    <li{if !$isCard && ($actionItem@first || !empty($actionItem.pinned))} class="d-md-none"{/if}>
                        {include 'sys-template-parts/list.action.tpl' actionItem=$actionItem actionClass='dropdown-item'}
                    </li>
                {/foreach}
            </ul>
        </div>
        {/if}
    </div>
{/if}
