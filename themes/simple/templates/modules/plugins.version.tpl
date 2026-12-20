{* The version of a plugin in the plugin list, with an icon for whether it is current and a line
   that says what is newer than it. Used by the table and by the cards on small screens. *}
{* Icon, number and badge stay on one line: the column is only as wide as its content. *}
<span class="text-nowrap">
{if $data.versionState === 'update' || $data.versionState === 'store_update'}
    <i class="bi bi-exclamation-triangle-fill me-1 text-warning"
       role="img" aria-label="{$l10n->get('SYS_UPDATE_AVAILABLE')}"
       data-bs-toggle="tooltip" title="{$l10n->get('SYS_UPDATE_AVAILABLE')}"></i>
{elseif $data.versionState === 'current'}
    <i class="bi bi-check-circle-fill me-1 text-success"
       role="img" aria-label="{$l10n->get('SYS_UP_TO_DATE')}"
       data-bs-toggle="tooltip" title="{$l10n->get('SYS_UP_TO_DATE')}"></i>
{/if}
{if $data.version neq ''}{$data.version}{else}&ndash;{/if}
{if $data.prereleaseLabel}<span class="badge bg-warning text-dark ms-1">{$data.prereleaseLabel|escape:'html'}</span>{/if}
</span>
{if $data.versionHint neq ''}
    <div><small class="text-warning-emphasis">{$data.versionHint}</small></div>
{/if}
