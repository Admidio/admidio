<script type="text/javascript">
    function initCalendarFeedCopyButtons() {
        $("#adm_modal .calendar-feed-copy-button").each(function () {
            var $button = $(this);
            if ($button.data("calendar-feed-copy-initialized")) {
                return;
            }
            $button.data("calendar-feed-copy-initialized", true);

            $button.on("click", function () {
                var targetId = $button.attr("data-copy-target");
                var target = targetId ? document.getElementById(targetId) : null;
                if (!target) {
                    return;
                }

                copyToClipboard($(target).val()).then(function (copied) {
                    if (!copied) {
                        return;
                    }
                    var $icon = $button.find("i");
                    $icon.attr("class", "bi bi-clipboard-check");
                    setTimeout(function () {
                        $icon.attr("class", "bi bi-copy");
                    }, 1500);
                });
            });
        });
    }

    function initCalendarFeedHelpPopovers() {
        var $triggers = $("#adm_modal [data-bs-toggle=popover]");

        $triggers.each(function () {
            if (!bootstrap.Popover.getInstance(this)) {
                new bootstrap.Popover(this);
            }
        });

        $triggers
            .off("inserted.bs.popover")
            .on("inserted.bs.popover", function () {
                var popover = bootstrap.Popover.getInstance(this);
                if (!popover) {
                    return;
                }

                var tipId = this.getAttribute("aria-describedby");
                var tip = tipId ? document.getElementById(tipId) : null;
                if (!tip || tip.querySelector(".calendar-feed-help-close")) {
                    return;
                }

                var $closeButton = $('<button type="button" class="btn-close float-end ms-2 mt-1 calendar-feed-help-close"></button>')
                    .attr("aria-label", "{$l10n->get('SYS_CLOSE')|escape:'javascript'}")
                    .attr("title", "{$l10n->get('SYS_CLOSE')|escape:'javascript'}")
                    .attr("data-calendar-feed-popover-trigger", this.id);

                $(tip).find(".popover-body").prepend($closeButton);
            });

        $(document)
            .off("click.calendarFeedPopoverClose", ".calendar-feed-help-close")
            .on("click.calendarFeedPopoverClose", ".calendar-feed-help-close", function (event) {
                event.preventDefault();
                event.stopPropagation();

                var trigger = document.getElementById($(this).attr("data-calendar-feed-popover-trigger"));
                if (trigger) {
                    var popover = bootstrap.Popover.getInstance(trigger);
                    if (popover) {
                        popover.hide();
                    }
                }
            });

        $(document)
            .off("click.calendarFeedPopover")
            .on("click.calendarFeedPopover", function (event) {
                var $target = $(event.target);
                if ($target.closest(".popover").length > 0
                    || $target.closest("[data-bs-toggle=popover]").length > 0) {
                    return;
                }

                $("#adm_modal [data-bs-toggle=popover]").each(function () {
                    var popover = bootstrap.Popover.getInstance(this);
                    if (popover) {
                        popover.hide();
                    }
                });
            });

        $(document)
            .off("hidden.bs.modal", "#adm_modal", hideCalendarFeedHelpPopovers)
            .on("hidden.bs.modal", "#adm_modal", hideCalendarFeedHelpPopovers);
    }

    function hideCalendarFeedHelpPopovers() {
        $("#adm_modal [data-bs-toggle=popover]").each(function () {
            var popover = bootstrap.Popover.getInstance(this);
            if (popover) {
                popover.hide();
            }
        });
    }

    function calendarFeedShowFormError(form, message) {
        var alertBox = form.find(".form-alert");
        if (alertBox.length === 0) {
            alertBox = $('<div class="alert alert-danger form-alert"></div>');
            form.prepend(alertBox);
        }
        alertBox.attr("class", "alert alert-danger form-alert");
        alertBox.html('<i class="bi bi-exclamation-circle-fill"></i> ' + message);
        alertBox.show();
    }

    function calendarFeedCreateSubmit(event) {
        event.preventDefault();
        var form = $(this);
        var submitButton = form.find("button[type=submit]");
        var icon = submitButton.find("i");
        var iconClass = icon.attr("class");

        submitButton.prop("disabled", true);
        icon.attr("class", "spinner-border spinner-border-sm");

        $.ajax({
            url: form.attr("action"),
            method: "POST",
            data: new FormData(form[0]),
            processData: false,
            contentType: false
        }).done(function(data) {
            var returnData = null;
            try {
                returnData = typeof data === "object" ? data : JSON.parse(data);
            } catch (e) {
                returnData = null;
            }

            if (returnData && returnData.status === "error") {
                submitButton.prop("disabled", false);
                icon.attr("class", iconClass);
                calendarFeedShowFormError(form, returnData.message || "");
                return;
            }

            var modalBody = $("#adm_modal .modal-body");
            if (modalBody.length > 0 && typeof data === "string") {
                hideCalendarFeedHelpPopovers();
                modalBody.html(data);
                initCalendarFeedForms();
                initCalendarFeedCopyButtons();
                initCalendarFeedHelpPopovers();
            } else {
                window.location.reload();
            }
        }).fail(function(jqXHR) {
            submitButton.prop("disabled", false);
            icon.attr("class", iconClass);
            calendarFeedShowFormError(form, getRequestFailedMessage(jqXHR));
        });
    }

    function initCalendarFeedForms() {
        $("#adm_calendar_feed_create_form")
            .off("submit.calendarfeed")
            .on("submit.calendarfeed", calendarFeedCreateSubmit);
        $("#adm_modal .adm-calendar-feed-revoke-form")
            .off("submit.calendarfeed")
            .on("submit.calendarfeed", formSubmit);
    }

    initCalendarFeedForms();
    initCalendarFeedCopyButtons();
    initCalendarFeedHelpPopovers();
</script>

    {if $newFeed}
        <div class="alert alert-warning">
            <h5 class="alert-heading"><i class="bi bi-key-fill me-1"></i>{$l10n->get('SYS_CALENDAR_FEED_CREATED')}</h5>
            <p>{$l10n->get('SYS_CALENDAR_FEED_TOKEN_ONCE')}</p>

            <label class="form-label" for="adm_calendar_feed_new_token">{$l10n->get('SYS_CALENDAR_FEED_TOKEN')}</label>
            <div class="input-group mb-3">
                <input type="text" class="form-control" id="adm_calendar_feed_new_token" value="{$newFeed.token|escape:'html'}" readonly="readonly" />
                <button type="button" class="btn btn-outline-secondary calendar-feed-copy-button"
                        data-copy-target="adm_calendar_feed_new_token"
                        aria-label="{$l10n->get('SYS_COPY_CLIPBOARD')}" title="{$l10n->get('SYS_COPY_CLIPBOARD')}">
                    <i class="bi bi-copy" aria-hidden="true"></i>
                </button>
            </div>

            <label class="form-label" for="adm_calendar_feed_new_url">{$l10n->get('SYS_CALENDAR_FEED_URL')}</label>
            <div class="input-group mb-3">
                <input type="text" class="form-control" id="adm_calendar_feed_new_url" value="{$newFeed.url|escape:'html'}" readonly="readonly" />
                <button type="button" class="btn btn-outline-secondary calendar-feed-copy-button"
                        data-copy-target="adm_calendar_feed_new_url"
                        aria-label="{$l10n->get('SYS_COPY_CLIPBOARD')}" title="{$l10n->get('SYS_COPY_CLIPBOARD')}">
                    <i class="bi bi-copy" aria-hidden="true"></i>
                </button>
            </div>

            <label class="form-label" for="adm_calendar_feed_new_username">{$l10n->get('SYS_USERNAME')}</label>
            <div class="input-group mb-3">
                <input type="text" class="form-control" id="adm_calendar_feed_new_username" value="{$loginName|escape:'html'}" readonly="readonly" />
                <button type="button" class="btn btn-outline-secondary calendar-feed-copy-button"
                        data-copy-target="adm_calendar_feed_new_username"
                        aria-label="{$l10n->get('SYS_COPY_CLIPBOARD')}" title="{$l10n->get('SYS_COPY_CLIPBOARD')}">
                    <i class="bi bi-copy" aria-hidden="true"></i>
                </button>
            </div>
        </div>
    {/if}

    <h4>
        {$l10n->get('SYS_CALENDAR_FEED_ADD')}
        <i id="adm_calendar_feed_help" class="bi bi-info-circle-fill admidio-info-icon" data-bs-toggle="popover"
           data-bs-html="true" data-bs-trigger="hover click" data-bs-placement="auto"
           data-bs-container="body" data-bs-content="{$l10n->get('SYS_CALENDAR_FEED_HELP')|escape:'html'}"></i>
    </h4>
    <form {foreach $attributes as $attribute}
            {$attribute@key}="{$attribute}"
        {/foreach}>
        {include 'sys-template-parts/form.input.tpl' data=$elements['adm_csrf_token']}
        {include 'sys-template-parts/form.input.tpl' data=$elements['cfd_name']}
        {include 'sys-template-parts/form.select.tpl' data=$elements['cfd_cat_uuid']}
        {include 'sys-template-parts/form.input.tpl' data=$elements['cfd_expires']}
        <div class="form-alert" style="display: none;">&nbsp;</div>
        {include 'sys-template-parts/form.button.tpl' data=$elements['adm_button_create_feed']}
    </form>

    <hr />

    <h4>{$l10n->get('SYS_CALENDAR_FEED_EXISTING')}</h4>
    {if $feeds|@count == 0}
        <p class="text-muted">{$l10n->get('SYS_CALENDAR_FEED_NO_FEEDS')}</p>
    {else}
        <div class="table-responsive">
            <table class="table table-sm table-striped align-middle">
                <thead>
                    <tr>
                        <th>{$l10n->get('SYS_NAME')}</th>
                        <th>{$l10n->get('SYS_CALENDAR')}</th>
                        <th>{$l10n->get('SYS_CREATED')}</th>
                        <th>{$l10n->get('SYS_CALENDAR_FEED_LAST_USED')}</th>
                        <th>{$l10n->get('SYS_CALENDAR_FEED_EXPIRES')}</th>
                        <th>{$l10n->get('SYS_CALENDAR_FEED_STATUS')}</th>
                        <th>{$l10n->get('SYS_CALENDAR_FEED_URL')} / {$l10n->get('SYS_USERNAME')}</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach $feeds as $feed}
                        <tr>
                            <td>{$feed.cfd_name|escape:'html'}</td>
                            <td>
                                {if $feed.calendar_missing}
                                    <span class="text-danger">{$l10n->get('SYS_CALENDAR_FEED_CALENDAR_MISSING')}</span>
                                {elseif $feed.cat_name}
                                    {$feed.cat_name|escape:'html'}
                                {else}
                                    {$l10n->get('SYS_ALL_CALENDARS')}
                                {/if}
                            </td>
                            <td>{$feed.create_display}</td>
                            <td>
                                {if $feed.last_used_display}
                                    {$feed.last_used_display}
                                {else}
                                    {$l10n->get('SYS_NEVER')}
                                {/if}
                            </td>
                            <td>
                                {if $feed.expires_display}
                                    {$feed.expires_display}
                                {else}
                                    {$l10n->get('SYS_NEVER')}
                                {/if}
                            </td>
                            <td>
                                {if !$feed.cfd_active}
                                    <span class="badge bg-secondary">{$l10n->get('SYS_CALENDAR_FEED_REVOKED_STATUS')}</span>
                                {elseif $feed.calendar_missing}
                                    <span class="badge bg-warning text-dark">{$l10n->get('SYS_CALENDAR_FEED_CALENDAR_MISSING')}</span>
                                {elseif $feed.is_expired}
                                    <span class="badge bg-warning text-dark">{$l10n->get('SYS_CALENDAR_FEED_EXPIRED_STATUS')}</span>
                                {else}
                                    <span class="badge bg-success">{$l10n->get('SYS_CALENDAR_FEED_ACTIVE')}</span>
                                {/if}
                            </td>
                            <td>
                                <div class="input-group input-group-sm mb-1">
                                    <input type="text" class="form-control" id="adm_calendar_feed_url_{$feed.cfd_id}" value="{$feed.url|escape:'html'}" readonly="readonly" />
                                    <button type="button" class="btn btn-outline-secondary calendar-feed-copy-button"
                                            data-copy-target="adm_calendar_feed_url_{$feed.cfd_id}"
                                            aria-label="{$l10n->get('SYS_COPY_CLIPBOARD')}" title="{$l10n->get('SYS_COPY_CLIPBOARD')}">
                                        <i class="bi bi-copy" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <code>{$loginName|escape:'html'}</code>
                                {if $feed.cfd_active}
                                    <form id="adm_calendar_feed_revoke_form_{$feed.cfd_id}" method="post" action="{$urlRevoke}" class="mt-1 adm-calendar-feed-revoke-form">
                                        <input type="hidden" name="adm_csrf_token" value="{$csrfToken}" />
                                        <input type="hidden" name="feed_id" value="{$feed.cfd_id}" />
                                        <div class="form-alert" style="display: none;">&nbsp;</div>
                                        <button type="submit" id="adm_button_revoke_feed_{$feed.cfd_id}" class="btn btn-danger btn-sm" onclick="return confirm('{$l10n->get('SYS_CALENDAR_FEED_REVOKE_CONFIRM')|escape:'javascript'}');">
                                            <i class="bi bi-trash"></i> {$l10n->get('SYS_CALENDAR_FEED_REVOKE')}
                                        </button>
                                    </form>
                                {/if}
                            </td>
                        </tr>
                    {/foreach}
                </tbody>
            </table>
        </div>
    {/if}
