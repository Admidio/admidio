<?php
namespace Admidio\Events\Service;

use Admidio\Events\Entity\Event;
use Admidio\Events\Entity\EventRecurrence;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use DateInvalidTimeZoneException;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Eluceo\iCal\Domain\Entity\Calendar;
use Eluceo\iCal\Domain\Entity\Event as ICalEvent;
use Eluceo\iCal\Domain\Entity\TimeZone as ICalTimeZone;
use Eluceo\iCal\Domain\ValueObject\Date;
use Eluceo\iCal\Domain\ValueObject\DateTime as ICalDateTime;
use Eluceo\iCal\Domain\ValueObject\Location;
use Eluceo\iCal\Domain\ValueObject\MultiDay;
use Eluceo\iCal\Domain\ValueObject\SingleDay;
use Eluceo\iCal\Domain\ValueObject\TimeSpan;
use Eluceo\iCal\Domain\ValueObject\Timestamp;
use Eluceo\iCal\Domain\ValueObject\UniqueIdentifier;
use Eluceo\iCal\Presentation\Component;
use Eluceo\iCal\Presentation\Factory\CalendarFactory;

/**
 * Creates an iCalendar document from event database records.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
final class EventICalExportService
{
    /**
     * @param string $timezone Name of the time zone in which all event dates are stored, normally
     *     the $gTimezone setting.
     */
    public function __construct(
        private readonly Database $database,
        private readonly string $timezone
    ) {
    }

    /**
     * @param array<int,array<string,mixed>> $eventRecords
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws Exception
     */
    public function createCalendar(array $eventRecords): Component
    {
        $iCalEvents = array();
        $iCalEventUids = array();
        $iCalEventRecurrenceProperties = array();
        $exportedRecurrenceIds = array();
        $iCalMinDateTime = '';
        $iCalMaxDateTime = '';
        $timeZone = new DateTimeZone($this->timezone);
        $recurrences = $this->readRecurrences($eventRecords);
        $cancelledRecurrenceOriginalBegins = $this->readCancelledRecurrenceOriginalBegins(
            array_keys($recurrences),
            $timeZone
        );

        foreach ($eventRecords as $eventRecord) {
            $recurrenceId = (int)($eventRecord['dat_evr_id'] ?? 0);
            $recurrenceStatus = (string)($eventRecord['dat_recurrence_status'] ?? '');

            if ($recurrenceId > 0 && isset($recurrences[$recurrenceId]) && !isset($exportedRecurrenceIds[$recurrenceId])) {
                $masterRecord = $recurrences[$recurrenceId]['masterRecord'];
                $masterUid = (string)$masterRecord['dat_uuid'];
                $masterEvent = $this->createEvent($masterRecord, $masterUid, $timeZone);
                $iCalEventKey = $masterUid . '|';

                if ($masterUid !== '' && !isset($iCalEventUids[$iCalEventKey])) {
                    $iCalEventUids[$iCalEventKey] = true;
                    $this->updateDateRange($masterRecord, $iCalMinDateTime, $iCalMaxDateTime);
                    $iCalEventRecurrenceProperties[spl_object_hash($masterEvent)] = array(
                        'rrule' => $recurrences[$recurrenceId]['rrule'],
                        'exdates' => $cancelledRecurrenceOriginalBegins[$recurrenceId] ?? array()
                    );
                    $iCalEvents[] = $masterEvent;
                }

                $exportedRecurrenceIds[$recurrenceId] = true;
            }

            if ($recurrenceId > 0 && $recurrenceStatus === 'generated') {
                // Generated instances are not exported as own events, but their dates must extend
                // the time zone range so that the VTIMEZONE definition covers all occurrences of
                // the recurrence rule.
                $this->updateDateRange($eventRecord, $iCalMinDateTime, $iCalMaxDateTime);
                continue;
            }

            $iCalUid = (string)$eventRecord['dat_uuid'];
            $recurrenceProperties = array();

            $recurrenceOriginalBegin = (string)($eventRecord['dat_recurrence_original_begin'] ?? '');
            if ($recurrenceId > 0 && $recurrenceStatus === 'modified' && isset($recurrences[$recurrenceId]) && $recurrenceOriginalBegin !== '') {
                $iCalUid = (string)$recurrences[$recurrenceId]['masterRecord']['dat_uuid'];
                $recurrenceProperties['recurrenceId'] = $this->createRecurrenceDateValue(
                    $recurrenceOriginalBegin,
                    (bool)$eventRecord['dat_all_day'],
                    $timeZone
                );
            }

            $iCalEventKey = $iCalUid . '|' . ($recurrenceProperties['recurrenceId']['dateTime'] ?? $recurrenceProperties['recurrenceId']['date'] ?? '');
            if ($iCalUid === '' || isset($iCalEventUids[$iCalEventKey])) {
                continue;
            }
            $iCalEventUids[$iCalEventKey] = true;

            $iCalEvent = $this->createEvent($eventRecord, $iCalUid, $timeZone);
            $this->updateDateRange($eventRecord, $iCalMinDateTime, $iCalMaxDateTime);

            if (count($recurrenceProperties) > 0) {
                $iCalEventRecurrenceProperties[spl_object_hash($iCalEvent)] = $recurrenceProperties;
            }

            $iCalEvents[] = $iCalEvent;
        }

        $calendar = new Calendar($iCalEvents);
        $calendar->setProductIdentifier('-//Admidio//Admidio ' . ADMIDIO_VERSION . '//EN');
        // the VTIMEZONE definition is only necessary for date times that refer to the
        // organization time zone with a TZID parameter; all-day events are exported as date
        // values without a time zone and organizations in UTC export UTC date times with a
        // Z suffix, so neither needs a definition
        if ($timeZone->getName() !== 'UTC' && $this->hasTimedOccurrences($iCalEvents)) {
            $calendar->addTimeZone(ICalTimeZone::createFromPhpDateTimeZone(
                $timeZone,
                new DateTimeImmutable($iCalMinDateTime, $timeZone),
                new DateTimeImmutable($iCalMaxDateTime, $timeZone)
            ));
        }

        $componentFactory = new CalendarFactory(new EventRecurrenceICalEventFactory($iCalEventRecurrenceProperties));
        return $componentFactory->createCalendar($calendar);
    }

    /**
     * Creates an iCalendar event from a database record.
     * @param array<string,mixed> $eventRecord Database record of the event with all dat_* columns.
     * @param string $iCalUid Unique identifier of the event, normally the value of dat_uuid. For
     *     modified instances of a recurrence this is the UUID of the recurrence master event.
     * @param DateTimeZone $timeZone Time zone of the organization. Timed events are anchored to
     *     this time zone and the calendar refers to it with a TZID property parameter, otherwise
     *     the times would be floating and interpreted in the time zone of the calendar user.
     * @return ICalEvent The iCalendar event with summary, description, location, timestamp and
     *     occurrence of the database record.
     * @throws DateMalformedStringException
     */
    private function createEvent(array $eventRecord, string $iCalUid, DateTimeZone $timeZone): ICalEvent
    {
        $event = new Event($this->database);
        $event->setArray($eventRecord);

        $iCalEvent = new ICalEvent(new UniqueIdentifier($iCalUid));
        $iCalEvent->setSummary($eventRecord['dat_headline']);

        // Don't export empty descriptions and locations, otherwise the properties would be
        // exported with an empty value.
        $description = (string)$eventRecord['dat_description'];
        if ($description !== '') {
            $iCalEvent->setDescription($description);
        }

        $location = (string)$eventRecord['dat_location'];
        if ($location !== '') {
            $iCalEvent->setLocation(new Location($location));
        }

        if ((string)$eventRecord['dat_timestamp_change'] === '') {
            $iCalEvent->touch(new Timestamp(new DateTimeImmutable($event->getValue('dat_timestamp_create', 'Y-m-d H:i:s'), $timeZone)));
        } else {
            $iCalEvent->touch(new Timestamp(new DateTimeImmutable($event->getValue('dat_timestamp_change', 'Y-m-d H:i:s'), $timeZone)));
        }

        if ((bool)$eventRecord['dat_all_day']) {
            if ($event->getValue('dat_begin', 'Y-m-d') === $event->getValue('dat_end', 'Y-m-d')) {
                $iCalEvent->setOccurrence(new SingleDay(
                    new Date(new DateTimeImmutable($event->getValue('dat_begin', 'Y-m-d')))
                ));
            } else {
                $iCalEvent->setOccurrence(new MultiDay(
                    new Date(new DateTimeImmutable($event->getValue('dat_begin', 'Y-m-d'))),
                    new Date(new DateTimeImmutable($event->getValue('dat_end', 'Y-m-d')))
                ));
            }
        } else {
            $iCalEvent->setOccurrence(new TimeSpan(
                new ICalDateTime(new DateTimeImmutable($event->getValue('dat_begin', 'Y-m-d H:i:s'), $timeZone), true),
                new ICalDateTime(new DateTimeImmutable($event->getValue('dat_end', 'Y-m-d H:i:s'), $timeZone), true)
            ));
        }

        return $iCalEvent;
    }

    /**
     * @param array<string,mixed> $eventRecord
     */
    private function updateDateRange(array $eventRecord, string &$iCalMinDateTime, string &$iCalMaxDateTime): void
    {
        $eventBegin = (string)$eventRecord['dat_begin'];
        $eventEnd = (string)$eventRecord['dat_end'];

        if ($iCalMinDateTime === '' || $eventBegin < $iCalMinDateTime) {
            $iCalMinDateTime = $eventBegin;
        }

        if ($iCalMaxDateTime === '' || $eventEnd > $iCalMaxDateTime) {
            $iCalMaxDateTime = $eventEnd;
        }
    }

    /**
     * Checks whether the calendar contains events that are exported with date times. Only those
     * events refer to the organization time zone with a TZID parameter, so the calendar needs a
     * VTIMEZONE definition only in this case; all-day events are exported as date values.
     * @param array<int,ICalEvent> $iCalEvents The exported iCalendar events.
     * @return bool Whether at least one event has an occurrence with date times.
     */
    private function hasTimedOccurrences(array $iCalEvents): bool
    {
        foreach ($iCalEvents as $iCalEvent) {
            if ($iCalEvent->getOccurrence() instanceof TimeSpan) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int,array<string,mixed>> $eventRecords
     * @return array<int,array<string,mixed>>
     * @throws Exception
     */
    private function readRecurrences(array $eventRecords): array
    {
        $recurrenceIds = array();
        foreach ($eventRecords as $eventRecord) {
            $recurrenceId = (int)($eventRecord['dat_evr_id'] ?? 0);
            if ($recurrenceId > 0) {
                $recurrenceIds[$recurrenceId] = $recurrenceId;
            }
        }

        if (count($recurrenceIds) === 0) {
            return array();
        }

        $sql = 'SELECT dat.*, evr.*
                  FROM ' . TBL_EVENT_RECURRENCES . ' AS evr
            INNER JOIN ' . TBL_EVENTS . ' AS dat
                    ON dat.dat_id = evr.evr_dat_id_master
                 WHERE evr.evr_id IN (' . Database::getQmForValues($recurrenceIds) . ')';
        $statement = $this->database->queryPrepared($sql, array_values($recurrenceIds));

        $recurrenceRepository = new EventRecurrenceRepository($this->database);
        $recurrences = array();
        while ($row = $statement->fetch()) {
            $recurrence = new EventRecurrence($this->database);
            $recurrence->setArray($row);
            $recurrences[(int)$row['evr_id']] = array(
                'masterRecord' => $row,
                'rrule' => $recurrenceRepository->toRule($recurrence)->toRRule()
            );
        }

        return $recurrences;
    }

    /**
     * Reads the original begin dates of all cancelled instances of the given recurrences. These
     * dates are exported as EXDATE properties of the recurrence master event. Instances without
     * a stored original begin date are skipped.
     * @param array<int,int> $recurrenceIds IDs of the recurrences whose cancelled instances should
     *     be read.
     * @param DateTimeZone $timeZone Time zone of the organization in which the original begin dates
     *     are stored.
     * @return array<int,array<int,array<string,mixed>>> Original begin dates of the cancelled
     *     instances, grouped by recurrence ID and ordered by begin date, so that the EXDATE
     *     properties of the master events are exported in a deterministic sequence.
     * @throws Exception
     */
    private function readCancelledRecurrenceOriginalBegins(array $recurrenceIds, DateTimeZone $timeZone): array
    {
        if (count($recurrenceIds) === 0) {
            return array();
        }

        $sql = 'SELECT dat_evr_id, dat_recurrence_original_begin, dat_all_day
                  FROM ' . TBL_EVENTS . '
                 WHERE dat_evr_id IN (' . Database::getQmForValues($recurrenceIds) . ')
                   AND dat_recurrence_status = ?
                   AND dat_recurrence_original_begin IS NOT NULL
              ORDER BY dat_evr_id, dat_recurrence_original_begin';
        // the column only holds real date times, so an empty value must not be compared in SQL:
        // PostgreSQL rejects an empty string for a timestamp column, while MariaDB would coerce it
        $statement = $this->database->queryPrepared($sql, array_merge(array_values($recurrenceIds), array('cancelled')));

        $cancelledOriginalBegins = array();
        while ($row = $statement->fetch()) {
            if ((string)$row['dat_recurrence_original_begin'] === '') {
                continue;
            }
            $recurrenceId = (int)$row['dat_evr_id'];
            $cancelledOriginalBegins[$recurrenceId][] = $this->createRecurrenceDateValue(
                (string)$row['dat_recurrence_original_begin'],
                (bool)$row['dat_all_day'],
                $timeZone
            );
        }

        return $cancelledOriginalBegins;
    }

    /**
     * Creates the date value structure of a recurrence property like RECURRENCE-ID or EXDATE.
     * @param string $dateTime Date and time of the recurrence instance, stored in the time zone of
     *     the organization, e.g. the value of dat_recurrence_original_begin.
     * @param bool $allDay Whether the recurrence instance is an all-day event. All-day instances
     *     are exported as date values without a time zone reference.
     * @param DateTimeZone $timeZone Time zone of the organization. The returned date time must use
     *     the same TZID as the DTSTART property of the event, otherwise calendar clients could not
     *     match the exception or modification to the recurrence instance.
     * @return array<string,mixed> Array with the keys allDay, timezone, date and dateTime. The key
     *     timezone contains the name of the organization time zone, or an empty string if the
     *     organization uses UTC, in which case dateTime is formatted as UTC date time.
     * @throws DateMalformedStringException
     */
    private function createRecurrenceDateValue(string $dateTime, bool $allDay, DateTimeZone $timeZone): array
    {
        $recurrenceDate = new DateTimeImmutable($dateTime, $timeZone);

        if ($timeZone->getName() === 'UTC') {
            $timezone = '';
            $dateTimeValue = $recurrenceDate->format('Ymd\THis\Z');
        } else {
            $timezone = $timeZone->getName();
            $dateTimeValue = $recurrenceDate->format('Ymd\THis');
        }

        return array(
            'allDay' => $allDay,
            'timezone' => $timezone,
            'date' => $recurrenceDate->format('Ymd'),
            'dateTime' => $dateTimeValue
        );
    }
}
