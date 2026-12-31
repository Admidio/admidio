<div class="admidio-form-group admidio-form-custom-content row mb-3">
    <label class="col-sm-3 col-form-label">
        {$l10n->get('SYS_ADMIDIO_VERSION')}
    </label>
    <div class="col-sm-9">
        <div>
            <span id="adm_version_content">{$admidioVersion}
                {if $canManageUpdateAndBackups}
                    <a id="adm_link_check_update" href="#adm_link_check_update" title="{$l10n->get('SYS_CHECK_FOR_UPDATE')}">{$l10n->get('SYS_CHECK_FOR_UPDATE')}</a>
                {/if}
            </span>
        </div>
    </div>
</div>
{if $availableUpdate != ''}
    <div class="admidio-form-group admidio-form-custom-content row mb-3">
        <label class="col-sm-3 col-form-label">
            {$l10n->get('SYS_UPDATE_AVAILABLE')}
        </label>
        <div class="col-sm-9">
            <div>
                <p>{$l10n->get('SYS_UPDATE_NOTICE', array($availableUpdate))}</p>
                <a class="btn btn-primary" id="adm_start_core_update" href="{$coreUpdateUrl}">
                    <i class="bi bi-arrow-repeat"></i>{$l10n->get('SYS_CORE_UPDATE_START')}</a>
            </div>
        </div>
    </div>
{/if}
<div class="admidio-form-group admidio-form-custom-content row mb-3">
    <label for="lastUpdateStep" class="col-sm-3 col-form-label">
        {$l10n->get('ORG_LAST_UPDATE_STEP')}
    </label>
    <div class="col-sm-9">
        <div id="lastUpdateStep">
            <span class="{$updateStepColorClass}"><strong>{$updateStepText}</strong></span>
        </div>
    </div>
</div>
<div class="admidio-form-group admidio-form-custom-content row mb-3">
    <label class="col-sm-3 col-form-label">
        {$l10n->get('SYS_DONATE')}
    </label>
    <div class="col-sm-9">
        <div>
            <a id="donate" class="icon-link" href="{$admidioHomepage}donate.php" target="_blank">
                <i class="bi bi-heart-fill"></i>{$l10n->get('SYS_DONATE')}</a>
            <div class="form-text">{$l10n->get('INS_SUPPORT_FURTHER_DEVELOPMENT')}</div>
        </div>
    </div>
</div>
