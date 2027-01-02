<?php
namespace Admidio\Events\Service;

use Admidio\Categories\Entity\Category;
use Admidio\Events\Entity\Event;
use Admidio\Events\Entity\Room;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Events\Repository\EventReminderRepository;
use Admidio\Events\ValueObject\EventOccurrence;
use Admidio\Events\ValueObject\EventRecurrenceRule;
use Admidio\Events\ValueObject\Participants;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Inventory\Entity\Reservation;
use Admidio\Inventory\Service\InventoryAccessService;
use Admidio\Inventory\Service\ReservationService;
use Admidio\Roles\Entity\Membership;
use Admidio\Roles\Entity\Role;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Users\Entity\User;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Service that validates and saves event form submissions.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class EventSaveService
{
    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Create or edit an event from the submitted event form values.
     * @return array<string,string>
     * @throws Exception
     */
    public function saveEvent(string $eventUUID = '', bool $copy = false, string $recurrenceScope = 'this'): array
    {
        global $gCurrentSession, $gNavigation;

        // save the country only together with the location
        if (strlen((string)($_POST['dat_location'] ?? '')) === 0) {
            $_POST['dat_country'] = null;
        }

        // check form field input and sanitized it from malicious content
        $eventEditForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
        $formValues = $eventEditForm->validate($_POST);

        $this->saveData($eventUUID, $formValues, '', $copy, $recurrenceScope);

        $gNavigation->deleteLastUrl();

        return array('status' => 'success', 'url' => $gNavigation->getUrl());
    }

    /**
     * Create or edit an event from already validated event values.
     * This method must not depend on a session, HTTP request or FormPresenter object so CLI tasks can reuse it.
     * Participation roles are validated against the current or global organization and must not be
     * system roles or event roles.
     *
     * @param string $eventUUID UUID of the event to edit; empty creates a new event.
     * @param array<string,mixed> $formValues Validated event form values.
     * @param string $userUUID UUID of the user to assign as participant; empty uses the logged-in user.
     * @param bool $copy Copy the referenced event instead of editing it.
     * @param string $recurrenceScope Scope for recurring event edits, e.g. "this" or "series".
     * @return Event Saved event entity.
     * @throws Exception
     */
    public function saveData(string $eventUUID, array $formValues, string $userUUID = '', bool $copy = false, string $recurrenceScope = 'this'): Event
    {
        global $gCurrentOrgId, $gCurrentUser, $gDb, $gL10n, $gProfileFields, $gSettingsManager, $gTimezone, $gValidLogin;

        $originalEventUuid = '';

        if ($copy) {
            $originalEventUuid = $eventUUID;
            $eventUUID = '';

            $originalEvent = new Event($this->database);
            if ($originalEventUuid === '' || !$originalEvent->readDataByUuid($originalEventUuid) || !$originalEvent->isEditable()) {
                throw new Exception('SYS_NO_RIGHTS');
            }
        }

        $event = new Event($this->database);
        if ($eventUUID !== '' && !$event->readDataByUuid($eventUUID)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $user = new User($this->database, $gProfileFields);
        if ($userUUID !== '') {
            if ($gValidLogin
                && $userUUID !== (string)$gCurrentUser->getValue('usr_uuid')
                && !$gCurrentUser->isAdministrator()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            $user->readDataByUuid($userUUID);
        } elseif ($gValidLogin) {
            // Event edit forms use "current user assigned" semantics. Do not allow a crafted user_uuid
            // parameter to assign or unassign another user while saving events or recurrence instances.
            $user->readDataByUuid($gCurrentUser->getValue('usr_uuid'));
        }

        if ($eventUUID !== '') {
            if (!$event->isEditable()) {
                throw new Exception('SYS_NO_RIGHTS');
            }
        } elseif (count($gCurrentUser->getAllEditableCategories('EVT')) === 0) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        // Create a new event or edit an existing event
        if (strlen((string)($formValues['dat_location'] ?? '')) === 0) {
            $formValues['dat_country'] = null;
        }

        if ($formValues['event_participation_possible'] == 1
            && (!isset($formValues['adm_event_participation_right']) || array_count_values($formValues['adm_event_participation_right']) == 0)) {
            throw new Exception('SYS_FIELD_EMPTY', array('SYS_REGISTRATION_POSSIBLE_FOR'));
        }

        $calendar = new Category($gDb);
        $calendar->readDataByUuid($formValues['cat_uuid']);
        $formValues['dat_cat_id'] = $calendar->getValue('cat_id');

        $isAllDay = (string)$formValues['dat_all_day'] === '1';

        if ($isAllDay) {
            $formValues['event_from_time'] = '00:00';
            $formValues['event_to_time'] = '00:00';
        }

        // ------------------------------------------------
        // Check valid format of date and time input
        // ------------------------------------------------

        $startDateTime = DateTime::createFromFormat('Y-m-d H:i', $formValues['event_from'] . ' ' . $formValues['event_from_time']);
        if (!$startDateTime) {
            // Error: now check if date format or time format was wrong and show message
            $startDateTime = DateTime::createFromFormat('Y-m-d', $formValues['event_from']);

            if (!$startDateTime) {
                throw new Exception('SYS_DATE_INVALID', array('SYS_START', 'YYYY-MM-DD'));
            } else {
                throw new Exception('SYS_TIME_INVALID', array($gL10n->get('SYS_TIME') . ' ' . $gL10n->get('SYS_START'), 'HH:ii'));
            }
        } else {
            // now write date and time with database format to date object
            $formValues['dat_begin'] = $formValues['event_from'] . ' ' . $formValues['event_from_time'];
        }

        // if date-to is not filled then take date-from
        if (strlen($formValues['event_to']) === 0) {
            $formValues['event_to'] = $formValues['event_from'];
        }
        if (strlen($formValues['event_to_time']) === 0) {
            $formValues['event_to_time'] = $formValues['event_from_time'];
        }

        $endDateTime = DateTime::createFromFormat('Y-m-d H:i', $formValues['event_to'] . ' ' . $formValues['event_to_time']);

        if (!$endDateTime) {
            // Error: now check if date format or time format was wrong and show message
            $endDateTime = DateTime::createFromFormat('Y-m-d', $formValues['event_to']);

            if (!$endDateTime) {
                throw new Exception('SYS_DATE_INVALID', array('SYS_END', 'YYYY-MM-DD'));
            } else {
                throw new Exception('SYS_TIME_INVALID', array($gL10n->get('SYS_TIME') . ' ' . $gL10n->get('SYS_END'), 'HH:ii'));
            }
        } else {
            // now write date and time with database format to date object
            $formValues['dat_end'] = $formValues['event_to'] . ' ' . $formValues['event_to_time'];
        }

        // DateTo should be greater than DateFrom (Timestamp must be less)
        if ($startDateTime > $endDateTime) {
            throw new Exception('SYS_DATE_END_BEFORE_BEGIN');
        }

        if (!isset($formValues['dat_room_id'])) {
            $formValues['dat_room_id'] = 0;
        }

        if (array_key_exists('dat_reminder_days', $formValues)) {
            $formValues['dat_reminder_days'] = is_numeric($formValues['dat_reminder_days'])
                ? min(99, max(0, (int) $formValues['dat_reminder_days']))
                : 0;
        }

        if (!is_numeric($formValues['dat_max_members'])) {
            $formValues['dat_max_members'] = 0;
        } else {
            // First check the current participants to prevent invalid reduction of the limit
            $participants = new Participants($gDb, (int)$event->getValue('dat_rol_id'));
            $totalMembers = $participants->getCount();

            if ($formValues['dat_max_members'] < $totalMembers && $formValues['dat_max_members'] > 0) {
                // minimum value must fit to current number of participants
                $formValues['dat_max_members'] = $totalMembers;
            }
        }

        if ($formValues['event_participation_possible'] == 1 && (string)$formValues['event_deadline'] !== '') {
            $formValues['dat_deadline'] = $formValues['event_deadline'] . ' ' . ((string)$formValues['event_deadline_time'] === '' ? '00:00' : $formValues['event_deadline_time']);
        } else {
            $formValues['dat_deadline'] = null;
        }

        if (isset($formValues['adm_event_participation_right'])) {
            $participationRoleIds = array_values(array_unique(array_filter(
                array_map('intval', $formValues['adm_event_participation_right']),
                static fn(int $roleId): bool => $roleId > 0
            )));

            if (count($participationRoleIds) > 0) {
                $allowedRoleCount = (int)$gDb->queryPrepared(
                    'SELECT COUNT(*)
                       FROM ' . TBL_ROLES . ' role
                 INNER JOIN ' . TBL_CATEGORIES . ' role_cat ON role_cat.cat_id = role.rol_cat_id
                      WHERE role.rol_id IN (' . Database::getQmForValues($participationRoleIds) . ')
                        AND role.rol_valid = true
                        AND role.rol_system = false
                        AND role_cat.cat_name_intern <> ?
                        AND (role_cat.cat_org_id = ? OR role_cat.cat_org_id IS NULL)',
                    array_merge($participationRoleIds, array('EVENTS', (int)$gCurrentOrgId))
                )->fetchColumn();

                if ($allowedRoleCount !== count($participationRoleIds)) {
                    throw new Exception('SYS_NO_RIGHTS');
                }
            }

            // save changed roles rights of the category
            $rightCategoryView = new RolesRights($gDb, 'category_view', (int)$calendar->getValue('cat_id'));

            // if roles for visibility are assigned to the category than check if the assigned roles of event participation
            // are within the visibility roles set otherwise show error
            if (count($rightCategoryView->getRolesIds()) > 0
                && count(array_intersect(array_map('intval', $formValues['adm_event_participation_right']), $rightCategoryView->getRolesIds())) !== count($formValues['adm_event_participation_right'])) {
                throw new Exception('SYS_EVENT_CATEGORIES_ROLES_DIFFERENT', array(implode(', ', $rightCategoryView->getRolesNames())));
            }
        }

        $isExistingRecurringEvent = $eventUUID !== '' && $this->isRecurringEvent($event);
        $isSeriesUpdate = $isExistingRecurringEvent && $recurrenceScope === 'series';
        $originalBegin = (string) $event->getValue('dat_begin', 'Y-m-d H:i:s');
        $originalReminderDays = (int) $event->getValue('dat_reminder_days');
        $seriesRecurrenceId = $isSeriesUpdate ? $this->getEventRecurrenceId($event) : 0;
        $beginChanged = false;
        if ($eventUUID !== '' && $originalBegin !== '') {
            // The form and the CLI submit minutes, while dat_begin is stored with seconds.
            // Compare normalized values so saving an event without changing its start keeps the
            // reminder timestamp.
            $beginChanged = (new DateTimeImmutable($originalBegin))->format('Y-m-d H:i')
                !== (new DateTimeImmutable((string) $formValues['dat_begin']))->format('Y-m-d H:i');
        }
        $reminderDaysChanged = array_key_exists('dat_reminder_days', $formValues)
            && (int) $formValues['dat_reminder_days'] !== $originalReminderDays;
        $recurrenceRule = $isExistingRecurringEvent && !$isSeriesUpdate ? null : $this->createEventRecurrenceRuleFromFormValues($formValues, $startDateTime);
        // Snapshot the reminder state before a series update. Afterwards only the occurrences
        // whose start or reminder days really changed are reset.
        $seriesReminderSnapshots = ($isSeriesUpdate && $seriesRecurrenceId > 0)
            ? $this->getSeriesReminderSnapshots($seriesRecurrenceId)
            : array();
        $recurrenceOccurrences = array();
        $eventTimezone = $gTimezone;
        $deadlineOffsetSeconds = null;
        $recurrenceOriginalBegin = (string)$event->getValue('dat_recurrence_original_begin', 'Y-m-d H:i:s');
        if ($recurrenceOriginalBegin === '') {
            $recurrenceOriginalBegin = (string)$event->getValue('dat_begin', 'Y-m-d H:i:s');
        }

        if ($isSeriesUpdate && $recurrenceRule === null) {
            throw new Exception('SYS_RECURRENCE_EDIT_SERIES_NOT_SUPPORTED');
        }

        if ($recurrenceRule !== null) {
            $recurrenceBeginDateTime = DateTimeImmutable::createFromMutable($startDateTime);
            $recurrenceEndDateTime = DateTimeImmutable::createFromMutable($endDateTime);

            if ($isAllDay) {
                $recurrenceEndDateTime = $recurrenceEndDateTime->setTime(23, 59, 59);
            }

            if ((string)$formValues['dat_deadline'] !== '') {
                $deadlineDateTime = DateTimeImmutable::createFromFormat('Y-m-d H:i', $formValues['dat_deadline']);
                if ($deadlineDateTime instanceof DateTimeImmutable) {
                    $deadlineOffsetSeconds = $recurrenceBeginDateTime->getTimestamp() - $deadlineDateTime->getTimestamp();
                }
            }

            $eventOccurrenceGenerator = new EventOccurrenceGenerator();
            $recurrenceOccurrences = $eventOccurrenceGenerator->generate(
                $recurrenceBeginDateTime,
                $recurrenceEndDateTime,
                $recurrenceRule,
                $eventTimezone,
                $isAllDay
            );

            if (count($recurrenceOccurrences) > EventOccurrenceGenerator::MAX_NEVER_OCCURRENCES) {
                throw new Exception('SYS_RECURRENCE_TOO_MANY_OCCURRENCES', array(EventOccurrenceGenerator::MAX_NEVER_OCCURRENCES));
            }
        }

        // ------------------------------------------------
        // Check if the selected room is already reserved for the appointment
        // ------------------------------------------------

        $roomCheckEndDateTime = clone $endDateTime;
        if ($isAllDay) {
            $roomCheckEndDateTime->setTime(23, 59, 59);
        }

        $reservationItemIds = $formValues['event_inventory_items'] ?? [];
        if (!is_array($reservationItemIds)) {
            $reservationItemIds = [$reservationItemIds];
        }
        $reservationItemIds = array_filter($reservationItemIds, static fn($itemId): bool => (int) $itemId > 0);
        // A session-stored form may still offer items after its user's permission or the
        // event reservation setting has changed. Recheck before writing any event data.
        if (count($reservationItemIds) > 0
            && (!$gSettingsManager->getBool('inventory_reservations_events_enabled')
                || !InventoryAccessService::canRequestReservation())) {
            throw new Exception('SYS_NO_RIGHTS');
        }
        // Editors without reservation-request permission do not receive the item controls. Keep
        // the existing event reservations in that case, so changing an event period cannot leave
        // their periods behind.
        if (!array_key_exists('event_inventory_items', $formValues) && (int) $event->getValue('dat_id') > 0) {
            $reservationItemIds = $this->getOpenEventReservationItemIds((int) $event->getValue('dat_id'));
        }
        if ($gSettingsManager->getBool('inventory_reservations_enabled')
            && count($reservationItemIds) > 0 && $startDateTime >= $roomCheckEndDateTime) {
            throw new Exception('SYS_RESERVATION_REQUIRES_TIME_PERIOD');
        }

        if ($gSettingsManager->getBool('events_rooms_enabled')) {
            $eventRoomId = (int)$formValues['dat_room_id'];

            if ($eventRoomId > 0) {
                if ($recurrenceRule !== null) {
                    $ignoredRecurrenceId = $isSeriesUpdate ? $this->getEventRecurrenceId($event) : null;
                    $this->checkEventRoomOccurrencesAvailable($recurrenceOccurrences, $eventRoomId, $eventUUID, $ignoredRecurrenceId);
                } else {
                    $this->checkEventRoomAvailable($startDateTime, $roomCheckEndDateTime, $eventRoomId, $eventUUID);
                }

                $event->setValue('dat_room_id', $eventRoomId);
                $room = new Room($gDb);
                $room->readDataById($eventRoomId);
                $number = (int)$room->getValue('room_capacity') + (int)$room->getValue('room_overhang');
                $event->setValue('dat_max_members', $number);
                $eventMaxMembers = (int)$formValues['dat_max_members'];

                if ($eventMaxMembers > 0 && $eventMaxMembers < $number) {
                    $event->setValue('dat_max_members', $eventMaxMembers);
                }
                // Raumname für Benachrichtigung
                $room = $room->getValue('room_name');
            }
        }

        // save changed roles rights of the category
        if (isset($formValues['adm_event_participation_right'])) {
            $eventParticipationRoles = array_map('intval', $formValues['adm_event_participation_right']);
        } else {
            $eventParticipationRoles = array();
        }

        if ($isSeriesUpdate) {
            $this->updateFutureUnmodifiedEventSeries(
                $event,
                $formValues,
                $recurrenceRule,
                $recurrenceOccurrences,
                $eventTimezone,
                $deadlineOffsetSeconds,
                $recurrenceBeginDateTime,
                $recurrenceEndDateTime,
                $eventParticipationRoles,
                $user,
                $seriesReminderSnapshots
            );

            return $event;
        }

        // write form values into the event object
        foreach ($formValues as $key => $value) {
            if (str_starts_with($key, 'dat_')) {
                $event->setValue($key, $value);
            }
        }

        if ($recurrenceRule !== null) {
            // The saved master event is the first materialized occurrence. Further generated events start after it.
            $event->setValue('dat_recurrence_original_begin', $formValues['dat_begin']);
            $event->setValue('dat_recurrence_status', 'master');
        } elseif ($isExistingRecurringEvent) {
            // Editing a recurring occurrence changes only this event row. The recurrence rule and original begin stay unchanged.
            $event->setValue('dat_recurrence_original_begin', $recurrenceOriginalBegin);
            $event->setValue('dat_recurrence_status', 'modified');
            $event->setValue('dat_recurrence_scope', 'this');
        }

        $gDb->startTransaction();
        if ($event->save()) {
            // Notification an email for new or changed entries to all members of the notification role
            $gDb->registerAfterCommit(static function () use ($event): void {
                $event->sendNotification();
            });

            if (($beginChanged || $reminderDaysChanged) && $eventUUID !== ''
                && $this->isReminderResetRelevant(
                    (string) $event->getValue('dat_begin', 'Y-m-d H:i:s'),
                    (int) $event->getValue('dat_reminder_days')
                )) {
                (new EventReminderRepository($gDb))->resetForEvent((int) $event->getValue('dat_id'));
            }
        }

        $this->saveEventParticipation($event, $formValues, $eventParticipationRoles, $user, $copy, (string)$originalEventUuid);
        $reservationService = new ReservationService($gDb);
        $reservationService->syncEventReservations((int) $event->getValue('dat_id'), $reservationItemIds, $startDateTime, $roomCheckEndDateTime);

        if ($recurrenceRule !== null) {
            $generatedUntil = null;
            if (count($recurrenceOccurrences) > 0) {
                $generatedUntil = $recurrenceOccurrences[array_key_last($recurrenceOccurrences)]->getBegin();
            }

            $recurrenceRepository = new EventRecurrenceRepository($gDb);
            $recurrence = $recurrenceRepository->save((int)$event->getValue('dat_id'), $recurrenceRule, $eventTimezone, $generatedUntil);
            $recurrenceId = (int)$recurrence->getValue('evr_id');

            $event->setValue('dat_evr_id', $recurrenceId);
            $event->save();

            foreach ($recurrenceOccurrences as $occurrence) {
                if ($occurrence->getBegin()->format('Y-m-d H:i:s') === $recurrenceBeginDateTime->format('Y-m-d H:i:s')) {
                    continue;
                }

                $generatedEvent = new Event($gDb);
                $this->setGeneratedEventValues($generatedEvent, $formValues, $occurrence, $recurrenceId, $deadlineOffsetSeconds);
                $generatedEvent->save();

                $this->saveEventParticipation($generatedEvent, $formValues, $eventParticipationRoles, $user);
                $reservationService->syncEventReservations(
                    (int) $generatedEvent->getValue('dat_id'),
                    $reservationItemIds,
                    $occurrence->getBegin(),
                    $occurrence->getEnd(),
                );
            }
        }

        $gDb->endTransaction();

        return $event;
    }

    /**
     * Create a recurrence rule from the event form values.
     * @param array<string,mixed> $formValues
     * @throws Exception
     */
    private function createEventRecurrenceRuleFromFormValues(array $formValues, DateTime $startDateTime): ?EventRecurrenceRule
    {
        $frequency = (string)($formValues['event_recurrence_frequency'] ?? 'none');

        if ($frequency === '' || $frequency === 'none') {
            return null;
        }

        if (!in_array($frequency, array(
            EventRecurrenceRule::FREQUENCY_DAILY,
            EventRecurrenceRule::FREQUENCY_WEEKLY,
            EventRecurrenceRule::FREQUENCY_MONTHLY,
            EventRecurrenceRule::FREQUENCY_YEARLY
        ), true)) {
            throw new Exception('SYS_FIELD_INVALID_INPUT', array('SYS_REPEAT'));
        }

        $interval = (int)($formValues['event_recurrence_interval'] ?? 1);
        if ($interval < 1) {
            throw new Exception('SYS_FIELD_INVALID_INPUT', array('SYS_INTERVAL'));
        }

        $byDay = array();
        if ($frequency === EventRecurrenceRule::FREQUENCY_WEEKLY) {
            $byDay = $formValues['event_recurrence_weekdays'] ?? array();
            if (!is_array($byDay)) {
                $byDay = array($byDay);
            }
            $byDay = array_values(array_filter($byDay));

            if (count($byDay) === 0) {
                throw new Exception('SYS_FIELD_EMPTY', array('SYS_WEEKDAY'));
            }
        }

        $endType = (string)($formValues['event_recurrence_end_type'] ?? EventRecurrenceRule::END_TYPE_NEVER);
        if (!in_array($endType, array(
            EventRecurrenceRule::END_TYPE_NEVER,
            EventRecurrenceRule::END_TYPE_COUNT,
            EventRecurrenceRule::END_TYPE_UNTIL
        ), true)) {
            throw new Exception('SYS_FIELD_INVALID_INPUT', array('SYS_ENDS'));
        }

        $until = null;
        $count = null;

        if ($endType === EventRecurrenceRule::END_TYPE_COUNT) {
            $count = (int)($formValues['event_recurrence_count'] ?? 0);
            if ($count < 1) {
                throw new Exception('SYS_FIELD_INVALID_INPUT', array('SYS_NUMBER_OF_OCCURRENCES'));
            }
            if ($count > EventOccurrenceGenerator::MAX_NEVER_OCCURRENCES) {
                throw new Exception('SYS_RECURRENCE_TOO_MANY_OCCURRENCES', array(EventOccurrenceGenerator::MAX_NEVER_OCCURRENCES));
            }
        } elseif ($endType === EventRecurrenceRule::END_TYPE_UNTIL) {
            $untilDate = (string)($formValues['event_recurrence_until'] ?? '');
            $until = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $untilDate . ' 23:59:59');
            if (!$until) {
                throw new Exception('SYS_DATE_INVALID', array('SYS_END_DATE', 'YYYY-MM-DD'));
            }

            if ($until < DateTimeImmutable::createFromMutable($startDateTime)->setTime(0, 0)) {
                throw new Exception('SYS_DATE_END_BEFORE_BEGIN');
            }
        }

        try {
            return new EventRecurrenceRule($frequency, $interval, $byDay, null, null, $endType, $until, $count);
        } catch (InvalidArgumentException $exception) {
            throw new Exception('SYS_FIELD_INVALID_INPUT', array('SYS_REPEAT'));
        }
    }

    /**
     * Find room reservations that overlap with the given event period.
     * @return array<int,array<string,mixed>>
     */
    private function findEventRoomConflicts(
        DateTimeInterface $begin,
        DateTimeInterface $end,
        int $roomId,
        string $ignoredEventUuid = '',
        ?int $ignoredRecurrenceId = null
    ): array
    {
        global $gDb;

        if ($roomId <= 0) {
            return array();
        }

        $sql = 'SELECT dat_begin, dat_end, dat_headline
                  FROM ' . TBL_EVENTS . '
                 WHERE dat_begin  <= ?
                   AND dat_end    >= ?
                   AND dat_room_id = ?
                   AND dat_uuid    <> ?
                   AND (dat_recurrence_status IS NULL OR dat_recurrence_status <> ?)';
        $queryParams = array(
            $end->format('Y-m-d H:i:s'),
            $begin->format('Y-m-d H:i:s'),
            $roomId,
            $ignoredEventUuid,
            'cancelled'
        );

        if ($ignoredRecurrenceId !== null) {
            $sql .= ' AND (dat_evr_id IS NULL
                        OR dat_evr_id <> ?
                        OR dat_recurrence_status IS NULL
                        OR dat_recurrence_status NOT IN (?, ?))';
            $queryParams[] = $ignoredRecurrenceId;
            $queryParams[] = 'master';
            $queryParams[] = 'generated';
        }

        $eventsStatement = $gDb->queryPrepared($sql, $queryParams);

        return $eventsStatement->fetchAll();
    }

    /**
     * Check if a room is already reserved for the given event period.
     * @throws Exception
     */
    private function checkEventRoomAvailable(DateTimeInterface $begin, DateTimeInterface $end, int $roomId, string $ignoredEventUuid = '', ?int $ignoredRecurrenceId = null): void
    {
        if (count($this->findEventRoomConflicts($begin, $end, $roomId, $ignoredEventUuid, $ignoredRecurrenceId)) > 0) {
            throw new Exception('SYS_ROOM_RESERVED');
        }
    }

    /**
     * Check a complete recurrence before materializing it. Own recurrence instances can be ignored for future updates.
     * @param array<int,EventOccurrence> $occurrences
     * @throws Exception
     */
    private function checkEventRoomOccurrencesAvailable(array $occurrences, int $roomId, string $ignoredEventUuid = '', ?int $ignoredRecurrenceId = null): void
    {
        if ($roomId <= 0) {
            return;
        }

        $conflictPeriods = array();

        foreach ($occurrences as $occurrence) {
            if (count($this->findEventRoomConflicts($occurrence->getBegin(), $occurrence->getEnd(), $roomId, $ignoredEventUuid, $ignoredRecurrenceId)) > 0) {
                $conflictPeriods[] = $this->formatEventRoomConflictPeriod($occurrence->getBegin(), $occurrence->getEnd());
            }
        }

        $occurrenceCount = count($occurrences);
        for ($i = 0; $i < $occurrenceCount; ++$i) {
            for ($j = $i + 1; $j < $occurrenceCount; ++$j) {
                if ($occurrences[$i]->getBegin() <= $occurrences[$j]->getEnd()
                    && $occurrences[$i]->getEnd() >= $occurrences[$j]->getBegin()) {
                    $conflictPeriods[] = $this->formatEventRoomConflictPeriod($occurrences[$j]->getBegin(), $occurrences[$j]->getEnd());
                }
            }
        }

        $conflictPeriods = array_values(array_unique($conflictPeriods));

        if (count($conflictPeriods) > 0) {
            $shownConflictPeriods = array_slice($conflictPeriods, 0, 10);
            if (count($conflictPeriods) > count($shownConflictPeriods)) {
                $shownConflictPeriods[] = '...';
            }

            throw new Exception('SYS_RECURRENCE_ROOM_RESERVED', array(implode(', ', $shownConflictPeriods)));
        }
    }

    /** @return array<int,int> Item IDs of reservations that still belong to an event. */
    private function getOpenEventReservationItemIds(int $eventId): array
    {
        $itemIds = [];
        $statement = $this->database->queryPrepared(
            'SELECT ivr_ini_id FROM ' . TBL_INVENTORY_RESERVATIONS . '
              WHERE ivr_dat_id = ? AND ivr_status IN (?, ?, ?)',
            [$eventId, Reservation::STATUS_REQUESTED, Reservation::STATUS_APPROVED, Reservation::STATUS_BORROWED],
        );
        while ($reservation = $statement->fetch()) {
            $itemIds[] = (int) $reservation['ivr_ini_id'];
        }

        return $itemIds;
    }

    /**
     * Format one occurrence for recurrence room conflict messages.
     */
    private function formatEventRoomConflictPeriod(DateTimeInterface $begin, DateTimeInterface $end): string
    {
        global $gSettingsManager;

        $dateTimeFormat = $gSettingsManager->getString('system_date') . ' ' . $gSettingsManager->getString('system_time');

        return $begin->format($dateTimeFormat) . ' - ' . $end->format($dateTimeFormat);
    }

    /**
     * Save participation rights and optionally the dedicated event role.
     * @param array<string,mixed> $formValues
     * @param array<int,int> $eventParticipationRoles
     * @throws Exception
     */
    private function saveEventParticipation(
        Event $event,
        array $formValues,
        array $eventParticipationRoles,
        User $user,
        bool $copyParticipationRole = false,
        string $originalEventUuid = ''
    ): void {
        global $gCurrentOrgId, $gCurrentUser, $gDb;

        $rightEventParticipation = new RolesRights($gDb, 'event_participation', (int)$event->getValue('dat_id'));
        $rightEventParticipation->saveRoles($eventParticipationRoles);

        if ($formValues['event_participation_possible'] == 1) {
            if ($event->getValue('dat_rol_id') > 0) {
                // if event exists, and you could register to this event then we must check
                // if the data of the role must be changed
                $role = new Role($gDb, (int)$event->getValue('dat_rol_id'));

                $role->setValue('rol_name', $event->getDateTimePeriod(false, 'none') . ' ' . $event->getValue('dat_headline'));
                $role->setValue('rol_description', substr($event->getValue('dat_description'), 0, 3999));
                // role members are allowed to view lists
                $role->setValue('rol_view_memberships', ($formValues['event_right_list_view']) ? Role::VIEW_ROLE_MEMBERS : Role::VIEW_LEADERS);
                // role members are allowed to send mail to this role
                $role->setValue('rol_mail_this_role', ($formValues['event_right_send_mail']) ? Role::VIEW_ROLE_MEMBERS : Role::VIEW_NOBODY);

                $role->save();
            } else {
                // create role for participation
                if ($copyParticipationRole && $originalEventUuid !== '') {
                    // copy original role with their settings
                    $sql = 'SELECT dat_rol_id
                              FROM ' . TBL_EVENTS . '
                             WHERE dat_uuid = ?';
                    $pdoStatement = $gDb->queryPrepared($sql, array($originalEventUuid));

                    $role = new Role($gDb, (int)$pdoStatement->fetchColumn());
                    $role->setNewRecord();
                } else {
                    // Read category for event participation
                    $sql = 'SELECT cat_id
                              FROM ' . TBL_CATEGORIES . '
                             WHERE cat_name_intern = \'EVENTS\'
                               AND cat_org_id = ?';
                    $pdoStatement = $gDb->queryPrepared($sql, array($gCurrentOrgId));
                    if (!$row = $pdoStatement->fetch()) {
                        throw new Exception('No category found for event participation!');
                    }
                    $role = new Role($gDb);
                    $role->setType(Role::ROLE_EVENT);

                    // these are the default settings for an event role
                    $role->setValue('rol_cat_id', (int)$row['cat_id']);
                    // role members are allowed to view lists
                    $role->setValue('rol_view_memberships', ($formValues['event_right_list_view']) ? Role::VIEW_ROLE_MEMBERS : Role::VIEW_LEADERS);
                    // role members are allowed to send mail to this role
                    $role->setValue('rol_mail_this_role', ($formValues['event_right_send_mail']) ? Role::VIEW_ROLE_MEMBERS : Role::VIEW_NOBODY);
                    $role->setValue('rol_leader_rights', Role::ROLE_LEADER_MEMBERS_ASSIGN);    // leaders are allowed to add or remove participants
                }

                $role->setValue('rol_name', $event->getDateTimePeriod(false, 'none') . ' ' . $event->getValue('dat_headline', 'database'));
                $role->setValue('rol_description', substr($event->getValue('dat_description', 'database'), 0, 3999));

                $role->save();

                // match dat_rol_id (reference between event and role)
                $event->setValue('dat_rol_id', (int)$role->getValue('rol_id'));
                $event->save();
            }

            // check if flag is set that current user wants to participate as leader to the event
            if (isset($formValues['event_current_user_assigned']) && $formValues['event_current_user_assigned'] == 1
                && !$gCurrentUser->isLeaderOfRole((int)$event->getValue('dat_rol_id'))) {
                // user wants to participate -> add him to event and set approval state to 2 ( user attend )
                $role->startMembership($user->getValue('usr_id'), true);
            } elseif (!isset($formValues['event_current_user_assigned'])
                && $gCurrentUser->isMemberOfRole((int)$event->getValue('dat_rol_id'))) {
                // user doesn't want to participate as leader -> remove his participation as leader from the event,
                // don't remove the participation itself!
                $member = new Membership($gDb);
                $member->readDataByRoleAndUser((int)$role->getValue('rol_id'), (int)$user->getValue('usr_id'));
                $member->setValue('mem_leader', 0);
                $member->save();
            }
        } else {
            if ($event->getValue('dat_rol_id') > 0) {
                // event participation was deselected -> delete flag in event and then delete role
                $role = new Role($gDb, (int)$event->getValue('dat_rol_id'));
                $event->setValue('dat_rol_id', '');
                $event->save();
                $role->delete();
            }
        }
    }

    /**
     * Fill a generated event from the submitted master event values.
     * @param array<string,mixed> $formValues
     * @throws Exception
     */
    private function setGeneratedEventValues(Event $event, array $formValues, EventOccurrence $occurrence, int $recurrenceId, ?int $deadlineOffsetSeconds): void
    {
        foreach ($formValues as $key => $value) {
            if (str_starts_with($key, 'dat_') && !in_array($key, array('dat_id', 'dat_uuid', 'dat_begin', 'dat_end', 'dat_deadline', 'dat_rol_id'), true)) {
                $event->setValue($key, $value);
            }
        }

        $event->setValue('dat_begin', $occurrence->getBegin()->format('Y-m-d H:i'));
        $event->setValue('dat_end', $occurrence->getEnd()->format('Y-m-d H:i'));
        $event->setValue('dat_deadline', $deadlineOffsetSeconds === null ? null : $occurrence->getBegin()->modify('-' . $deadlineOffsetSeconds . ' seconds')->format('Y-m-d H:i'));
        $event->setValue('dat_evr_id', $recurrenceId);
        $event->setValue('dat_recurrence_original_begin', $occurrence->getBegin()->format('Y-m-d H:i:s'));
        $event->setValue('dat_recurrence_status', 'generated');
    }

    /**
     * Fill the master event from the submitted series values.
     * @param array<string,mixed> $formValues
     * @throws Exception
     */
    private function setMasterEventValues(Event $event, array $formValues, DateTimeInterface $begin, DateTimeInterface $end, int $recurrenceId): void
    {
        foreach ($formValues as $key => $value) {
            if (str_starts_with($key, 'dat_') && !in_array($key, array('dat_id', 'dat_uuid', 'dat_begin', 'dat_end', 'dat_rol_id'), true)) {
                $event->setValue($key, $value);
            }
        }

        $event->setValue('dat_begin', $begin->format('Y-m-d H:i'));
        $event->setValue('dat_end', $end->format('Y-m-d H:i'));
        $event->setValue('dat_evr_id', $recurrenceId);
        $event->setValue('dat_recurrence_original_begin', $begin->format('Y-m-d H:i:s'));
        $event->setValue('dat_recurrence_status', 'master');
        $event->setValue('dat_recurrence_scope', 'series');
    }

    /**
     * Read future manually handled occurrences of a recurrence.
     * @return array<string,string>
     * @throws Exception
     */
    private function getFutureManualRecurrenceStatuses(int $recurrenceId, string $seriesUpdateFrom): array
    {
        global $gDb;

        $manualStatuses = array();
        $sql = 'SELECT dat_recurrence_original_begin, dat_recurrence_status
                  FROM ' . TBL_EVENTS . '
                 WHERE dat_evr_id = ?
                   AND dat_begin >= ?
                   AND dat_recurrence_status IN (?, ?)';
        $eventStatement = $gDb->queryPrepared($sql, array($recurrenceId, $seriesUpdateFrom, 'modified', 'cancelled'));

        while ($row = $eventStatement->fetch()) {
            $manualStatuses[substr((string) $row['dat_recurrence_original_begin'], 0, 10)] = (string) $row['dat_recurrence_status'];
        }

        return $manualStatuses;
    }

    /**
     * Load a generated future occurrence that may be updated by a series edit.
     * @throws Exception
     */
    private function readFutureGeneratedOccurrence(int $recurrenceId, string $originalBegin, string $seriesUpdateFrom): ?Event
    {
        global $gDb;

        $sql = 'SELECT dat_id
                 FROM ' . TBL_EVENTS . '
                 WHERE dat_evr_id = ?
                   -- The scheduled time may change for the complete series. A generated
                   -- occurrence is still the same occurrence as long as its original day stays
                   -- the same, so retain its participants and item reservations.
                   AND DATE(dat_recurrence_original_begin) = DATE(?)
                   AND dat_begin >= ?
                   AND dat_recurrence_status = ?';
        $eventStatement = $gDb->queryPrepared($sql, array($recurrenceId, $originalBegin, $seriesUpdateFrom, 'generated'));
        $eventId = (int)$eventStatement->fetchColumn();

        if ($eventId === 0) {
            return null;
        }

        return new Event($gDb, $eventId);
    }

    /**
     * Update a complete recurrence with the submitted master data.
     * Future modified and cancelled instances are preserved and stale generated instances are cancelled.
     * @param Event $editedEvent Recurring event whose series should be updated.
     * @param array<string,mixed> $formValues Validated event form values.
     * @param EventRecurrenceRule $recurrenceRule Rule of the updated series.
     * @param array<int,EventOccurrence> $occurrences New occurrences of the series.
     * @param string $eventTimezone Timezone of the event.
     * @param int|null $deadlineOffsetSeconds Offset of the registration deadline from each occurrence.
     * @param DateTimeImmutable $recurrenceBeginDateTime New begin of the series.
     * @param DateTimeImmutable $recurrenceEndDateTime New end of the series.
     * @param array<int,int> $eventParticipationRoles Roles allowed to participate.
     * @param User $user User performing the update.
     * @param array<int,array{dat_begin:string,dat_reminder_days:int}> $seriesReminderSnapshots Reminder state before the update.
     * @throws Exception
     */
    private function updateFutureUnmodifiedEventSeries(
        Event $editedEvent,
        array $formValues,
        EventRecurrenceRule $recurrenceRule,
        array $occurrences,
        string $eventTimezone,
        ?int $deadlineOffsetSeconds,
        DateTimeImmutable $recurrenceBeginDateTime,
        DateTimeImmutable $recurrenceEndDateTime,
        array $eventParticipationRoles,
        User $user,
        array $seriesReminderSnapshots
    ): void {
        global $gCurrentUserId, $gDb, $gSettingsManager;

        $recurrenceId = $this->getEventRecurrenceId($editedEvent);
        if ($recurrenceId <= 0) {
            throw new Exception('SYS_RECURRENCE_NOT_FOUND');
        }

        $recurrenceRepository = new EventRecurrenceRepository($gDb);
        $recurrence = $recurrenceRepository->readById($recurrenceId);
        if ($recurrence === null) {
            throw new Exception('SYS_RECURRENCE_NOT_FOUND');
        }

        $masterEventId = (int)$recurrence->getValue('evr_dat_id_master');
        if ($masterEventId <= 0) {
            throw new Exception('SYS_RECURRENCE_NOT_FOUND');
        }

        $masterEvent = $masterEventId === (int)$editedEvent->getValue('dat_id') ? $editedEvent : new Event($gDb, $masterEventId);
        if (!$masterEvent->isEditable()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $seriesUpdateFrom = DATE_NOW . ' 00:00:00';
        $manualStatuses = $this->getFutureManualRecurrenceStatuses($recurrenceId, $seriesUpdateFrom);
        $generatedUntil = null;

        $gDb->startTransaction();

        try {
            $seriesPeriodChanged = $masterEvent->getValue('dat_begin', 'database') !== $recurrenceBeginDateTime->format('Y-m-d H:i:s')
                || $masterEvent->getValue('dat_end', 'database') !== $recurrenceEndDateTime->format('Y-m-d H:i:s');
            $reservationService = new ReservationService($gDb);
            // Release obsolete occurrences before checking the new periods: a moved series may
            // otherwise conflict with its own previous reservations. Keep borrowed items intact.
            $generatedDays = [];
            $seriesUpdateBegin = new DateTimeImmutable($seriesUpdateFrom);
            foreach ($occurrences as $occurrence) {
                if ($occurrence->getBegin() >= $seriesUpdateBegin
                    && $occurrence->getBegin() != $recurrenceBeginDateTime) {
                    $generatedDays[] = $occurrence->getBegin()->format('Y-m-d');
                }
            }
            $staleParams = [$recurrenceId, $seriesUpdateFrom, 'generated'];
            $staleCondition = '';
            if ($generatedDays !== []) {
                $staleCondition = ' AND DATE(dat_recurrence_original_begin) NOT IN (' . Database::getQmForValues($generatedDays) . ')';
                $staleParams = array_merge($staleParams, $generatedDays);
            }
            $staleEvents = $gDb->queryPrepared(
                'SELECT dat_id, dat_begin, dat_end FROM ' . TBL_EVENTS . '
                 WHERE dat_evr_id = ? AND dat_begin >= ? AND dat_recurrence_status = ?' . $staleCondition,
                $staleParams,
            )->fetchAll();
            foreach ($staleEvents as $staleEvent) {
                $reservationService->syncEventReservations(
                    (int) $staleEvent['dat_id'],
                    [],
                    new DateTimeImmutable($staleEvent['dat_begin']),
                    new DateTimeImmutable($staleEvent['dat_end']),
                );
                $gDb->queryPrepared(
                    'UPDATE ' . TBL_EVENTS . '
                     SET dat_recurrence_status = ?, dat_recurrence_scope = ?, dat_usr_id_change = ?, dat_timestamp_change = ?
                     WHERE dat_id = ?',
                    ['cancelled', 'series', $gCurrentUserId, DATETIME_NOW, $staleEvent['dat_id']],
                );
            }

            $this->setMasterEventValues($masterEvent, $formValues, $recurrenceBeginDateTime, $recurrenceEndDateTime, $recurrenceId);
            if ($masterEvent->save()) {
                $gDb->registerAfterCommit(static function () use ($masterEvent): void {
                    $masterEvent->sendNotification();
                });
            }
            $this->saveEventParticipation($masterEvent, $formValues, $eventParticipationRoles, $user);
            $reservationItemIds = $formValues['event_inventory_items'] ?? [];
            if (!is_array($reservationItemIds)) {
                $reservationItemIds = [$reservationItemIds];
            }
            $reservationItemIds = array_filter($reservationItemIds, static fn($itemId): bool => (int) $itemId > 0);
            $hasReservationItemSelection = array_key_exists('event_inventory_items', $formValues);
            if (!$hasReservationItemSelection) {
                $reservationItemIds = $this->getOpenEventReservationItemIds((int) $masterEvent->getValue('dat_id'));
            }
            $reservationService->syncEventReservations(
                (int) $masterEvent->getValue('dat_id'),
                $reservationItemIds,
                $recurrenceBeginDateTime,
                $recurrenceEndDateTime,
            );

            foreach ($occurrences as $occurrence) {
                $originalBegin = $occurrence->getBegin()->format('Y-m-d H:i:s');
                $generatedUntil = $occurrence->getBegin();

                if ($originalBegin === $recurrenceBeginDateTime->format('Y-m-d H:i:s')) {
                    continue;
                }

                if ($originalBegin < $seriesUpdateFrom) {
                    continue;
                }

                if (isset($manualStatuses[substr($originalBegin, 0, 10)])) {
                    continue;
                }

                $generatedEvent = $this->readFutureGeneratedOccurrence($recurrenceId, $originalBegin, $seriesUpdateFrom);
                if ($generatedEvent === null) {
                    $generatedEvent = new Event($gDb);
                }

                $this->setGeneratedEventValues($generatedEvent, $formValues, $occurrence, $recurrenceId, $deadlineOffsetSeconds);
                $generatedEvent->setValue('dat_recurrence_scope', 'series');
                $generatedEvent->save();

                $this->saveEventParticipation($generatedEvent, $formValues, $eventParticipationRoles, $user);
                $occurrenceReservationItemIds = $reservationItemIds;
                if (!$hasReservationItemSelection) {
                    $occurrenceReservationItemIds = $this->getOpenEventReservationItemIds((int) $generatedEvent->getValue('dat_id'));
                }
                $reservationService->syncEventReservations(
                    (int) $generatedEvent->getValue('dat_id'),
                    $occurrenceReservationItemIds,
                    $occurrence->getBegin(),
                    $occurrence->getEnd(),
                    $seriesPeriodChanged || $staleEvents !== [],
                );
            }

            $recurrenceRepository->update($recurrenceId, $recurrenceRule, $eventTimezone, $generatedUntil);

            // Reset reminder state in the same transaction as the series update. If anything fails,
            // the whole series edit and all reminder resets are rolled back together.
            $this->resetMovedSeriesReminders($recurrenceId, $seriesReminderSnapshots);

            $gDb->endTransaction();
        } catch (\Throwable $exception) {
            $gDb->rollback();
            throw $exception;
        }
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
        global $gDb;

        $recurrenceId = (int)$event->getValue('dat_evr_id');
        if ($recurrenceId > 0) {
            return $recurrenceId;
        }

        $recurrenceRepository = new EventRecurrenceRepository($gDb);
        $recurrence = $recurrenceRepository->readByMasterEventId((int)$event->getValue('dat_id'));

        return $recurrence === null ? 0 : (int)$recurrence->getValue('evr_id');
    }

    /**
     * Cancel all future visible occurrences of a recurrence.
     * @throws Exception
     */
    private function cancelFutureUnmodifiedEventSeries(Event $event): void
    {
        global $gCurrentUserId, $gDb;

        $recurrenceId = $this->getEventRecurrenceId($event);
        if ($recurrenceId <= 0) {
            throw new Exception('SYS_RECURRENCE_NOT_FOUND');
        }

        $recurrence = new \Admidio\Events\Entity\EventRecurrence($gDb, $recurrenceId);
        $masterEventId = (int)$recurrence->getValue('evr_dat_id_master');
        if ($masterEventId > 0 && $masterEventId !== (int)$event->getValue('dat_id')) {
            $masterEvent = new Event($gDb, $masterEventId);
            if (!$masterEvent->isEditable()) {
                throw new Exception('SYS_NO_RIGHTS');
            }
        }

        $seriesCancelFrom = DATE_NOW . ' 00:00:00';

        $gDb->startTransaction();

        $sql = 'UPDATE ' . TBL_EVENTS . '
                   SET dat_recurrence_status = ?
                     , dat_recurrence_scope  = ?
                     , dat_usr_id_change     = ?
                     , dat_timestamp_change  = ?
                 WHERE (dat_evr_id = ? OR dat_id = ?)
                   AND dat_begin >= ?
                   AND dat_recurrence_status IN (?, ?, ?)';
        $gDb->queryPrepared($sql, array(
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

        $gDb->endTransaction();
    }

    /**
     * Remember which events of a series already have a reminder timestamp.
     *
     * @param int $recurrenceId Recurrence id.
     * @return array<int,array{dat_begin:string,dat_reminder_days:int}>
     * @throws Exception
     */
    private function getSeriesReminderSnapshots(int $recurrenceId): array
    {
        $rows = $this->database->queryPrepared(
            'SELECT dat_id, dat_begin, dat_reminder_days
               FROM ' . TBL_EVENTS . '
              WHERE dat_evr_id = ?
                AND dat_reminder_sent IS NOT NULL',
            array($recurrenceId)
        )->fetchAll();

        $snapshots = array();
        foreach ($rows as $row) {
            $snapshots[(int) $row['dat_id']] = array(
                'dat_begin' => (string) $row['dat_begin'],
                'dat_reminder_days' => (int) $row['dat_reminder_days']
            );
        }

        return $snapshots;
    }

    /**
     * Reset reminder state only for series occurrences whose start or reminder days changed.
     *
     * @param int $recurrenceId Recurrence id.
     * @param array<int,array{dat_begin:string,dat_reminder_days:int}> $snapshots State before the update.
     * @throws Exception
     */
    protected function resetMovedSeriesReminders(int $recurrenceId, array $snapshots): void
    {
        if (count($snapshots) === 0) {
            return;
        }

        $rows = $this->database->queryPrepared(
            'SELECT dat_id, dat_begin, dat_reminder_days
               FROM ' . TBL_EVENTS . '
              WHERE dat_evr_id = ?',
            array($recurrenceId)
        )->fetchAll();

        $repository = new EventReminderRepository($this->database);
        foreach ($rows as $row) {
            $eventId = (int) $row['dat_id'];
            if (!isset($snapshots[$eventId])) {
                continue;
            }

            $old = $snapshots[$eventId];
            $newBegin = (string) $row['dat_begin'];
            $newDays = (int) $row['dat_reminder_days'];
            $beginChanged = (new DateTimeImmutable($old['dat_begin']))->format('Y-m-d H:i')
                !== (new DateTimeImmutable($newBegin))->format('Y-m-d H:i');
            $daysChanged = $old['dat_reminder_days'] !== $newDays;

            if (($beginChanged || $daysChanged) && $this->isReminderResetRelevant($newBegin, $newDays)) {
                $repository->resetForEvent($eventId);
            }
        }
    }

    /**
     * Whether a changed start or reminder period can still produce a reminder.
     *
     * A change that would place the reminder day in the past must not trigger a second mail.
     *
     * @param string $begin Event start.
     * @param int $reminderDays New reminder days.
     * @return bool
     */
    private function isReminderResetRelevant(string $begin, int $reminderDays): bool
    {
        if ($reminderDays <= 0) {
            // Disabling the reminder should not leave an old timestamp behind.
            return true;
        }

        $reminderDate = (new DateTimeImmutable($begin))
            ->modify('-' . $reminderDays . ' days')
            ->format('Y-m-d');

        return $reminderDate >= DATE_NOW;
    }
}
