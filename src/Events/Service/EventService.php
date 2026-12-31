<?php
namespace Admidio\Events\Service;

use Admidio\Categories\Entity\Category;
use Admidio\Components\Entity\Component;
use Admidio\Events\Entity\Event;
use Admidio\Events\Entity\EventRecurrence;
use Admidio\Events\Entity\Room;
use Admidio\Events\Repository\EventRepository;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Events\ValueObject\Participants;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Inventory\Entity\Reservation;
use Admidio\Inventory\Service\ReservationService;
use Admidio\Roles\Entity\Membership;
use Admidio\Users\Entity\User;
use DateInterval;
use DateTime;

/**
 * Service for event actions that are triggered by the events module router.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class EventService
{
    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Read room details only in the context of an event the current visitor may view.
     * @throws Exception
     */
    public function getRoomForEvent(string $eventUUID, string $roomUUID): Room
    {
        if ($eventUUID === '' || $roomUUID === '' || !Component::isVisible('EVENTS')) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $event = new Event($this->database);
        if (!$event->readDataByUuid($eventUUID) || !$event->isVisible()
            || $event->getValue('dat_recurrence_status') === 'cancelled') {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $room = new Room($this->database);
        if (!$room->readDataByUuid($roomUUID)
            || (int) $event->getValue('dat_room_id') !== (int) $room->getValue('room_id')) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        return $room;
    }

    /**
     * Delete a single event or cancel recurring event instances according to the selected recurrence scope.
     * @throws Exception
     */
    public function deleteEvent(string $eventUUID, string $recurrenceScope = 'this'): void
    {
        SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

        $this->deleteData($eventUUID, $recurrenceScope);
    }

    /**
     * Delete a single event or cancel recurring event instances without depending on an HTTP request.
     * @throws Exception
     */
    public function deleteData(string $eventUUID, string $recurrenceScope = 'this'): void
    {
        if ($eventUUID === '') {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $event = new Event($this->database);
        if (!$event->readDataByUuid($eventUUID)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        if (!$event->isEditable()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        if ($this->isRecurringEvent($event)) {
            if ($recurrenceScope === 'series') {
                $this->cancelFutureUnmodifiedEventSeries($event);
            } else {
                // Recurring occurrences are cancelled, not physically deleted. The participation role stays untouched
                // so existing participation data remains available for a later series management workflow.
                $this->database->startTransaction();
                (new ReservationService($this->database))->cancelEventReservations((int) $event->getValue('dat_id'));
                $event->setValue('dat_recurrence_status', 'cancelled');
                $event->setValue('dat_recurrence_scope', 'this');
                $event->save();
                $this->database->endTransaction();
            }
        } else {
            $event->delete();
        }
    }

    /**
     * Permanently delete a complete series, including past and manually handled occurrences.
     * This is deliberately separate from deleteData(), which preserves cancellation history.
     * @throws Exception
     */
    public function deleteSeriesData(string $eventUUID): void
    {
        $event = new Event($this->database);
        if ($eventUUID === '' || !$event->readDataByUuid($eventUUID)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }
        if (!$event->isEditable()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $this->database->startTransaction();
        try {
            $recurrenceId = $this->getEventRecurrenceId($event);
            // Block new occurrences from acquiring a reference while we collect the series.
            $this->database->queryPrepared(
                'SELECT evr_id FROM ' . TBL_EVENT_RECURRENCES . ' WHERE evr_id = ? FOR UPDATE',
                [$recurrenceId]
            )->fetchColumn();
            $repository = new EventRecurrenceRepository($this->database);
            $recurrence = $repository->readById($recurrenceId);
            if ($recurrence === null) {
                throw new Exception('SYS_RECURRENCE_NOT_FOUND');
            }
            $masterId = (int) $recurrence->getValue('evr_dat_id_master');

            // Retain the ids before deleting the rule: its FK sets dat_evr_id to NULL.
            // Lock the occurrences so concurrent changes cannot bypass the permission checks.
            $ids = $this->database->queryPrepared(
                'SELECT dat_id FROM ' . TBL_EVENTS . '
                 WHERE dat_evr_id = ? OR dat_id = ? ORDER BY dat_id FOR UPDATE',
                [$recurrenceId, $masterId]
            )->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                if (!(new Event($this->database, (int) $id))->isEditable()) {
                    throw new Exception('SYS_NO_RIGHTS');
                }
            }

            $repository->delete($recurrenceId);
            // Keep the master until the other occurrences and their dependent data are gone.
            foreach ($ids as $id) {
                if ((int) $id !== $masterId) {
                    (new Event($this->database, (int) $id))->delete();
                }
            }
            (new Event($this->database, $masterId))->delete();
            $this->database->endTransaction();
        } catch (\Throwable $exception) {
            $this->database->rollback();
            throw $exception;
        }
    }

    /**
     * Change the participation status of a user for an event.
     * @return array<string,string>
     * @throws Exception
     */
    public function changeParticipation(string $eventUUID, string $mode, string $userUUID = ''): array
    {
        global $gCurrentSession, $gCurrentUser, $gCurrentUserId, $gL10n, $gNavigation, $gProfileFields, $gSettingsManager;

        if ($eventUUID === '') {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $event = new Event($this->database);
        if (!$event->readDataByUuid($eventUUID)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $formValues = array();
        try {
            // check form field input and sanitized it from malicious content
            $eventsParticipationEditForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
        } catch (Exception $e) {
            // call was done directly through ajax then check session csrf token
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            $formValues['dat_comment'] = '';
            $formValues['additional_guests'] = '';
        }

        if (isset($eventsParticipationEditForm)) {
            $formValues = $eventsParticipationEditForm->validate($_POST);
        }

        // Hidden form fields can be changed by the client. Enforce the event's guest policy here.
        $additionalGuests = (int)$event->getValue('dat_additional_guests') === 1
            ? max(0, (int)$formValues['additional_guests'])
            : 0;

        $user = new User($this->database, $gProfileFields);
        if ($userUUID === '') {
            $userUUID = $gCurrentUser->getValue('usr_uuid');
        }
        $user->readDataByUuid($userUUID);

        $this->database->startTransaction();
        try {
            // Serialize capacity checks and membership writes on the participant role.
            $this->database->queryPrepared(
                'SELECT rol_id FROM ' . TBL_ROLES . ' WHERE rol_id = ? FOR UPDATE',
                array((int)$event->getValue('dat_rol_id'))
            )->fetchColumn();
            $event->readDataById((int)$event->getValue('dat_id'));
            $member = new Membership($this->database);
            $participants = new Participants($this->database, (int)$event->getValue('dat_rol_id'));
            $participationPossible = true;
            $outputMessage = '';

            // if user is no leader of the event then only allow to handle their own participation
            if (!$participants->isLeader($gCurrentUserId)) {
                $user->readDataByUuid($gCurrentUser->getValue('usr_uuid'));
            }

            // if current user is allowed to participate or user could edit this event then update user inputs
            if ($event->possibleToParticipate() || $participants->isLeader($gCurrentUserId)) {
                $member->readDataByRoleAndUser((int)$event->getValue('dat_rol_id'), (int)$user->getValue('usr_id'));
                $member->setValue('mem_comment', $formValues['dat_comment']);

                if ($member->isNewRecord()) {
                    $member->setValue('mem_begin', DATE_NOW);
                }

                if ($event->getValue('dat_max_members') > 0) {
                    $totalMembers = $participants->getCount();

                    $alreadyParticipating = $participants->isMemberOfEvent((int)$user->getValue('usr_id'));
                    $requiredSeats = $alreadyParticipating
                        ? $additionalGuests - (int)$member->getValue('mem_count_guests')
                        : 1 + $additionalGuests;
                    if ($totalMembers + $requiredSeats <= (int)$event->getValue('dat_max_members')) {
                        $member->setValue('mem_count_guests', $additionalGuests);
                    } else {
                        $participationPossible = false;
                    }

                    $outputMessage = $gL10n->get('SYS_ROLE_MAX_MEMBERS', array($event->getValue('dat_headline')));

                    if ($event->getValue('dat_max_members') === $totalMembers && !$participants->isMemberOfEvent($user->getValue('usr_id'))) {
                        $participationPossible = false;
                    }

                    if ($event->getValue('dat_max_members') > 0) {
                        $outputMessage .= '<br />' . $gL10n->get('SYS_MAX_PARTICIPANTS') . ':&nbsp;' . (int)$event->getValue('dat_max_members');
                    }
                } else {
                    $member->setValue('mem_count_guests', $additionalGuests);
                }

                if (!$participationPossible && $mode !== 'participate_cancel') {
                    throw new Exception('SYS_ROLE_MAX_MEMBERS', array($event->getValue('dat_headline')));
                }
                $member->save();

                if ($participationPossible || $mode === 'participate_cancel') {
                    switch ($mode) {
                        case 'participate':
                            $member->startMembership((int)$event->getValue('dat_rol_id'), $user->getValue('usr_id'), null, Participants::STATE_ATTENDING);
                            $outputMessage = $gL10n->get('SYS_ATTEND_EVENT', array($event->getValue('dat_headline'), $event->getValue('dat_begin')));
                            break;

                        case 'participate_cancel':
                            if ($gSettingsManager->getBool('events_save_cancellations')) {
                                $member->startMembership((int)$event->getValue('dat_rol_id'), $user->getValue('usr_id'), null, Participants::STATE_REFUSED);
                            } else {
                                $member->deleteMembership((int)$event->getValue('dat_rol_id'), $user->getValue('usr_id'));
                            }

                            $outputMessage = $gL10n->get('SYS_CANCEL_EVENT', array($event->getValue('dat_headline'), $event->getValue('dat_begin')));
                            break;

                        case 'participate_maybe':
                            $member->startMembership((int)$event->getValue('dat_rol_id'), $user->getValue('usr_id'), null, Participants::STATE_TENTATIVE);
                            $outputMessage = $gL10n->get('SYS_ATTEND_POSSIBLY', array($event->getValue('dat_headline'), $event->getValue('dat_begin')));
                            break;
                    }
                }
            } else {
                throw new Exception('SYS_PARTICIPATE_NO_RIGHTS');
            }

            $this->database->endTransaction();
        } catch (\Throwable $e) {
            $this->database->rollback();
            throw $e;
        }

        return array(
            'status' => 'success',
            'message' => $outputMessage,
            'url' => $gNavigation->getUrl()
        );
    }

    /**
     * Save event form data.
     * @return array<string,string>
     * @throws Exception
     */
    public function saveEvent(string $eventUUID = '', bool $copy = false, string $recurrenceScope = 'this'): array
    {
        $eventSaveService = new EventSaveService($this->database);

        return $eventSaveService->saveEvent($eventUUID, $copy, $recurrenceScope);
    }

    /**
     * Create a new request for a rejected or cancelled event reservation.
     * @return array<string,string>
     * @throws Exception
     */
    public function requestReservationAgain(string $eventUUID, int $itemId): array
    {
        global $gL10n, $gSettingsManager;

        SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

        if (!$gSettingsManager->getBool('inventory_reservations_enabled')
            || !$gSettingsManager->getBool('inventory_reservations_events_enabled')) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $event = new Event($this->database);
        if ($eventUUID === '' || !$event->readDataByUuid($eventUUID) || !$event->isEditable()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $reservation = (new ReservationService($this->database))->requestAgainForEvent(
            $itemId,
            (int) $event->getValue('dat_id'),
            new DateTime((string) $event->getValue('dat_begin', 'database')),
            new DateTime((string) $event->getValue('dat_end', 'database')),
        );

        $status = (string) $reservation->getValue('ivr_status');
        $statusLabel = $status === Reservation::STATUS_APPROVED
            ? $gL10n->get('SYS_STATUS_APPROVED')
            : $gL10n->get('SYS_STATUS_REQUESTED');

        return [
            'status' => 'success',
            'reservation_status' => $status,
            'reservation_status_label' => $statusLabel,
        ];
    }

    /**
     * Save already validated event values without depending on a session or HTTP form request.
     * @param array<string,mixed> $formValues
     * @throws Exception
     */
    public function saveData(string $eventUUID, array $formValues, string $userUUID = '', bool $copy = false, string $recurrenceScope = 'this'): Event
    {
        $eventSaveService = new EventSaveService($this->database);

        return $eventSaveService->saveData($eventUUID, $formValues, $userUUID, $copy, $recurrenceScope);
    }

    /**
     * Export matching events as iCal and send the file to the browser.
     * @param string $eventUUID UUID of a single event that should be exported
     * @param string $categoryUUID UUID of the calendar whose events should be exported
     * @param string $dateFrom First date of the exported range, or empty for the default range
     * @param string $dateTo Last date of the exported range, or empty for the default range
     * @param bool $inline Whether the response should be displayed inline instead of as an attachment
     * @param bool $varyByAuthorization Add a Vary header for token feeds and use a generic download filename
     * @throws Exception
     */
    public function exportICal(string $eventUUID = '', string $categoryUUID = '', string $dateFrom = '', string $dateTo = '', bool $inline = false, bool $varyByAuthorization = false): void
    {
        global $gCurrentOrganization, $gSettingsManager, $gTimezone, $gCurrentUser;

        if (!$gSettingsManager->getBool('events_ical_export_enabled')) {
            throw new Exception('SYS_ICAL_DISABLED');
        }

        if ($dateFrom === '') {
            $dateFrom = (new DateTime())->sub(new DateInterval('P6M'))->format('Y-m-d');
            $dateTo = DATE_MAX;
        }

        $events = new EventRepository($this->database);
        $visibleCategoryIds = array_merge(array(0), $gCurrentUser->getAllVisibleCategories('EVT'));
        $organizationFilename = FileSystemUtils::getSanitizedDownloadName($gCurrentOrganization->getValue('org_longname'));

        if ($eventUUID !== '') {
            $filename = $organizationFilename;
            if (!$varyByAuthorization) {
                $event = new Event($this->database);
                if ($event->readDataByUuid($eventUUID)
                    && in_array((int)$event->getValue('cat_id'), $visibleCategoryIds, true)
                ) {
                    $eventFilename = FileSystemUtils::getSanitizedDownloadName($event->getValue('dat_headline', 'database'));
                    if ($eventFilename !== '') {
                        $filename = $eventFilename;
                    }
                }
            }
            $events->setEventUuid($eventUUID);
        } else {
            $filename = $organizationFilename;
            $events->setDateRange($dateFrom, $dateTo);

            if ($categoryUUID !== '') {
                $events->setCategoryUuid($categoryUUID);
                if (!$varyByAuthorization) {
                    $calendar = new Category($this->database);
                    if ($calendar->readDataByUuid($categoryUUID)
                        && in_array((int)$calendar->getValue('cat_id'), $visibleCategoryIds, true)
                    ) {
                        $filename .= '-' . FileSystemUtils::getSanitizedDownloadName($calendar->getValue('cat_name'));
                    }
                }
            }
        }

        $contentDisposition = $inline ? 'inline' : 'attachment';

        if (!headers_sent()) {
            header('Content-Type: text/calendar; charset=utf-8');
            header('Content-Disposition: ' . FileSystemUtils::getContentDisposition($contentDisposition, $filename . '.ics'));

            // necessary for IE, because without it the download with SSL has problems
            header('Cache-Control: private');
            if ($varyByAuthorization) {
                header('Vary: Authorization');
            } else {
                header('Pragma: public');
            }
        }

        $eventRecords = $events->getDataSet()['recordset'];
        echo (new EventICalExportService($this->database, $gTimezone))->createCalendar($eventRecords, $visibleCategoryIds, $categoryUUID);
    }

    /**
     * Check if the event is part of a recurrence and can be cancelled without deleting its data.
     * @throws Exception
     */
    private function isRecurringEvent(Event $event): bool
    {
        $recurrenceStatus = (string)$event->getValue('dat_recurrence_status', 'database');

        return (int)$event->getValue('dat_evr_id') > 0
            || in_array($recurrenceStatus, array('master', 'generated', 'modified'), true);
    }

    /**
     * Return the recurrence id of an event, also if the event is the master and has no dat_evr_id yet.
     * @throws Exception
     */
    private function getEventRecurrenceId(Event $event): int
    {
        $recurrenceId = (int)$event->getValue('dat_evr_id');
        if ($recurrenceId > 0) {
            return $recurrenceId;
        }

        $recurrenceRepository = new EventRecurrenceRepository($this->database);
        $recurrence = $recurrenceRepository->readByMasterEventId((int)$event->getValue('dat_id'));

        return $recurrence === null ? 0 : (int)$recurrence->getValue('evr_id');
    }

    /**
     * Cancel all future visible occurrences of a recurrence.
     * @throws Exception
     */
    private function cancelFutureUnmodifiedEventSeries(Event $event): void
    {
        global $gCurrentUserId;

        $recurrenceId = $this->getEventRecurrenceId($event);
        if ($recurrenceId <= 0) {
            throw new Exception('SYS_RECURRENCE_NOT_FOUND');
        }

        $recurrence = new EventRecurrence($this->database, $recurrenceId);
        $masterEventId = (int)$recurrence->getValue('evr_dat_id_master');
        if ($masterEventId > 0 && $masterEventId !== (int)$event->getValue('dat_id')) {
            $masterEvent = new Event($this->database, $masterEventId);
            if (!$masterEvent->isEditable()) {
                throw new Exception('SYS_NO_RIGHTS');
            }
        }

        $seriesCancelFrom = DATE_NOW . ' 00:00:00';

        $this->database->startTransaction();

        $eventIds = $this->database->queryPrepared(
            'SELECT dat_id FROM ' . TBL_EVENTS . '
             WHERE (dat_evr_id = ? OR dat_id = ?) AND dat_begin >= ?
               AND dat_recurrence_status IN (?, ?, ?) ORDER BY dat_id',
            [$recurrenceId, $masterEventId, $seriesCancelFrom, 'master', 'generated', 'modified'],
        )->fetchAll(\PDO::FETCH_COLUMN);
        $reservationService = new ReservationService($this->database);
        foreach ($eventIds as $eventId) {
            $reservationService->cancelEventReservations((int) $eventId);
        }

        $sql = 'UPDATE ' . TBL_EVENTS . '
                   SET dat_recurrence_status = ?
                     , dat_recurrence_scope  = ?
                     , dat_usr_id_change     = ?
                     , dat_timestamp_change  = ?
                 WHERE (dat_evr_id = ? OR dat_id = ?)
                   AND dat_begin >= ?
                   AND dat_recurrence_status IN (?, ?, ?)';
        $this->database->queryPrepared($sql, array(
            'cancelled',
            'series',
            $gCurrentUserId,
            DATETIME_NOW,
            $recurrenceId,
            $masterEventId,
            $seriesCancelFrom,
            'master',
            'generated',
            'modified'
        ));

        // There is no dedicated active flag yet. Limit the rule to the current generation horizon
        // so later series management can treat the recurrence as stopped without deleting history.
        $recurrence->setValue('evr_generated_until', DATETIME_NOW);
        $recurrence->save();

        $this->database->endTransaction();
    }
}
