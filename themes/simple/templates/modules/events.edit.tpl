<form {foreach $attributes as $attribute}
        {$attribute@key}="{$attribute}"
    {/foreach}>
    <div class="admidio-form-required-notice"><span>{$l10n->get('SYS_REQUIRED_INPUT')}</span></div>

    {include 'sys-template-parts/form.input.tpl' data=$elements['adm_csrf_token']}
    {$eventSections = ['basic' => 'SYS_BASIC_DATA', 'participation' => 'SYS_EVENT_REGISTRATION']}
    {if $eventInventoryReservationsEnabled|default:false}
        {$eventSections['reservations'] = 'SYS_INVENTORY_ITEMS'}
    {/if}
    <div class="tabs-x tabs-above tab-bordered admidio-event-tabs" data-max-title-length="-1">
        <ul class="nav nav-tabs admidio-tabs d-none d-md-flex" role="tablist">
            {foreach $eventSections as $section => $label}
                <li class="nav-item" role="presentation">
                    <button class="nav-link{if $section === 'basic'} active{/if}" id="adm_event_{$section}_tab"
                            data-bs-toggle="tab" data-bs-target="#adm_event_{$section}_pane" type="button" role="tab"
                            aria-controls="adm_event_{$section}_pane" aria-selected="{if $section === 'basic'}true{else}false{/if}">
                        {$l10n->get($label)}
                    </button>
                </li>
            {/foreach}
        </ul>
        <div class="tab-content accordion admidio-margin-bottom" id="adm_event_accordion">
            {foreach $eventSections as $section => $label}
                <div class="tab-pane accordion-item{if $section === 'basic'} active{/if}" id="adm_event_{$section}_pane" role="tabpanel" aria-labelledby="adm_event_{$section}_tab">
                    <h2 class="accordion-header d-md-none" id="adm_event_{$section}_heading">
                        <button class="accordion-button{if $section !== 'basic'} collapsed{/if}" type="button"
                                data-bs-toggle="collapse" data-bs-target="#adm_event_{$section}_collapse"
                                aria-expanded="{if $section === 'basic'}true{else}false{/if}" aria-controls="adm_event_{$section}_collapse">
                            {$l10n->get($label)}
                        </button>
                    </h2>
                    <div class="accordion-collapse collapse{if $section === 'basic'} show{/if}" id="adm_event_{$section}_collapse"
                         aria-labelledby="adm_event_{$section}_heading" data-bs-parent="#adm_event_accordion">
                        <div class="accordion-body">
                            {if $section === 'basic'}
                                <div class="card admidio-tabbed-field-group">
                                    <div class="card-header">{$l10n->get('SYS_TITLE')} &amp; {$l10n->get('SYS_VENUE')}</div>
                                    <div class="card-body">
                                        {include 'sys-template-parts/form.input.tpl' data=$elements['dat_headline']}
                                        {include 'sys-template-parts/form.input.tpl' data=$elements['dat_location']}
                                        {if {array_key_exists array=$elements key='dat_country'}}
                                            {include 'sys-template-parts/form.select.tpl' data=$elements['dat_country']}
                                        {/if}
                                        {if {array_key_exists array=$elements key='dat_room_id'}}
                                            {include 'sys-template-parts/form.select.tpl' data=$elements['dat_room_id']}
                                        {/if}
                                    </div>
                                </div>
                                <div class="card admidio-tabbed-field-group">
                                    <div class="card-header">{$l10n->get('SYS_PERIOD')} &amp; {$l10n->get('SYS_CALENDAR')}</div>
                                    <div class="card-body">
                                        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dat_all_day']}
                                        {include 'sys-template-parts/form.input.tpl' data=$elements['event_from']}
                                        {include 'sys-template-parts/form.input.tpl' data=$elements['event_to']}
                                        {include 'sys-template-parts/form.select.tpl' data=$elements['cat_uuid']}
                                        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dat_highlight']}
                                    </div>
                                </div>
                                {if isset($elements['event_recurrence_frequency'])}
                                    <div class="card admidio-tabbed-field-group">
                                        <div class="card-header">{$l10n->get('SYS_RECURRENCE')}</div>
                                        <div class="card-body">
                                            {include 'sys-template-parts/form.select.tpl' data=$elements['event_recurrence_frequency']}
                                            {include 'sys-template-parts/form.input.tpl' data=$elements['event_recurrence_interval']}
                                            {include 'sys-template-parts/form.select.tpl' data=$elements['event_recurrence_weekdays']}
                                            {include 'sys-template-parts/form.select.tpl' data=$elements['event_recurrence_end_type']}
                                            {include 'sys-template-parts/form.input.tpl' data=$elements['event_recurrence_count']}
                                            {include 'sys-template-parts/form.input.tpl' data=$elements['event_recurrence_until']}
                                        </div>
                                    </div>
                                {/if}
                                <div class="card admidio-tabbed-field-group">
                                    <div class="card-header">{$l10n->get('SYS_DESCRIPTION')}</div>
                                    <div class="card-body">
                                        {include 'sys-template-parts/form.editor.tpl' data=$elements['dat_description']}
                                    </div>
                                </div>
                            {elseif $section === 'participation'}
                                <div class="card admidio-tabbed-field-group">
                                    <div class="card-header">{$l10n->get('SYS_EVENT_REGISTRATION')}</div>
                                    <div class="card-body">
                                        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['event_participation_possible']}
                                        {include 'sys-template-parts/form.select.tpl' data=$elements['adm_event_participation_right']}
                                        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['event_current_user_assigned']}
                                        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dat_allow_comments']}
                                        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dat_comment_privacy']}
                                        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dat_additional_guests']}
                                        {include 'sys-template-parts/form.input.tpl' data=$elements['dat_max_members']}
                                        {include 'sys-template-parts/form.input.tpl' data=$elements['dat_reminder_days']}
                                        {include 'sys-template-parts/form.input.tpl' data=$elements['event_deadline']}
                                        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['event_right_list_view']}
                                        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['event_right_send_mail']}
                                    </div>
                                </div>
                            {elseif $section === 'reservations'}
                                <div class="card admidio-tabbed-field-group">
                                    <div class="card-header">{$l10n->get('SYS_ADD_ITEMS')}</div>
                                    <div class="card-body">
                                        {include 'modules/events.edit.inventory-reservations.tpl'}
                                    </div>
                                </div>
                                {if $eventInventoryReservationStatusTable|default:false}
                                    <div class="card admidio-tabbed-field-group">
                                        <div class="card-header">{$l10n->get('SYS_ITEM_RESERVATION_STATUS_PER_EVENT')}</div>
                                        <div class="card-body">
                                            {include 'modules/events.edit.inventory-reservation-statuses.tpl'}
                                        </div>
                                    </div>
                                {/if}
                            {/if}
                        </div>
                    </div>
                </div>
            {/foreach}
        </div>
    </div>
    <div class="form-alert" style="display: none;">&nbsp;</div>
    {include 'sys-template-parts/form.button.tpl' data=$elements['adm_button_save']}
    {include file="sys-template-parts/system.info-create-edit.tpl"}
</form>
{if {array_key_exists array=$elements key='event_inventory_reservation_add'}}
<script>
{literal}
(function () {
    const reservationData = {/literal}{$eventInventoryReservationDataJson nofilter}{literal};
    const $rows = $('#event_inventory_reservations_rows');

    function addReservationRow(itemId = '') {
        if (itemId && $rows.find('select[name="event_inventory_items[]"]').filter(function () {
            return this.value === String(itemId);
        }).length > 0) {
            return;
        }

        const $select = $('<select>', {class: 'form-select', name: 'event_inventory_items[]', 'aria-label': reservationData.itemLabel});
        $select.append($('<option>').val('').text('- ' + reservationData.pleaseChoose + ' -'));
        reservationData.items.forEach(function (item) {
            $select.append($('<option>').val(item.id).text(item.name));
        });
        $select.val(itemId ? String(itemId) : '');
        const $remove = $('<button>', {type: 'button', class: 'admidio-icon-link border-0 bg-transparent text-danger event-inventory-reservation-remove', title: reservationData.deleteLabel, 'aria-label': reservationData.deleteLabel})
            .append($('<i>', {class: 'bi bi-trash'}));
        $rows.append($('<tr>').append($('<td>').append($select), $('<td>', {class: 'text-end'}).append($remove)));
    }

    $('#event_inventory_reservation_add').on('click', function () { addReservationRow(); });
    $rows.on('click', '.event-inventory-reservation-remove', function () { $(this).closest('tr').remove(); });
    $(document).on('eventInventoryReservationRequestedAgain', function (event, itemId) { addReservationRow(itemId); });
})();
{/literal}
</script>
{/if}
