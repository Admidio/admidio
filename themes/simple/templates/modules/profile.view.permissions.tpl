<div class="row mb-3">
    {if count($userRights) > 0}
        {foreach $userRights as $userRight}
        {capture assign=permissionsPopover}{$l10n->get('SYS_ASSIGNED_BY_ROLES')|escape:'html'}: <strong>{$userRight.roles|escape:'html'}</strong>{/capture}
        <div class="col-sm-6 col-md-4 admidio-profile-user-right" data-bs-toggle="popover" data-bs-html="true"
            data-bs-trigger="hover click" data-bs-placement="auto" data-bs-content="{$permissionsPopover|escape:'html'}"><i class="bi {$userRight.icon}"></i>{$userRight.right}</div>
        {/foreach}
    {else}
        <div class="col-sm-12">{$l10n->get('SYS_NO_PERMISSIONS_ASSIGNED')}</div>
    {/if}
</div>
