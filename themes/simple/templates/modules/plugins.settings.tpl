{*
    The settings of one plugin, shown in a dialog on the plugin administration. The body is the very
    panel the preferences page shows, so the form inside was built to post to the preferences page.
    Its action is redirected here, because that answer sends the administrator to the preferences and
    away from the list they opened the dialog from.

    The form is sent from a handler on the dialog, not on the form, like the preferences page sends it
    from one on the document: the panel's own submit handlers then run first, wherever its script
    stands, and can prepare the values before they are sent.
*}
<script type="text/javascript">
    $("#adm_modal form").attr("action", "{$pluginSaveUrl}").addClass("adm-plugin-settings-form");
    $("#adm_modal").off("submit.admPluginSettings")
        .on("submit.admPluginSettings", "form.adm-plugin-settings-form", formSubmit);
    $("body").on("shown.bs.modal", "#adm_modal", function() {
        $("#adm_modal form").find("*").filter(":input:visible:first").focus();
    });
</script>

<div class="modal-header">
    <h3 class="modal-title">{$pluginName}</h3>
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{$l10n->get('SYS_CANCEL')}"></button>
</div>
<div class="modal-body">
    {$pluginPanelBody nofilter}
</div>
