<?php
/**
 ***********************************************************************************************
 * Show event pages and handle event view routing.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 *
 * Parameters:
 *
 * mode      - cards        : (Default) shows events in detailed card view
 *             list_compact : shows compact event list
 *             list_room    : shows compact event list with room column
 *             list_participants : shows compact event list with participants column
 *             list_description  : shows compact event list with description column
 *             print_cards  : shows printable event card view
 *             print_list_compact : shows printable compact event list
 *             print_list_room    : shows printable compact event list with room column
 *             print_list_participants : shows printable compact event list with participants column
 *             print_list_description  : shows printable compact event list with description column
 *             new          : show form to create an event
 *             edit         : show form to edit an event
 *             save         : save event form data
 *             delete       : delete or cancel an event
 *             export       : export event data in iCal format
 *             subscribe    : subscribe event data in iCal format
 *             feed         : token protected iCal feed with HTTP Basic authentication
 *             recurrence_scope_form: show modal form to choose recurrence edit/delete scope
 *             participation_form: show the modal form to edit participation details
 *             participate  : user attends to the event
 *             participate_cancel - user cancels participation of the event
 *             participate_maybe  - user may participate in the event
 * start     - Position of query recordset where the visual output should start
 * cat_uuid  - show all events of calendar with this UUID
 * dat_uuid  - UUID of a single event that should be shown
 * show      - all               : (Default) show all events
 *           - maybe_participate : Show only events where the current user participates or could participate
 *           - only_participate  : Show only events where the current user participates
 * date_mode - actual      : (Default) shows actual events and all events in future
 *             old         : shows events in the past
 *             all         : shows all events in past and future
 * date_from - set the minimum date of the events that should be shown
 * date_to   - set the maximum date of the events that should be shown
 * recurrence_action - edit  : choose scope for editing a recurring event
 *                     delete: choose scope for deleting a recurring event
 ***********************************************************************************************
 */

use Admidio\Events\Service\CalendarFeedAuthService;
use Admidio\Events\Service\EventService;
use Admidio\Infrastructure\Exception;
use Admidio\UI\Presenter\EventFormPresenter;
use Admidio\UI\Presenter\EventListPresenter;

// Identify token feeds before the bootstrap so initialization failures can use the feed error
// response instead of printing a database or bootstrap error.
$isCalendarFeedRequest = isset($_GET['mode']) && is_string($_GET['mode']) && $_GET['mode'] === 'feed';
if ($isCalendarFeedRequest) {
    $GLOBALS['gCalendarFeedRequest'] = true;
    /**
     * Send the generic feed error response for failures before or during request handling.
     *
     * @param Throwable|null $exception Failure that interrupted initialization or feed processing.
     * @return void
     */
    $GLOBALS['gCalendarFeedErrorHandler'] = static function (?Throwable $exception = null): void {
        if (isset($GLOBALS['gLogger'])) {
            $GLOBALS['gLogger']->error('Calendar feed request failed', array(
                'exception' => $exception !== null ? get_class($exception) : 'BootstrapError',
                'message' => $exception !== null ? $exception->getMessage() : 'Calendar feed initialization failed'
            ));
        }

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo isset($GLOBALS['gL10n'])
            ? $GLOBALS['gL10n']->get('SYS_CALENDAR_FEED_ERROR')
            : 'The calendar feed could not be generated.';
    };
}

try {
    require_once(__DIR__ . '/../system/common.php');

    // Initialize and check the parameters
    $getMode = admFuncVariableIsValid($_GET, 'mode', 'string', ['defaultValue' => 'cards', 'validValues' => ['cards', 'list_compact', 'list_room', 'list_participants', 'list_description', 'print_cards', 'print_list_compact', 'print_list_room', 'print_list_participants', 'print_list_description', 'new', 'edit', 'save', 'delete', 'export', 'subscribe', 'feed', 'recurrence_scope_form', 'participation_form', 'participate', 'participate_cancel', 'participate_maybe', 'reservation_request_again', 'reservation_status_data']]);
    $getStart = admFuncVariableIsValid($_GET, 'start', 'int');
    $getCatUuid = admFuncVariableIsValid($_GET, 'cat_uuid', 'uuid');
    $getEventUuid = admFuncVariableIsValid($_GET, 'dat_uuid', 'uuid');
    $getShow = admFuncVariableIsValid($_GET, 'show', 'string', array('defaultValue' => 'all', 'validValues' => array('all', 'maybe_participate', 'only_participate')));
    $getDateMode = admFuncVariableIsValid($_GET, 'date_mode', 'string', array('defaultValue' => 'actual', 'validValues' => array('actual', 'old', 'all')));
    $getDateFrom = admFuncVariableIsValid($_GET, 'date_from', 'date');
    $getDateTo = admFuncVariableIsValid($_GET, 'date_to', 'date');
    $getCopy = admFuncVariableIsValid($_GET, 'copy', 'bool');
    $getRecurrenceScope = admFuncVariableIsValid($_GET, 'recurrence_scope', 'string', array('defaultValue' => 'this', 'validValues' => array('this', 'series')));
    $getRecurrenceAction = admFuncVariableIsValid($_GET, 'recurrence_action', 'string', array('defaultValue' => 'edit', 'validValues' => array('edit', 'delete')));
    $getUserUuid = admFuncVariableIsValid($_GET, 'user_uuid', 'uuid', $gValidLogin ? array('defaultValue' => $gCurrentUser->getValue('usr_uuid')) : array());
    $getReservationItemId = admFuncVariableIsValid($_GET, 'reservation_item_id', 'int');
    $getOrgShortName = admFuncVariableIsValid($_GET, 'org_shortname', 'string');

    // Token based feeds authenticate themselves and must never reach the HTML login.
    if ($getMode === 'feed') {
        $feedAuthService = new CalendarFeedAuthService($gDb);
        $feedAuthentication = $feedAuthService->authorize($getOrgShortName);
        if ($feedAuthentication === null) {
            exit();
        }

        $feedAuthService->establishContext($feedAuthentication);

        // A token bound to one calendar always exports that calendar. Tokens
        // without a calendar may be restricted by the cat_uuid request parameter.
        // Single-event URLs are deliberately ignored: otherwise a token bound to
        // one calendar could export individual events from any other calendar.
        $feedCategoryUuid = (string)$feedAuthentication['feed']->getValue('cfd_cat_uuid', 'database');
        if ($feedCategoryUuid === '') {
            $feedCategoryUuid = $getCatUuid;
        }

        $eventService = new EventService($gDb);
        $eventService->exportICal('', $feedCategoryUuid, $getDateFrom, $getDateTo, true, true);
        exit();
    }

    // check if module is active
    if ($gSettingsManager->getInt('events_module_enabled') === 0) {
        throw new Exception('SYS_MODULE_DISABLED');
    } elseif ($gSettingsManager->getInt('events_module_enabled') === 2) {
        // module only for valid Users
        require(__DIR__ . '/../system/login_valid.php');
    }

    $eventPresenter = new EventListPresenter($getEventUuid);
    $eventFormPresenter = new EventFormPresenter($getEventUuid);

    switch ($getMode) {
        case 'cards':
            $eventPresenter->createCards($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo);
            $eventPresenter->show();
            break;

        case 'list_compact':
            $eventPresenter->createCompactList($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo, 'compact');
            $eventPresenter->show();
            break;

        case 'list_room':
            $eventPresenter->createCompactList($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo, 'room');
            $eventPresenter->show();
            break;

        case 'list_participants':
            $eventPresenter->createCompactList($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo, 'participants');
            $eventPresenter->show();
            break;

        case 'list_description':
            $eventPresenter->createCompactList($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo, 'description');
            $eventPresenter->show();
            break;

        case 'print_cards':
            $eventPresenter->createPrintView($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo, 'detail');
            $eventPresenter->show();
            break;

        case 'print_list_compact':
            $eventPresenter->createPrintView($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo, 'compact');
            $eventPresenter->show();
            break;

        case 'print_list_room':
            $eventPresenter->createPrintView($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo, 'room');
            $eventPresenter->show();
            break;

        case 'print_list_participants':
            $eventPresenter->createPrintView($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo, 'participants');
            $eventPresenter->show();
            break;

        case 'print_list_description':
            $eventPresenter->createPrintView($getDateMode, $getStart, $getCatUuid, $getEventUuid, $getShow, $getDateFrom, $getDateTo, 'description');
            $eventPresenter->show();
            break;

        case 'new':
        case 'edit':
            require(__DIR__ . '/../system/login_valid.php');
            $eventFormPresenter->createEditForm($getEventUuid, $getCopy, $getRecurrenceScope);
            $eventFormPresenter->show();
            break;

        case 'save':
            require(__DIR__ . '/../system/login_valid.php');
            $eventService = new EventService($gDb);
            echo json_encode($eventService->saveEvent($getEventUuid, $getCopy, $getRecurrenceScope));
            break;

        case 'export':
        case 'subscribe':
            $eventService = new EventService($gDb);
            $eventService->exportICal($getEventUuid, $getCatUuid, $getDateFrom, $getDateTo, $getMode === 'subscribe');
            break;

        case 'delete':
            require(__DIR__ . '/../system/login_valid.php');
            $eventService = new EventService($gDb);
            $eventService->deleteEvent($getEventUuid, $getRecurrenceScope);
            echo json_encode(array('status' => 'success'));
            break;

        case 'recurrence_scope_form':
            require(__DIR__ . '/../system/login_valid.php');
            header('Content-type: text/html; charset=utf-8');
            echo $eventFormPresenter->createRecurrenceScopeForm($getEventUuid, $getRecurrenceAction);
            break;

        case 'participation_form':
            require(__DIR__ . '/../system/login_valid.php');
            header('Content-type: text/html; charset=utf-8');
            echo $eventFormPresenter->createParticipationForm($getEventUuid, $getUserUuid);
            break;

        case 'participate':
        case 'participate_cancel':
        case 'participate_maybe':
            require(__DIR__ . '/../system/login_valid.php');
            $eventService = new EventService($gDb);
            echo json_encode($eventService->changeParticipation($getEventUuid, $getMode, $getUserUuid));
            break;

        case 'reservation_request_again':
            require(__DIR__ . '/../system/login_valid.php');
            $eventService = new EventService($gDb);
            echo json_encode($eventService->requestReservationAgain($getEventUuid, $getReservationItemId));
            break;

        case 'reservation_status_data':
            require(__DIR__ . '/../system/login_valid.php');
            $getEventUuid = admFuncVariableIsValid($_GET, 'dat_uuid', 'uuid', ['requireValue' => true]);
            $getDraw = admFuncVariableIsValid($_GET, 'draw', 'int', ['requireValue' => true]);
            $getDataStart = admFuncVariableIsValid($_GET, 'start', 'int', ['requireValue' => true]);
            $getLength = admFuncVariableIsValid($_GET, 'length', 'int', ['requireValue' => true]);
            $getSearch = isset($_GET['search']) && is_array($_GET['search'])
                ? admFuncVariableIsValid($_GET['search'], 'value', 'string')
                : '';
            $getOrderColumn = -1;
            $getOrderDirection = 'desc';
            if (isset($_GET['order'][0]) && is_array($_GET['order'][0])) {
                $getOrderColumn = admFuncVariableIsValid($_GET['order'][0], 'column', 'int', ['defaultValue' => -1]);
                $getOrderDirection = admFuncVariableIsValid($_GET['order'][0], 'dir', 'string', ['defaultValue' => 'desc', 'validValues' => ['asc', 'desc']]);
            }
            header('Content-Type: application/json');
            echo json_encode($eventFormPresenter->getReservationStatusData(
                $getEventUuid,
                $getRecurrenceScope,
                $getDraw,
                $getDataStart,
                $getLength,
                $getSearch,
                $getOrderColumn,
                $getOrderDirection,
            ));
            break;
    }
} catch (Throwable $e) {
    if ($isCalendarFeedRequest
        && isset($GLOBALS['gCalendarFeedErrorHandler'])
        && is_callable($GLOBALS['gCalendarFeedErrorHandler'])
    ) {
        $GLOBALS['gCalendarFeedErrorHandler']($e);
    } elseif (in_array($getMode, array('participation_form', 'recurrence_scope_form'), true)) {
        $gMessage->showInModalWindow();
        handleException($e);
    } else {
        handleException($e, in_array($getMode, ['save', 'delete', 'export', 'subscribe', 'participate', 'participate_cancel', 'participate_maybe', 'reservation_request_again', 'reservation_status_data'], true));
    }
}
