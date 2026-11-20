<?php

namespace Admidio\UI\Presenter;

use Admidio\Categories\Entity\Category;
use Admidio\Changelog\Service\ChangelogService;
use Admidio\Events\Entity\Event;
use Admidio\Events\Entity\Room;
use Admidio\Events\Repository\EventRepository;
use Admidio\Events\ValueObject\Participants;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Utils\DateTimeUtils;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Roles\Entity\RolesRights;
use Admidio\UI\Component\DataTables;

/**
 * Presenter for event list, detail and print views.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class EventListPresenter extends PagePresenter
{
    /**
     * Create detailed event cards.
     * @throws Exception
     */
    public function createCards(string $dateMode, int $start, string $categoryUUID, string $eventUUID, string $show, string $dateFrom, string $dateTo): void
    {
        $this->createView('cards', $dateMode, $start, $categoryUUID, $eventUUID, $show, $dateFrom, $dateTo, 'html', 'detail');
    }

    /**
     * Create compact event table view.
     * @throws Exception
     */
    public function createCompactList(string $dateMode, int $start, string $categoryUUID, string $eventUUID, string $show, string $dateFrom, string $dateTo, string $view = 'compact'): void
    {
        $this->createView($this->getModeForView($view), $dateMode, $start, $categoryUUID, $eventUUID, $show, $dateFrom, $dateTo, 'html', $view);
    }

    /**
     * Create print output for the selected event view.
     * @throws Exception
     */
    public function createPrintView(string $dateMode, int $start, string $categoryUUID, string $eventUUID, string $show, string $dateFrom, string $dateTo, string $view): void
    {
        $this->createView($this->getPrintModeForView($view), $dateMode, $start, $categoryUUID, $eventUUID, $show, $dateFrom, $dateTo, 'print', $view);
    }

    /**
     * Create the configured event list/detail view.
     * @throws Exception
     */
    public function createView(string $getMode, string $dateMode, int $getStart, string $getCatUuid, string $getEventUuid, string $getShow, string $getDateFrom, string $getDateTo, string $outputMode, string $getView): void
    {
        global $gDb, $gL10n, $gSettingsManager, $gNavigation, $gCurrentOrganization, $gCurrentUser, $gCurrentSession, $gValidLogin, $gCurrentUserId;

        // create object and get recordset of available events

        $calendar = new Category($gDb);

        if ($getCatUuid !== '') {
            $calendar->readDataByUuid($getCatUuid);
        }

        // A public calendar has no category_view role rights. The direct webcal export works only
        // for such calendars because external calendar clients do not send an Admidio session.
        // Private or mixed views need a token based feed instead.
        $isPublicCalendar = false;
        if ($getCatUuid === '') {
            $isPublicCalendar = !$gValidLogin;
        } elseif ((int)$calendar->getValue('cat_id') > 0) {
            $isPublicCalendar = count((new RolesRights($gDb, 'category_view', (int)$calendar->getValue('cat_id')))->getRolesIds()) === 0;
        }

        $calendarFeedsUrlParams = $getCatUuid !== '' ? array('cat_uuid' => $getCatUuid) : array();
        $calendarFeedsUrl = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/profile/calendar_feeds.php', $calendarFeedsUrlParams);
        $showCalendarFeeds = $getEventUuid === ''
            && $gSettingsManager->getBool('events_ical_export_enabled')
            && $gValidLogin
            && (string)$gCurrentUser->getValue('usr_login_name') !== ''
            && !$isPublicCalendar;

        $events = new EventRepository($gDb);
        $events->setMode($dateMode);
        $events->setCategoryId((int)$calendar->getValue('cat_id'));
        $events->setEventUuid($getEventUuid);
        $events->setParticipationFilter($getShow);
        $events->setDateRange($getDateFrom, $getDateTo);
        $dateStart = $events->getDateStart();
        $dateEnd = $events->getDateEnd();
        $dateStartFormatted = $events->getDateStart($gSettingsManager->getString('system_date'));
        $dateEndFormatted = $events->getDateEnd($gSettingsManager->getString('system_date'));
        $headline = $this->getEventHeadline($events, $calendar, $outputMode);

        // Number of events each page for default view 'html' or 'compact' view
        if ($outputMode === 'html' && $getView === 'detail') {
            $eventsPerPage = $gSettingsManager->getInt('events_per_page');
        } else {
            $eventsPerPage = $events->getDataSetCount();
        }

        // read relevant events from database
        $eventsResult = $events->getDataSet($getStart, $eventsPerPage);

        if ($outputMode === 'html') {
            if ($getEventUuid !== '') {
                $gNavigation->addUrl(CURRENT_URL, $headline);
            } else {
                // Navigation of the module starts here
                $gNavigation->addStartUrl(CURRENT_URL, $headline, 'bi-calendar-week-fill');
            }
        }

        // create an HTML page object
        $page = $this;
        $page->setHtmlID('admidio-events');
        $page->setHeadline($headline);

        // data array
        $data = array('headers' => array(), 'rows' => array(), 'column_align' => array(), 'column_width' => array());

        if ($outputMode === 'html') {
            $page->assignSmartyVariable('classTable', 'table table-sm table-hover align-middle lh-sm');

            if ($gSettingsManager->getBool('enable_rss') && $gSettingsManager->getInt('events_module_enabled') === 1) {
                $page->addRssFile(ADMIDIO_URL . '/rss/events.php?organization=' . $gCurrentOrganization->getValue('org_shortname'), $gL10n->get('SYS_RSS_FEED_FOR_VAR', array($gCurrentOrganization->getValue('org_longname') . ' - ' . $gL10n->get('SYS_EVENTS'))));
            }

            $page->addJavascript('
                $(".clamp-text").each(function(){
                    var clampHeight = this.offsetHeight;
                    var fullHeight  = this.scrollHeight;

                    if (fullHeight < clampHeight + 1) {
                        $(this).next(".clamp-button").hide();
                    } else {
                        $(this).next(".clamp-button").show();
                    }
                });

                $("#mode").change(function() {
                    self.location.href = "' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('date_mode' => $dateMode, 'date_from' => $dateStartFormatted, 'date_to' => $dateEndFormatted, 'cat_uuid' => $getCatUuid)) . '&mode=" + $("#mode").val();
                });

                $("#menu_item_event_print_view").click(function() {
                    window.open("' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('mode' => $this->getPrintModeForView($getView), 'date_mode' => $dateMode, 'cat_uuid' => $getCatUuid, 'dat_uuid' => $getEventUuid, 'date_from' => $dateStart, 'date_to' => $dateEnd)) . '", "_blank");
                });

                $(".admidio-event-approval a").click(function() {
                    $approvalStateElement = $(this);
                    $.post("' . ADMIDIO_URL . FOLDER_MODULES . '/events.php?mode=" + $(this).data("mode") + "&dat_uuid=" + $(this).data("id"),
                        {"adm_csrf_token": "' . $gCurrentSession->getCsrfToken() . '"},
                        function(data) {
                            var returnData = JSON.parse(data);
                            // the button that opens the dropdown of the clicked entry, in the cards and in the tables
                            var $approvalButton = $approvalStateElement.closest(".admidio-event-approval").find("[data-bs-toggle=\"dropdown\"]");
                            if (returnData.status === "success") {
                                ' . ($getView === 'detail' ? '$approvalButton.html($approvalStateElement.html());' : '$approvalButton.html($approvalStateElement.children("i").clone());') . '
                                messageBox(returnData.message);
                            } else {
                                messageBox(returnData.message, "' . $gL10n->get('SYS_ERROR') . '", "error");
                            }
                        }
                    );
                $(".admidio-event-approval").show();
                });
            ', true);

            if ($showCalendarFeeds) {
                $page->addJavascript('
                    $("#menu_item_event_calendar_feeds").attr("href", "javascript:void(0);");
                    $("#menu_item_event_calendar_feeds").attr("data-href", ' . json_encode($calendarFeedsUrl) . ');
                    $("#menu_item_event_calendar_feeds").attr("data-class", "modal-xl");
                    $("#menu_item_event_calendar_feeds").addClass("openPopup");
                ', true);
            }

            // If the default view mode is set to compact, we need a back navigation if one date is selected for detail view
            if ($getEventUuid !== '') {
                // add backlink to module menu
                $page->addPageFunctionsMenuItem('menu_item_event_print_view', $gL10n->get('SYS_PRINT_PREVIEW'), 'javascript:void(0);', 'bi-printer-fill');
            }

            // Add new event
            if (count($gCurrentUser->getAllEditableCategories('EVT')) > 0 && $getEventUuid === '') {
                $page->addPageFunctionsMenuItem('menu_item_event_add', $gL10n->get('SYS_CREATE_EVENT'), SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('mode' => 'new')), 'bi-plus-circle-fill');
            }

            ChangelogService::displayHistoryButton($page, 'events', 'events');

            if ($getEventUuid === '') {
                // show print button
                $page->addPageFunctionsMenuItem('menu_item_event_print_view', $gL10n->get('SYS_PRINT_PREVIEW'), 'javascript:void(0);', 'bi-printer-fill');

                // iCal Download
                if ($gSettingsManager->getBool('events_ical_export_enabled')) {
                    $param = array('mode' => 'export');
                    ($getCatUuid !== '' ? $param['cat_uuid'] = $getCatUuid : '');
                    ($getDateFrom !== '' ? $param['date_from'] = $getDateFrom : '');
                    ($getDateTo !== '' ? $param['date_to'] = $getDateTo : '');

                    if ($isPublicCalendar) {
                        $param['mode'] = 'subscribe';
                        $page->addPageFunctionsMenuItem('menu_item_event_subscribe', $gL10n->get('SYS_SUBSCRIBE'), str_replace(array('http://', 'https://'), 'webcal://', SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', $param)), 'bi-calendar-plus');
                    }

                    $param['mode'] = 'export';
                    $page->addPageFunctionsMenuItem('menu_item_event_ical', $gL10n->get('SYS_DOWNLOAD_ICAL'), SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', $param), 'bi-download');

                    if ($showCalendarFeeds) {
                        $page->addPageFunctionsMenuItem('menu_item_event_calendar_feeds', $gL10n->get('SYS_CALENDAR_FEEDS'), $calendarFeedsUrl, 'bi-calendar2-week-fill');
                    }
                }

                if ($gCurrentUser->isAdministratorEvents()) {
                    // if no calendar select box is shown, then show a link to edit calendars
                    $page->addPageFunctionsMenuItem('menu_item_event_categories', $gL10n->get('SYS_EDIT_CALENDARS'), SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/categories.php', array('type' => 'EVT')), 'bi-hdd-stack-fill');
                }

                // create a filter menu with elements for calendar and start/end date
                $form = new FormPresenter('adm_navbar_filter_form', 'modules/events.filter.tpl', ADMIDIO_URL . FOLDER_MODULES . '/events.php', $page, array('type' => 'navbar', 'setFocus' => false));
                if ($gSettingsManager->getBool('events_rooms_enabled')) {
                    $selectBoxEntries = array('cards' => $gL10n->get('SYS_DETAILED'), 'list_compact' => $gL10n->get('SYS_COMPACT'), 'list_room' => $gL10n->get('SYS_COMPACT') . ' - ' . $gL10n->get('SYS_ROOM'), 'list_participants' => $gL10n->get('SYS_COMPACT') . ' - ' . $gL10n->get('SYS_PARTICIPANTS'), 'list_description' => $gL10n->get('SYS_COMPACT') . ' - ' . $gL10n->get('SYS_DESCRIPTION'));
                } else {
                    $selectBoxEntries = array('cards' => $gL10n->get('SYS_DETAILED'), 'list_compact' => $gL10n->get('SYS_COMPACT'), 'list_participants' => $gL10n->get('SYS_COMPACT') . ' - ' . $gL10n->get('SYS_PARTICIPANTS'), 'list_description' => $gL10n->get('SYS_COMPACT') . ' - ' . $gL10n->get('SYS_DESCRIPTION'));
                }
                $form->addSelectBox('mode', $gL10n->get('SYS_VIEW'), $selectBoxEntries, array('defaultValue' => $getMode, 'showContextDependentFirstEntry' => false));
                $form->addSelectBoxForCategories('cat_uuid', $gL10n->get('SYS_CALENDAR'), $gDb, 'EVT', FormPresenter::SELECT_BOX_MODUS_FILTER, array('defaultValue' => $getCatUuid));
                $form->addInput('date_from', $gL10n->get('SYS_START'), $dateStart, array('type' => 'date', 'maxLength' => 10));
                $form->addInput('date_to', $gL10n->get('SYS_END'), $dateEnd, array('type' => 'date', 'maxLength' => 10));
                $form->addInput('date_mode', '', $dateMode, array('property' => FormPresenter::FIELD_HIDDEN));
                $form->addSubmitButton('adm_button_send', $gL10n->get('SYS_OK'));
                $form->addToHtmlPage();
            }
        } else { // $outputMode = 'print'
            $page->assignSmartyVariable('classTable', 'table table-sm table-striped align-middle lh-sm');

            // create an HTML page object without the custom theme files
            $page->setPrintMode();

            if ($getEventUuid === '') {
                $page->addHtml('<h3>' . $gL10n->get('SYS_PERIOD_FROM_TO', array($dateStartFormatted, $dateEndFormatted)) . '</h3>');
            }
        }

        if ($eventsResult['totalCount'] === 0) {
            // No events found
            if ($getEventUuid !== '') {
                $page->addHtml('<p>' . $gL10n->get('SYS_NO_ENTRY') . '</p>');
            } else {
                $page->addHtml('<p>' . $gL10n->get('SYS_NO_ENTRIES') . '</p>');
            }
        } else {
            $weekdayFormat = $gSettingsManager->getString('events_weekday_format');
            // the weekday is shown in its own column, so the column width fits to the weekday names of every language
            $showWeekdayColumn = ($weekdayFormat !== 'none');

            // Output table header for compact view
            if ($getView !== 'detail') { // $getView = 'compact' or 'room' or 'participants' or 'description'
                $page->setContentFullWidth();
                $compactTable = new DataTables($page, 'adm_events_table');
                $compactTable->setRowsPerPage($gSettingsManager->getInt('events_per_page'));

                $columnHeading = array();
                $columnAlign = array();

                // period and weekday are only shown as columns on desktop screens, on smaller screens they are shown
                // below the title. The DataTables class "desktop" lets the responsive extension know that the columns
                // are hidden, so it can collapse other columns if the table is still too wide.
                $periodClass = '';
                if ($outputMode === 'html') {
                    $periodClass = 'desktop';
                }

                switch ($getView) {
                    case 'compact':
                        $columnHeading = array('&nbsp;', $gL10n->get('SYS_PERIOD'), $gL10n->get('SYS_EVENT'), $gL10n->get('SYS_PARTICIPANTS'), $gL10n->get('SYS_VENUE'), $gL10n->get('SYS_CALENDAR'));
                        $columnAlign = array('left', 'left', 'left', 'left', 'left', 'left');
                        $columnClass = array('text-nowrap', $periodClass, '', '', '', '');
                        $data['column_width'] = array('1%', '1%', '', '', '', '');
                        break;
                    case 'room':
                        $columnHeading = array('&nbsp;', $gL10n->get('SYS_PERIOD'), $gL10n->get('SYS_EVENT'), $gL10n->get('SYS_ROOM'), $gL10n->get('SYS_LEADERS'), $gL10n->get('SYS_PARTICIPANTS'), $gL10n->get('SYS_CALENDAR'));
                        $columnAlign = array('left', 'left', 'left', 'left', 'left', 'left', 'left');
                        $columnClass = array('text-nowrap', $periodClass, '', '', '', '', '');
                        $data['column_width'] = array('1%', '1%', '', '', '', '', '');
                        break;
                    case 'participants':
                        $columnHeading = array('&nbsp;', $gL10n->get('SYS_PERIOD'), $gL10n->get('SYS_EVENT'), $gL10n->get('SYS_PARTICIPANTS'), $gL10n->get('SYS_CALENDAR'));
                        $columnAlign = array('left', 'left', 'left', 'left', 'left');
                        $columnClass = array('text-nowrap', $periodClass, '', '', '');
                        $data['column_width'] = array('1%', '1%', '', '35%', '');
                        break;
                    case 'description':
                        $columnHeading = array('&nbsp;', $gL10n->get('SYS_PERIOD'), $gL10n->get('SYS_EVENT'), $gL10n->get('SYS_DESCRIPTION'), $gL10n->get('SYS_CALENDAR'));
                        $columnAlign = array('left', 'left', 'left', 'left', 'left');
                        $columnClass = array('text-nowrap', $periodClass, '', '', '');
                        $data['column_width'] = array('1%', '1%', '', '35%', '');
                        break;
                }

                $columnOffset = 0;
                if ($showWeekdayColumn) {
                    array_splice($columnHeading, 1, 0, array($gL10n->get('SYS_WEEKDAY')));
                    array_splice($columnAlign, 1, 0, array('left'));
                    array_splice($columnClass, 1, 0, array(trim('text-nowrap ' . $periodClass)));
                    array_splice($data['column_width'], 1, 0, array('1%'));
                    $columnOffset = 1;
                }

                if ($outputMode === 'html') {
                    $columnHeading[] = '&nbsp;';
                    $columnAlign[] = 'right';
                    $columnClass[] = 'text-nowrap';
                    $data['column_width'][] = '1%';
                    $columnsWithoutSort = array(1, count($columnHeading));
                    if ($showWeekdayColumn) {
                        $columnsWithoutSort[] = 2;
                    }
                    $compactTable->disableColumnsSort($columnsWithoutSort);

                    // Responsive priorities:
                    // Priority 1: Status / Collapse column (Column 1) and Title
                    // These must NEVER be hidden on mobile so rows can be expanded and status is visible.
                    $compactTable->setColumnsNotHideResponsive(array(1, 3 + $columnOffset), 1);

                    // Priority 2: Actions (Last Column)
                    $compactTable->setColumnsNotHideResponsive(array(count($columnHeading)), 2);

                    if ($getView === 'compact') {
                        $compactTable->setColumnsNotHideResponsive(array(5 + $columnOffset), 3); // Ort (Veranstaltungsort)
                        $compactTable->setColumnsNotHideResponsive(array(4 + $columnOffset), 4); // Teilnehmende
                        $compactTable->setColumnsNotHideResponsive(array(6 + $columnOffset), 5); // Kalender
                        $priority = 6;
                    } else {
                        $priority = 3;
                        for ($col = 4 + $columnOffset; $col < count($columnHeading); $col++) {
                            $compactTable->setColumnsNotHideResponsive(array($col), $priority++);
                        }
                    }
                    // Zeitraum and Wochentag (on mobile, date and weekday are already shown in title column)
                    $compactTable->setColumnsNotHideResponsive(array(2 + $columnOffset), $priority);
                    if ($showWeekdayColumn) {
                        $compactTable->setColumnsNotHideResponsive(array(2), $priority + 1);
                    }
                }

                $data['headers'] = $columnHeading;
                $data['column_align'] = $columnAlign;
                $data['column_class'] = $columnClass;
            }

            // create a fake event object
            $event = new Event($gDb);
            $recurrenceEventUuidsById = array();

            foreach ($eventsResult['recordset'] as $row) {
                if ((int)$row['dat_evr_id'] > 0) {
                    $recurrenceEventUuidsById[(int)$row['dat_evr_id']][] = $row['dat_uuid'];
                }
            }

            foreach ($eventsResult['recordset'] as $row) {
                // write of current event data to an event object
                $event->clear();
                $event->setArray($row);

                $eventUUID = $event->getValue('dat_uuid');
                $eventRolId = $event->getValue('dat_rol_id');
                $eventRoleUUID = $row['rol_uuid'];
                $dateHeadline = $event->getValue('dat_headline');
                $recurrenceBadge = $this->getEventRecurrenceBadge($event);
                $eventDeleteMessage = $gL10n->get('SYS_WANT_DELETE_ENTRY', array($event->getValue('dat_begin', $gSettingsManager->getString('system_date')) . ' ' . $dateHeadline));
                $eventDeleteLabel = $gL10n->get('SYS_DELETE');
                $eventDeleteUrlParams = array('mode' => 'delete', 'dat_uuid' => $eventUUID);
                $eventEditUrlParams = array('mode' => 'edit', 'dat_uuid' => $eventUUID);
                if ($recurrenceBadge !== '') {
                    $eventDeleteMessage = $gL10n->get('SYS_RECURRENCE_DELETE_THIS_CONFIRM', array($event->getValue('dat_begin', $gSettingsManager->getString('system_date')) . ' ' . $dateHeadline));
                    $eventDeleteLabel = $gL10n->get('SYS_ONLY_THIS_DATE');
                    $eventDeleteUrlParams['recurrence_scope'] = 'this';
                    $eventEditUrlParams['recurrence_scope'] = 'this';
                }

                // initialize all output elements
                $attentionDeadline = '';
                $outputEndDate = '';
                $outputButtonParticipation = '';
                $outputButtonParticipants = '';
                $outputButtonParticipantsEmail = '';
                $outputButtonParticipantsAssign = '';
                $outputLinkLocation = '';
                $outputLinkRoom = '';
                $outputNumberMembers = '';
                $outputNumberLeaders = '';
                $outputDeadline = '';
                $eventElements = array();
                $participantsArray = array();
                $participateModalForm = false;

                // If extended options for participation are allowed, then use a modal form instead the dropdown button
                if ((int)$event->getValue('dat_allow_comments') === 1 || (int)$event->getValue('dat_additional_guests') === 1) {
                    $participateModalForm = true;
                }

                $beginDateTime = DateTimeUtils::parseDateTime($event->getValue('dat_begin', 'Y-m-d H:i:s'));
                $endDateTime = DateTimeUtils::parseDateTime($event->getValue('dat_end', 'Y-m-d H:i:s'));

                $formattedBeginDate = ($beginDateTime !== null)
                    ? DateTimeUtils::formatWithWeekday($beginDateTime, $weekdayFormat, null, null, true)
                    : $event->getValue('dat_begin', $gSettingsManager->getString('system_date'));

                // set the end date of event
                if ($event->getValue('dat_begin', $gSettingsManager->getString('system_date')) !== $event->getValue('dat_end', $gSettingsManager->getString('system_date'))) {
                    $formattedEndDate = ($endDateTime !== null)
                        ? DateTimeUtils::formatWithWeekday($endDateTime, $weekdayFormat, null, null, true)
                        : $event->getValue('dat_end', $gSettingsManager->getString('system_date'));
                    $outputEndDate = ' &ndash; ' . $formattedEndDate;
                }

                $actions = array();
                if ($outputMode === 'html') {
                    if ($event->isEditable()) {
                        $editAction = array(
                            'id' => 'edit',
                            'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', $eventEditUrlParams),
                            'icon' => 'bi bi-pencil-square',
                            'tooltip' => $gL10n->get('SYS_EDIT')
                        );
                        $deleteAction = array(
                            'id' => 'delete',
                            'dataHref' => 'callUrlHideElement(\'evt_' . $eventUUID . '\', \'' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', $eventDeleteUrlParams) . '\', \'' . $gCurrentSession->getCsrfToken() . '\')',
                            'dataMessage' => $eventDeleteMessage,
                            'icon' => 'bi bi-trash',
                            'tooltip' => $eventDeleteLabel
                        );
                        if ($recurrenceBadge !== '') {
                            unset($editAction['url'], $deleteAction['dataMessage']);
                            $editAction['popup'] = true;
                            $editAction['dataHref'] = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('mode' => 'recurrence_scope_form', 'dat_uuid' => $eventUUID, 'recurrence_action' => 'edit'));
                            $deleteAction['popup'] = true;
                            $deleteAction['dataHref'] = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('mode' => 'recurrence_scope_form', 'dat_uuid' => $eventUUID, 'recurrence_action' => 'delete'));
                            $deleteAction['tooltip'] = $gL10n->get('SYS_DELETE');
                        }
                        $actions['edit'] = $editAction;
                    }
                    if ($gSettingsManager->getBool('events_ical_export_enabled')) {
                        $actions['ical'] = array(
                            'id' => 'download_ical',
                            'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('dat_uuid' => $eventUUID, 'mode' => 'export')),
                            'icon' => 'bi bi-download',
                            'tooltip' => $gL10n->get('SYS_DOWNLOAD_ICAL')
                        );
                    }
                    if ($event->isEditable()) {
                        $actions['copy'] = array(
                            'id' => 'copy',
                            'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('mode' => 'edit', 'dat_uuid' => $eventUUID, 'copy' => 1)),
                            'icon' => 'bi bi-copy',
                            'tooltip' => $gL10n->get('SYS_COPY')
                        );
                        $actions['delete'] = $deleteAction;
                    }
                }

                $eventLocation = (string)$event->getValue('dat_location', 'database');
                if ($eventLocation !== '') {
                    // Show a map link, when at least 2 words available
                    // having more than 3 characters each
                    $countLocationWords = 0;
                    foreach (preg_split('/[,; ]/', $eventLocation) as $value) {
                        if (strlen($value) > 3) {
                            ++$countLocationWords;
                        }
                    }

                    if ($gSettingsManager->getBool('events_show_map_link') && $countLocationWords > 1 && $outputMode === 'html') {
                        $urlParam = $eventLocation;

                        $eventCountry = $event->getValue('dat_country');
                        if ($eventCountry) {
                            // Better results with additional country information
                            $urlParam .= ', ' . $eventCountry;
                        }
                        $locationUrl = SecurityUtils::encodeUrl('https://www.google.com/maps/search/', array('api' => 1, 'query' => $urlParam));

                        $outputLinkLocation = '
                        <a href="' . $locationUrl . '" target="_blank" title="' . $gL10n->get('SYS_SHOW_MAP') . '">' . $eventLocation . '</a>';

                        // if valid login and enough information about address exist - calculate the route
                        if ($gValidLogin && $gCurrentUser->getValue('STREET') !== '' && ($gCurrentUser->getValue('POSTCODE') !== '' || $gCurrentUser->getValue('CITY') !== '')) {
                            $routeOriginParam = array($gCurrentUser->getValue('STREET'));

                            if ($gCurrentUser->getValue('POSTCODE') !== '') {
                                $routeOriginParam[] = $gCurrentUser->getValue('POSTCODE');
                            }
                            if ($gCurrentUser->getValue('CITY') !== '') {
                                $routeOriginParam[] = $gCurrentUser->getValue('CITY');
                            }
                            if ($gCurrentUser->getValue('COUNTRY') !== '') {
                                $routeOriginParam[] = $gCurrentUser->getValue('COUNTRY');
                            }

                            $routeUrl = SecurityUtils::encodeUrl('https://www.google.com/maps/dir/', array('api' => 1, 'origin' => implode(', ', $routeOriginParam), 'destination' => $urlParam));

                            $outputLinkLocation .= '
                            <a class="admidio-icon-link" href="' . $routeUrl . '" target="_blank">
                                <i class="bi bi-sign-turn-right-fill" data-bs-toggle="tooltip" title="' . $gL10n->get('SYS_SHOW_ROUTE') . '"></i>
                            </a>';
                        }
                    } else {
                        $outputLinkLocation = $eventLocation;
                    }
                }

                // if active, then show room information
                $eventRoomId = $event->getValue('dat_room_id');
                if ($eventRoomId > 0) {
                    $room = new Room($gDb, $eventRoomId);

                    if ($outputMode === 'html') {
                        $roomLink = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_SYSTEM . '/msg_window.php', array('message_id' => 'room_detail', 'message_title' => 'SYS_ROOM_INFORMATION', 'room_uuid' => $room->getValue('room_uuid'), 'dat_uuid' => $eventUUID, 'inline' => 'true'));
                        $outputLinkRoom = '<a class="openPopup" href="javascript:void(0);" data-href="' . $roomLink . '">' . $room->getValue('room_name') . '</a>';
                    } else { // $outputMode = 'print'
                        $outputLinkRoom = $room->getValue('room_name');
                    }
                }

                if ($eventRolId > 0) {
                    $participants = new Participants($gDb, $eventRolId);

                    // check the rights if the user is allowed to view the participants, or he is allowed to participate
                    if ($gCurrentUser->hasRightViewRole((int)$event->getValue('dat_rol_id')) || $row['mem_leader'] == 1 || $gCurrentUser->isAdministratorEvents() || $event->allowedToParticipate()) {
                        $outputNumberMembers = $participants->getCount();
                        $outputNumberLeaders = $participants->getNumLeaders();
                        $participantsArray = $participants->getParticipantsArray();
                    }

                    // If a user is invited to the event, then the approval state is not initialized and has value "null" in the data table
                    if ($row['member_date_role'] > 0 && $row['member_approval_state'] == null) {
                        $row['member_approval_state'] = Participants::STATE_INVITED;
                    }

                    // set status of participation
                    switch ($row['member_approval_state']) {
                        case Participants::STATE_INVITED:
                            $buttonText = $gL10n->get('SYS_PARTICIPATE_QUESTION');
                            $iconParticipationStatus = '<i class="bi bi-person-plus-fill"></i>';
                            break;
                        case Participants::STATE_ATTENDING:
                            $buttonText = $gL10n->get('SYS_EVENT_PARTICIPATION_ATTEND');
                            $iconParticipationStatus = '<i class="bi bi-check-circle-fill admidio-event-approval-state-attend"></i>';
                            break;
                        case Participants::STATE_TENTATIVE:
                            $buttonText = $gL10n->get('SYS_EVENT_PARTICIPATION_TENTATIVE');
                            $iconParticipationStatus = '<i class="bi bi-question-circle-fill admidio-event-approval-state-tentative"></i>';
                            break;
                        case Participants::STATE_REFUSED:
                            $buttonText = $gL10n->get('SYS_EVENT_PARTICIPATION_CANCELED');
                            $iconParticipationStatus = '<i class="bi bi-x-circle-fill admidio-event-approval-state-cancel"></i>';
                            break;
                        default:
                            $buttonText = $gL10n->get('SYS_PARTICIPATE');
                            $iconParticipationStatus = '<i class="bi bi-pencil-square"></i>';
                    }

                    $buttonLabel = SecurityUtils::encodeHTML($buttonText);
                    if ($getView !== 'detail') {
                        // Status text only in detail view
                        $buttonText = '';
                    }

                    // show notice that no new participation could be assigned to the event because the deadline exceeded or
                    // the max number of participants is reached.
                    if ($event->deadlineExceeded() || $event->participantLimitReached()) {
                        // Show warning for member of the date role if the deadline is exceeded and now no changes are possible anymore
                        if ($participants->isMemberOfEvent($gCurrentUserId)) {
                            if ($getView !== 'detail') {
                                $outputButtonParticipation = $iconParticipationStatus;
                            }
                            $attentionDeadline = '
                                <div class="alert alert-info" role="alert">
                                    ' . $iconParticipationStatus . ' ' . $buttonText . '
                                    <i class="bi bi-info-circle-fill admidio-info-icon" data-bs-toggle="popover"
                                        data-bs-html="true" data-bs-trigger="hover click" data-bs-placement="auto"
                                        title="' . $gL10n->get('SYS_NOTE') . '" data-bs-content="' . SecurityUtils::encodeHTML($gL10n->get('SYS_DEADLINE_ATTENTION')) . '"></i>
                                </div>';
                        } elseif ($event->allowedToParticipate()) {
                            $attentionDeadline = '<div class="alert alert-info" role="alert">' . $gL10n->get('SYS_REGISTRATION_NOT_POSSIBLE') . '</div>';
                            $iconParticipationStatus = '';
                        }
                    }

                    // if the current user is allowed to participate, is already a member of the event or user could edit
                    // this event, then show buttons for participation
                    if ($event->possibleToParticipate()
                        || $participants->isMemberOfEvent($gCurrentUserId)
                        || $gCurrentUser->isAdministratorEvents()
                        || $participants->isLeader($gCurrentUserId)) {
                        if ($event->getValue('dat_deadline') !== null) {
                            $outputDeadline = $event->getValue('dat_deadline', $gSettingsManager->getString('system_date') . ' ' . $gSettingsManager->getString('system_time'));
                        }

                        // Links for the participation only in HTML mode
                        if ($outputMode === 'html') {
                            if ($event->possibleToParticipate()) {


                                $disableStatusAttend = '';
                                $disableStatusTentative = '';

                                // Check the limit of participants
                                if ($event->participantLimitReached()) {
                                    // Check current user. If a user is a member of the event role, then get their current approval status and set the options
                                    if (array_key_exists($gCurrentUserId, $participantsArray)) {
                                        switch ($participantsArray[$gCurrentUserId]['approved']) {
                                            case Participants::STATE_TENTATIVE:
                                                $disableStatusTentative = 'disabled';
                                                break;
                                            case Participants::STATE_ATTENDING:
                                                $disableStatusAttend = 'disabled';
                                                break;
                                            case Participants::STATE_REFUSED:
                                                $disableStatusAttend = 'disabled';
                                                $disableStatusTentative = 'disabled';
                                                break;
                                        }
                                    }
                                }

                                $buttonClass = ($getView === 'detail') ? 'btn btn-primary' : 'btn btn-sm btn-primary p-0 d-inline-flex align-items-center justify-content-center align-middle fs-6 lh-1 rounded-2';

                                if ($participateModalForm === false) {
                                    $outputButtonParticipation = '
                                <div class="btn-group admidio-event-approval" role="group">
                                    <button type="button" class="' . $buttonClass . ($getView === 'detail' ? ' dropdown-toggle' : '') . '" aria-label="' . $buttonLabel . '" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">' . $iconParticipationStatus . $buttonText . '</button>
                                    <ul class="dropdown-menu">
                                        <li>
                                            <a class="icon-link dropdown-item ' . $disableStatusAttend . '" href="javascript:void(0)" data-id="' . $eventUUID . '" data-mode="participate">
                                                <i class="bi bi-check-circle-fill admidio-event-approval-state-attend" data-bs-toggle="tooltip"></i>' . $gL10n->get('SYS_PARTICIPATE') . '
                                            </a>
                                        </li>';
                                    if ($gSettingsManager->getBool('events_may_take_part')) {
                                        $outputButtonParticipation .= '<li>
                                                <a class="icon-link dropdown-item ' . $disableStatusTentative . '" href="javascript:void(0)" data-id="' . $eventUUID . '" data-mode="participate_maybe">
                                                    <i class="bi bi-question-circle-fill admidio-event-approval-state-tentative" data-bs-toggle="tooltip"></i>' . $gL10n->get('SYS_EVENT_PARTICIPATION_TENTATIVE') . '
                                                </a>
                                            </li>';
                                    }
                                    $outputButtonParticipation .= '<li>
                                            <a class="icon-link dropdown-item " href="javascript:void(0)" data-id="' . $eventUUID . '" data-mode="participate_cancel">
                                                <i class="bi bi-x-circle-fill admidio-event-approval-state-cancel" data-bs-toggle="tooltip"></i>' . $gL10n->get('SYS_CANCEL') . '
                                            </a>
                                        </li>
                                    </ul>
                                </div>';
                                } else {
                                    $outputButtonParticipation = '
                                <div class="btn-group admidio-event-approval" role="group">
                                    <button type="button" class="' . $buttonClass . ' openPopup" aria-label="' . $buttonLabel . '"
                                        data-href="' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('mode' => 'participation_form', 'dat_uuid' => $eventUUID)) . '">' . $iconParticipationStatus . $buttonText . '</button>
                                </div>';
                                }
                            }

                            // Link to a participant list
                            if ($gCurrentUser->hasRightViewRole($eventRolId)) {
                                if ($outputNumberMembers > 0 || $outputNumberLeaders > 0) {
                                    $buttonURL = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/groups-roles/lists_show.php', array('mode' => 'html', 'role_list' => $eventRoleUUID));

                                    if ($getView === 'detail') {
                                        $outputButtonParticipants = '
                                        <button class="btn btn-primary" onclick="window.location.href=\'' . $buttonURL . '\'">
                                            <i class="bi bi-list-task"></i>' . $gL10n->get('SYS_SHOW_PARTICIPANTS') . '</button>';
                                    } else {
                                        $outputButtonParticipants = '
                                        <a class="admidio-icon-link" href="' . $buttonURL . '">
                                            <i class="bi bi-list-task" data-bs-toggle="tooltip" title="' . $gL10n->get('SYS_SHOW_PARTICIPANTS') . '"></i></a>';
                                    }
                                }
                            }

                            // Link to send email to participants
                            if ($gCurrentUser->hasRightSendMailToRole($eventRolId)) {
                                if ($outputNumberMembers > 0 || $outputNumberLeaders > 0) {
                                    $buttonURL = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/messages/messages_write.php', array('role_uuid' => $event->getValue('rol_uuid')));

                                    if ($getView === 'detail') {
                                        $outputButtonParticipantsEmail = '
                                        <button class="btn btn-primary" onclick="window.location.href=\'' . $buttonURL . '\'">
                                            <i class="bi bi-envelope-fill"></i>' . $gL10n->get('SYS_WRITE_EMAIL') . '</button>';
                                    } else {
                                        $outputButtonParticipantsEmail = '
                                        <a class="admidio-icon-link" href="' . $buttonURL . '">
                                            <i class="bi bi-envelope-fill" data-bs-toggle="tooltip" title="' . $gL10n->get('SYS_WRITE_EMAIL') . '"></i></a>';
                                    }
                                }
                            }

                            // Link for managing new participants
                            if ($participants->isLeader($gCurrentUserId)) {
                                $buttonURL = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/groups-roles/members_assignment.php', array('role_uuid' => $event->getValue('rol_uuid')));

                                if ($getView === 'detail') {
                                    $outputButtonParticipantsAssign = '
                                    <button class="btn btn-primary" onclick="window.location.href=\'' . $buttonURL . '\'">
                                        <i class="bi bi-person-plus-fill"></i>' . $gL10n->get('SYS_ASSIGN_PARTICIPANTS') . '</button>';
                                } else {
                                    $outputButtonParticipantsAssign = '
                                    <a class="admidio-icon-link" href="' . $buttonURL . '">
                                        <i class="bi bi-person-plus-fill" data-bs-toggle="tooltip" title="' . $gL10n->get('SYS_ASSIGN_PARTICIPANTS') . '"></i></a>';
                                }
                            }
                        }
                    }
                }

                if ($getView === 'detail') {
                    if (!$event->getValue('dat_all_day')) {
                        $timeFormat = $gSettingsManager->getString('system_time');
                        $dateFormat = $gSettingsManager->getString('system_date');

                        // Write start in an array
                        $eventElements[] = array($gL10n->get('SYS_START'), '<strong>' . $event->getValue('dat_begin', $timeFormat) . '</strong> ' . $gL10n->get('SYS_CLOCK'));
                        // Write the end in an array if not same day with same time
                        if ($event->getValue('dat_begin', $dateFormat) !== $event->getValue('dat_end', $dateFormat)
                            || $event->getValue('dat_begin', $timeFormat) !== $event->getValue('dat_end', $timeFormat)) {
                            $eventElements[] = array($gL10n->get('SYS_END'), '<strong>' . $event->getValue('dat_end', $timeFormat) . '</strong> ' . $gL10n->get('SYS_CLOCK'));
                        }
                    }

                    $eventElements[] = array($gL10n->get('SYS_CALENDAR'), '<strong>' . $event->getValue('cat_name') . '</strong>');
                    if ($outputLinkLocation !== '') {
                        $eventElements[] = array($gL10n->get('SYS_VENUE'), $outputLinkLocation);
                    }
                    if ($outputLinkRoom !== '') {
                        $eventElements[] = array($gL10n->get('SYS_ROOM'), $outputLinkRoom);
                    }
                    if ($outputDeadline !== '') {
                        $eventElements[] = array($gL10n->get('SYS_DEADLINE'), '<strong>' . $outputDeadline . '</strong>');
                    }

                    if ($outputNumberLeaders !== '') {
                        $eventElements[] = array($gL10n->get('SYS_LEADERS'), '<strong>' . $outputNumberLeaders . '</strong>');
                    }
                    if ($outputNumberMembers !== '') {
                        $eventElements[] = array($gL10n->get('SYS_PARTICIPANTS'), '<strong>' . $outputNumberMembers . '</strong>');
                    }

                    // show panel view of events

                    // Output of elements
                    // always 2 then line break
                    $firstElement = true;
                    $htmlDateElements = '';

                    foreach ($eventElements as $element) {
                        if ($element[1] !== '') {
                            if ($firstElement) {
                                $htmlDateElements .= '<div class="row">';
                            }

                            $htmlDateElements .= '<div class="col-sm-2 col-4">' . $element[0] . '</div>
                            <div class="col-sm-4 col-8">' . $element[1] . '</div>';

                            if ($firstElement) {
                                $firstElement = false;
                            } else {
                                $htmlDateElements .= '</div>';
                                $firstElement = true;
                            }
                        }
                    }

                    if (!$firstElement) {
                        $htmlDateElements .= '</div>';
                    }

                    $page->addHtml('
                    <div class="card admidio-blog ' . ($row['dat_highlight'] ? 'admidio-event-highlight' : '') . '" id="evt_' . $eventUUID . '">
                        <div class="card-header">
                            <i class="bi bi-calendar-week-fill"></i>' . $formattedBeginDate . $outputEndDate . ' ' . $dateHeadline . $recurrenceBadge);

                    $page->addHtml('
                        </div>
                            <div class="card-body">
                                ' . $htmlDateElements . '<br />');

                    if ($event->getValue('dat_description') !== '') {
                        // Show description only if it is not empty
                        if ($gSettingsManager->getInt('events_clamp_text_lines') > 0) {
                            $page->addHtml('
                                <div id="event_description_' . $eventUUID . '" class="clamp-text" style="--admidio-clamp-text-lines: ' . $gSettingsManager->getInt('events_clamp_text_lines') . ';">' . $event->getValue('dat_description') . '</div>
                                <div class="clamp-button">
                                    <a id="event_caret_description_' . $eventUUID . '" onclick="showHideMoreText($(this), [\'' . $gL10n->get('SYS_SHOW_MORE') . '\', \'' . $gL10n->get('SYS_SHOW_LESS') . '\']);" role="button" class="admidio-more-less-button" data-target="event_description_' . $eventUUID . '">
                                        ' . $gL10n->get('SYS_SHOW_MORE') . '
                                    </a>
                                </div>' . $attentionDeadline . '</br>');
                        } else {
                            $page->addHtml('
                                <p>' . $event->getValue('dat_description') . '</p>' . $attentionDeadline);
                        }
                    }

                    if ($outputButtonParticipation !== '' || $outputButtonParticipants !== '' || $outputButtonParticipantsEmail !== '' || $outputButtonParticipantsAssign !== '') {
                        $page->addHtml('<div id="btn_group_' . $eventUUID . '" class="btn-group">' . $outputButtonParticipation . $outputButtonParticipants . $outputButtonParticipantsEmail . $outputButtonParticipantsAssign . '</div>');
                    }
                    $page->addHtml('</div>');

                    if ($outputMode === 'html') {
                        $page->addHtml('
                        <div class="card-footer container">
                            <div class="row align-items-center">
                                <div class="col-auto">
                                    <img class="rounded-circle admidio-small-photo" src="' . (!empty($row['create_uuid'])
                                        ? SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/profile/profile_photo_show.php', array('user_uuid' => $row['create_uuid'], 'timestamp' => $row['create_timestamp_change']))
                                        : getThemedFile('/images/profile-photo-male.png')) . '" alt="" />
                                </div>
                                <div class="col admidio-info-category">
                                    <span class="admidio-info-created">' . $gL10n->get('SYS_CREATED_BY_AND_AT', array($event->getNameOfCreatingUser(), $event->getValue('dat_timestamp_create'))) . '</span>');

                        if ($event->getNameOfLastEditingUser() !== '') {
                            $page->addHtml('<span class="admidio-info-created">' . $gL10n->get('SYS_LAST_EDITED_BY', array($event->getNameOfLastEditingUser(), $event->getValue('dat_timestamp_change'))) . '</span>');
                        }
                        $page->addHtml('</div>');
                        if (!empty($actions)) {
                            $cardActions = array();
                            foreach (array('ical', 'copy', 'edit', 'delete') as $actionKey) {
                                if (isset($actions[$actionKey])) {
                                    $cardActions[] = $actions[$actionKey];
                                }
                            }
                            $actionsTemplate = $page->getSmartyTemplate()->createTemplate('sys-template-parts/list.functions.tpl');
                            $actionsTemplate->assign('cardActions', true);
                            $actionsTemplate->assign('data', array('uuid' => $eventUUID, 'actions' => $cardActions));
                            $actionsTemplate->assign('listId', 'events');
                            $page->addHtml('<div class="col-auto ms-auto text-nowrap">' . $actionsTemplate->fetch() . '</div>');
                        }
                        $page->addHtml('
                            </div>
                        </div>');
                    }
                    $page->addHtml('</div>');
                } else { // $getView = 'compact' or 'room' or 'participants' or 'description'
                    // show table view of events

                    // Change CSS class if event is highlighted
                    $cssClass = '';
                    if ($row['dat_highlight']) {
                        $cssClass = 'admidio-event-highlight';
                    }

                    $eventDateBegin = $event->getValue('dat_begin', $gSettingsManager->getString('system_date'));
                    $eventTimeBegin = $event->getValue('dat_begin', $gSettingsManager->getString('system_time'));
                    $eventDateEnd = $event->getValue('dat_end', $gSettingsManager->getString('system_date'));
                    $eventTimeEnd = $event->getValue('dat_end', $gSettingsManager->getString('system_time'));

                    $columnValues = array();

                    if ($outputButtonParticipation !== '') {
                        $columnValues[] = $outputButtonParticipation;
                    } else {
                        $columnValues[] = '';
                    }

                    $dateTimeSortKey = $event->getValue('dat_begin', 'Y-m-d H:i:s');
                    $isMultiDay = ($eventDateBegin !== $eventDateEnd);

                    if ($showWeekdayColumn) {
                        $weekdayBegin = DateTimeUtils::getLocalizedWeekday($beginDateTime, $weekdayFormat);
                        $weekdayEnd = DateTimeUtils::getLocalizedWeekday($endDateTime, $weekdayFormat);

                        if (!$isMultiDay) {
                            $columnValues[] = $weekdayBegin;
                        } elseif ($outputMode === 'html') {
                            // two lines like the period of events over several days
                            $columnValues[] = '<div>' . $weekdayBegin . '</div><div>' . $weekdayEnd . '</div>';
                        } else {
                            $columnValues[] = $weekdayBegin . ' &ndash; ' . $weekdayEnd;
                        }
                    }

                    if ($outputMode === 'html') {
                        $columnValues[] = '<span class="d-none">' . $dateTimeSortKey . '</span>' . $this->getTablePeriodHtml($event, 'none');

                        $eventTitleHtml = '<span class="d-none">' . $dateTimeSortKey . '</span>';
                        $eventTitleHtml .= '<a class="admidio-event-title fw-bold" href="' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('dat_uuid' => $eventUUID, 'mode' => 'cards', 'headline' => $dateHeadline)) . '">' . $dateHeadline . '</a>' . $recurrenceBadge;
                        // on small screens the period and weekday columns are hidden, so the period with weekday is shown below the title
                        $eventTitleHtml .= '<div class="text-muted small mt-1 admidio-event-period-small">' . $this->getTablePeriodHtml($event, $weekdayFormat) . '</div>';
                        if ($outputDeadline !== '') {
                            $eventTitleHtml .= '<div class="small text-danger mt-1 text-nowrap"><i class="bi bi-hourglass-split me-1"></i>' . $gL10n->get('SYS_DEADLINE') . ': ' . $outputDeadline . '</div>';
                        }
                        $columnValues[] = $eventTitleHtml;
                    } else {
                        $columnValues[] = $event->getDateTimePeriod(true, 'none');
                        $columnValues[] = $dateHeadline . ($recurrenceBadge !== '' ? ' ' . $this->getEventRecurrenceHint($event) : '');
                    }

                    if ($getView === 'room') {
                        $columnValues[] = $outputLinkRoom;
                        $columnValues[] = $outputNumberLeaders;
                    }

                    switch ($getView) {
                        case 'compact': // fallthrough
                        case 'room':
                            if ($eventRolId > 0) {
                                if ($event->getValue('dat_max_members') > 0) {
                                    $htmlParticipants = $outputNumberMembers . ' / ' . $event->getValue('dat_max_members');
                                } else {
                                    $htmlParticipants = $outputNumberMembers . '&nbsp;';
                                }

                                if ($outputNumberMembers > 0) {
                                    $htmlParticipants .= $outputButtonParticipants . $outputButtonParticipantsEmail;
                                }

                                $columnValues[] = $htmlParticipants;
                            } else {
                                $columnValues[] = '';
                            }
                            break;
                        case 'participants':
                            $columnValue = array();

                            if (is_array($participantsArray)) {
                                // Only show participants if user has the right to view the list, is leader or has permission to create/edit events
                                if ($gCurrentUser->hasRightViewRole((int)$event->getValue('dat_rol_id')) || $row['mem_leader'] == 1 || $gCurrentUser->isAdministratorEvents()) {
                                    foreach ($participantsArray as $participant) {
                                        if ($participant['approved'] === Participants::STATE_ATTENDING) {
                                            $columnValue[] = $participant['firstname'] . ' ' . $participant['surname'];
                                        } elseif ($participant['approved'] === Participants::STATE_TENTATIVE) {
                                            $columnValue[] = $participant['firstname'] . ' ' . $participant['surname'] . ' (' . $gL10n->get('SYS_EVENT_PARTICIPATION_TENTATIVE') . ')';
                                        }
                                    }
                                }
                            }
                            $columnValues[] = implode(', ', $columnValue);
                            break;
                        case 'description':
                            if ($gSettingsManager->getInt('events_clamp_text_lines') > 0) {
                                $descContent = '
                                    <div id="event_description_' . $eventUUID . '" class="clamp-text" style="--admidio-clamp-text-lines: ' . $gSettingsManager->getInt('events_clamp_text_lines') . ';">' . $event->getValue('dat_description') . '</div>
                                    <div class="clamp-button">
                                        <a id=event_caret_description_' . $eventUUID . '"" onclick="showHideMoreText($(this), ["' . $gL10n->get('SYS_SHOW_MORE') . '", "' . $gL10n->get('SYS_SHOW_LESS') . '"]);" role="button" class="admidio-more-less-button" data-target="event_description_' . $eventUUID . '">
                                            ' . $gL10n->get('SYS_SHOW_MORE') . '
                                        </a>
                                    </div>';
                            } else {
                                $descContent = $event->getValue('dat_description');
                            }
                            $columnValues[] = $descContent;
                            break;
                    }

                    if ($getView === 'compact') {
                        if ($outputLinkLocation !== '') {
                            $columnValues[] = $outputLinkLocation;
                        } else {
                            $columnValues[] = '';
                        }
                    }

                    $columnValues[] = Language::translateIfTranslationStrId($row['category_name']);

                    if ($outputMode === 'html') {
                        $actionsTemplate = $page->getSmartyTemplate()->createTemplate('sys-template-parts/list.functions.tpl');
                        $actionsTemplate->assign('data', array('uuid' => $eventUUID, 'actions' => $actions));
                        $actionsTemplate->assign('listId', 'events');
                        $columnValues[] = $actionsTemplate->fetch();
                    }

                    $data['rows'][] = array('id' => 'evt_' . $event->getValue('dat_uuid'), 'class' => $cssClass, 'data' => $columnValues);
                }
            }  // End foreach

            // Output table bottom for compact view
            if ($getView !== 'detail') { // $getView = 'compact' or 'room' or 'participants' or 'description'
                $compactTable->setColumnAlignByArray($columnAlign);
                $compactTable->createJavascript(count($data['rows']), count($data['headers']));

                $page->assignSmartyVariable('columnAlign', $data['column_align']);
                $page->assignSmartyVariable('columnClass', $data['column_class']);
                $page->assignSmartyVariable('columnWidth', $data['column_width']);
                $page->assignSmartyVariable('headers', $data['headers']);
                $page->assignSmartyVariable('rows', $data['rows']);

                $page->addHtmlByTemplate('modules/events.list.tpl');
            }
        }

        if ($getView === 'detail') {
            // If necessary, show links to navigate to the next and previous recordset of the query
            $baseUrl = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/events.php', array('mode' => $getMode, 'date_mode' => $dateMode, 'cat_uuid' => $getCatUuid, 'date_from' => $dateStart, 'date_to' => $dateEnd));
            $page->addHtml(admFuncGeneratePagination($baseUrl, $eventsResult['totalCount'], $eventsResult['limit'], $getStart));
        }
    }

    /**
     * Return the headline for the selected event filters and output mode.
     * @throws Exception
     */
    private function getEventHeadline(EventRepository $events, Category $category, string $outputMode): string
    {
        global $gL10n, $gCurrentOrganization;

        $headline = $gL10n->get('SYS_EVENTS');
        if ((int)$category->getValue('cat_id') > 0) {
            $headline .= ' - ' . $category->getValue('cat_name');
        }

        if ($events->getMode() === 'old'
        || ($events->getDateStart() < DATE_NOW && $events->getDateEnd() < DATE_NOW)) {
            $headline = $gL10n->get('SYS_PREVIOUS_EVENTS', array('')) . $headline;
        }

        if ($outputMode === 'print') {
            $headline = $gCurrentOrganization->getValue('org_longname') . ' - ' . $headline;
        }

        return $headline;
    }

    /**
     * Returns the period of the event for the events table. Events over several days get two lines,
     * one for the begin and one for the end.
     * @param Event $event The event whose period should be returned.
     * @param string $weekdayFormat Format of the weekday that is shown in front of the date: 'none', 'short' or 'long'.
     * @return string Returns the HTML of the period.
     * @throws Exception
     */
    private function getTablePeriodHtml(Event $event, string $weekdayFormat): string
    {
        global $gSettingsManager;

        $dateFormat = $gSettingsManager->getString('system_date');
        $timeFormat = $gSettingsManager->getString('system_time');

        if ($event->getValue('dat_begin', $dateFormat) === $event->getValue('dat_end', $dateFormat)) {
            return '<span class="text-nowrap"><i class="bi bi-calendar-event me-1"></i>' . $event->getDateTimePeriod(true, $weekdayFormat) . '</span>';
        }

        $beginPart = DateTimeUtils::formatWithWeekday(DateTimeUtils::parseDateTime($event->getValue('dat_begin', 'Y-m-d H:i:s')), $weekdayFormat, $dateFormat);
        $endPart = DateTimeUtils::formatWithWeekday(DateTimeUtils::parseDateTime($event->getValue('dat_end', 'Y-m-d H:i:s')), $weekdayFormat, $dateFormat);

        if (!$event->getValue('dat_all_day')) {
            $beginPart .= ' ' . $event->getValue('dat_begin', $timeFormat);
            $endPart .= ' ' . $event->getValue('dat_end', $timeFormat);
        }

        return '<div class="text-nowrap"><i class="bi bi-calendar-event me-1"></i>' . $beginPart . ' &ndash;</div>'
            . '<div class="text-nowrap"><i class="bi bi-arrow-return-right me-1 text-muted"></i>' . $endPart . '</div>';
    }

    private function getModeForView(string $view): string
    {
        switch ($view) {
            case 'room':
                return 'list_room';

            case 'participants':
                return 'list_participants';

            case 'description':
                return 'list_description';

            default:
                return 'list_compact';
        }
    }

    private function getPrintModeForView(string $view): string
    {
        switch ($view) {
            case 'room':
                return 'print_list_room';

            case 'participants':
                return 'print_list_participants';

            case 'description':
                return 'print_list_description';

            case 'compact':
                return 'print_list_compact';

            default:
                return 'print_cards';
        }
    }

    /**
     * Return a small recurrence hint for recurring events.
     * @throws Exception
     */
    private function getEventRecurrenceHint(Event $event): string
    {
        global $gL10n;

        $recurrenceStatus = (string)$event->getValue('dat_recurrence_status', 'database');

        if ($recurrenceStatus === 'master') {
            return $gL10n->get('SYS_REPEATS');
        }

        if ((int)$event->getValue('dat_evr_id') > 0 || in_array($recurrenceStatus, array('generated', 'modified'), true)) {
            return $gL10n->get('SYS_PART_OF_SERIES');
        }

        return '';
    }

    /**
     * Return the recurrence hint formatted as a compact badge.
     * @throws Exception
     */
    private function getEventRecurrenceBadge(Event $event): string
    {
        $recurrenceHint = $this->getEventRecurrenceHint($event);

        if ($recurrenceHint === '') {
            return '';
        }

        return ' <span class="badge bg-secondary">' . $recurrenceHint . '</span>';
    }
}
