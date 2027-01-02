<?php
namespace Admidio\Events\Service;

use Admidio\Events\Entity\Event;
use Admidio\Events\Entity\EventRecurrence;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Events\ValueObject\EventRecurrenceRule;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use DateInvalidTimeZoneException;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Eluceo\iCal\Domain\Entity\Calendar;
use Eluceo\iCal\Domain\Entity\Event as ICalEvent;
use Eluceo\iCal\Domain\Entity\TimeZone as ICalTimeZone;
use Eluceo\iCal\Domain\Enum\TimeZoneTransitionType;
use Eluceo\iCal\Domain\ValueObject\Date;
use Eluceo\iCal\Domain\ValueObject\DateTime as ICalDateTime;
use Eluceo\iCal\Domain\ValueObject\Location;
use Eluceo\iCal\Domain\ValueObject\MultiDay;
use Eluceo\iCal\Domain\ValueObject\SingleDay;
use Eluceo\iCal\Domain\ValueObject\TimeSpan;
use Eluceo\iCal\Domain\ValueObject\Timestamp;
use Eluceo\iCal\Domain\ValueObject\TimeZoneTransition;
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
     * End of the probe period for the time zone transitions. Explicit rules of the time zone
     * database exist only until 2087 at the latest; beyond that PHP merely extrapolates the
     * current recurring rule, and a zone without a transition since 1970 has none to
     * extrapolate. The fixed end keeps the classification deterministic and the probe small;
     * the date range of the exported events is not limited by it, because the VTIMEZONE
     * definition is built from the range of the exported events.
     */
    private const TRANSITION_PROBE_END = '2100-01-01';

    /**
     * Identifier of time zones with a numeric offset, e.g. +05:30. Their identifier contains a
     * colon, which the TZID parameter of date time properties cannot carry unquoted, so these
     * organizations are exported in the UTC date time form instead.
     */
    private const NUMERIC_OFFSET_TIME_ZONE = '/^[+-]\d{2}:\d{2}$/';

    private readonly DateTimeZone $timeZone;

    /**
     * Whether the export uses the UTC date time form. This is the case for organizations in UTC
     * and for organizations with a numeric offset time zone like +05:30; all other organizations
     * export date times with a TZID parameter that refers to the VTIMEZONE definition.
     */
    private readonly bool $exportAsUtc;

    /**
     * @param string $timezone Name of the time zone in which all event dates are stored, normally
     *     the $gTimezone setting.
     * @throws DateInvalidTimeZoneException If the time zone name is not a valid time zone
     *     identifier.
     */
    public function __construct(
        private readonly Database $database,
        string $timezone
    ) {
        $this->timeZone = self::resolveTimeZone($timezone);
        $this->exportAsUtc = $this->timeZone->getName() === 'UTC'
            || preg_match(self::NUMERIC_OFFSET_TIME_ZONE, $this->timeZone->getName()) === 1;
    }

    /**
     * Resolves the time zone of the organization. The resolution asks whether the zone has
     * changed its offset at any time since 1970, the era in which event dates can lie.
     * Identifiers with a constant zero offset like GMT are aliases of UTC: they behave exactly
     * like UTC and are normalized to it, so that the export uses the UTC date time form and
     * needs no VTIMEZONE definition.
     * @param string $timezone Name of the time zone of the organization.
     * @return DateTimeZone The resolved time zone object of the organization.
     * @throws DateInvalidTimeZoneException If the time zone name is not a valid time zone
     *     identifier.
     */
    private static function resolveTimeZone(string $timezone): DateTimeZone
    {
        $timeZone = new DateTimeZone($timezone);
        // the transitions are only read within the probe period: with an unbounded end, PHP
        // extrapolates the recurring rules of the time zone until the end of the timestamp
        // range and tries to allocate gigabytes of memory
        $transitions = $timeZone->getTransitions(
            0,
            (new DateTimeImmutable(self::TRANSITION_PROBE_END))->getTimestamp()
        );

        // zones without transitions within the probe period have a constant offset; a constant
        // zero offset behaves exactly like UTC, while other constant offsets are exported with
        // an observance
        if (($transitions === false || count($transitions) === 1)
            && $timeZone->getOffset(new DateTimeImmutable('@0')) === 0) {
            return new DateTimeZone('UTC');
        }

        return $timeZone;
    }

    /**
     * Create an iCalendar document, expanding only series that stay within the export scope.
     * Export the supplied occurrences of other series as standalone events.
     *
     * @param array<int,array<string,mixed>> $eventRecords Database records of the events to export.
     * @param array<int,int> $visibleCategoryIds Category IDs visible to the owner of the export.
     * @param string $categoryUuid Optional calendar UUID that restricts the export scope.
     * @throws DateMalformedStringException
     * @throws Exception
     */
    public function createCalendar(array $eventRecords, array $visibleCategoryIds = array(), string $categoryUuid = ''): Component
    {
        $iCalEvents = array();
        $iCalEventUids = array();
        $iCalEventRecurrenceProperties = array();
        $exportedRecurrenceIds = array();
        $exportedRecurrences = array();
        $iCalMinDateTime = '';
        $iCalMaxDateTime = '';
        $recurrences = $this->readRecurrences($eventRecords, $visibleCategoryIds, $categoryUuid);
        $cancelledRecurrenceOriginalBegins = $this->readCancelledRecurrenceOriginalBegins(
            array_keys($recurrences),
            $visibleCategoryIds,
            $categoryUuid,
            $iCalMinDateTime,
            $iCalMaxDateTime
        );

        foreach ($eventRecords as $eventRecord) {
            $recurrenceId = (int)($eventRecord['dat_evr_id'] ?? 0);
            $recurrenceStatus = (string)($eventRecord['dat_recurrence_status'] ?? '');
            $hasAuthorizedRecurrence = $recurrenceId > 0 && isset($recurrences[$recurrenceId]);

            if ($hasAuthorizedRecurrence && !isset($exportedRecurrenceIds[$recurrenceId])) {
                $masterRecord = $recurrences[$recurrenceId]['masterRecord'];
                $masterUid = (string)$masterRecord['dat_uuid'];
                $masterEvent = $this->createEvent($masterRecord, $masterUid);
                $iCalEventKey = $masterUid . '|';

                if ($masterUid !== '' && !isset($iCalEventUids[$iCalEventKey])) {
                    $iCalEventUids[$iCalEventKey] = true;
                    $this->updateDateRange($masterRecord, $iCalMinDateTime, $iCalMaxDateTime);
                    $iCalEventRecurrenceProperties[spl_object_hash($masterEvent)] = array(
                        'rrule' => $recurrences[$recurrenceId]['rrule'],
                        'exdates' => $cancelledRecurrenceOriginalBegins[$recurrenceId] ?? array()
                    );
                    $iCalEvents[] = $masterEvent;
                    $exportedRecurrences[spl_object_hash($masterEvent)] = $recurrences[$recurrenceId];
                }

                $exportedRecurrenceIds[$recurrenceId] = true;
            }

            if ($hasAuthorizedRecurrence && $recurrenceStatus === 'generated') {
                // Generated instances are not exported as own events; a calendar client generates
                // their occurrences from the RRULE property of the master event.
                continue;
            }

            $iCalUid = (string)$eventRecord['dat_uuid'];
            $recurrenceProperties = array();

            $recurrenceOriginalBegin = (string)($eventRecord['dat_recurrence_original_begin'] ?? '');
            if ($hasAuthorizedRecurrence && $recurrenceStatus === 'modified' && $recurrenceOriginalBegin !== '') {
                $iCalUid = (string)$recurrences[$recurrenceId]['masterRecord']['dat_uuid'];
                $recurrenceProperties['recurrenceId'] = $this->createRecurrenceDateValue(
                    $recurrenceOriginalBegin,
                    (bool)$eventRecord['dat_all_day']
                );
                // the RECURRENCE-ID refers to the organization time zone, so the time zone range
                // must cover the original begin even if it lies outside the exported events
                $this->extendDateRange(
                    $recurrenceOriginalBegin,
                    $recurrenceOriginalBegin,
                    $iCalMinDateTime,
                    $iCalMaxDateTime
                );
            }

            $iCalEventKey = $iCalUid . '|' . ($recurrenceProperties['recurrenceId']['dateTime'] ?? $recurrenceProperties['recurrenceId']['date'] ?? '');
            if ($iCalUid === '' || isset($iCalEventUids[$iCalEventKey])) {
                continue;
            }
            $iCalEventUids[$iCalEventKey] = true;

            $iCalEvent = $this->createEvent($eventRecord, $iCalUid);
            $this->updateDateRange($eventRecord, $iCalMinDateTime, $iCalMaxDateTime);

            if (count($recurrenceProperties) > 0) {
                $iCalEventRecurrenceProperties[spl_object_hash($iCalEvent)] = $recurrenceProperties;
            }

            $iCalEvents[] = $iCalEvent;
        }

        // the VTIMEZONE definition must cover every date time that the calendar references with
        // the organization time zone; recurrences generate occurrences beyond the exported event
        // records, so the date range is also extended with the occurrences of the exported rules
        $untilBounds = $this->updateDateRangeWithRecurrenceOccurrences($exportedRecurrences, $iCalMinDateTime, $iCalMaxDateTime);
        foreach ($untilBounds as $masterEventHash => $until) {
            $iCalEventRecurrenceProperties[$masterEventHash]['rrule'] = $this->buildExportRRule(
                $exportedRecurrences[$masterEventHash]['rule'],
                $until
            );
        }

        $calendar = new Calendar($iCalEvents);
        $calendar->setProductIdentifier('-//Admidio//Admidio ' . ADMIDIO_VERSION . '//EN');
        // the VTIMEZONE definition is only necessary for date times that refer to the
        // organization time zone with a TZID parameter; all-day events are exported as date
        // values without a time zone and organizations in UTC export UTC date times with a
        // Z suffix, so neither needs a definition
        if (!$this->exportAsUtc && $this->hasTimedOccurrences($iCalEvents)) {
            $calendar->addTimeZone($this->createICalTimeZone(
                $this->timeZone,
                new DateTimeImmutable($iCalMinDateTime, $this->timeZone),
                new DateTimeImmutable($iCalMaxDateTime, $this->timeZone)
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
     * @return ICalEvent The iCalendar event with summary, description, location, timestamp and
     *     occurrence of the database record.
     * @throws DateMalformedStringException
     */
    private function createEvent(array $eventRecord, string $iCalUid): ICalEvent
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
            $iCalEvent->touch(new Timestamp($this->createExportDateTime($event->getValue('dat_timestamp_create', 'Y-m-d H:i:s'))));
        } else {
            $iCalEvent->touch(new Timestamp($this->createExportDateTime($event->getValue('dat_timestamp_change', 'Y-m-d H:i:s'))));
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
                new ICalDateTime($this->createExportDateTime($event->getValue('dat_begin', 'Y-m-d H:i:s')), true),
                new ICalDateTime($this->createExportDateTime($event->getValue('dat_end', 'Y-m-d H:i:s')), true)
            ));
        }

        return $iCalEvent;
    }

    /**
     * Creates a date time for the export from a stored date time of the organization time zone.
     * Organizations with a numeric offset time zone like +05:30 are exported in the UTC date
     * time form, because their identifier contains a colon that the TZID parameter cannot carry
     * unquoted; the instant is converted to UTC, which loses no information, because these time
     * zones have a constant offset. All other organizations keep the organization time zone.
     * @param string $dateTime Date time in the format Y-m-d H:i:s, stored in the time zone of
     *     the organization.
     * @return DateTimeImmutable The date time in the output time zone of the export.
     * @throws DateMalformedStringException
     */
    private function createExportDateTime(string $dateTime): DateTimeImmutable
    {
        $parsedDateTime = new DateTimeImmutable($dateTime, $this->timeZone);

        if (!$this->exportAsUtc) {
            return $parsedDateTime;
        }

        return $parsedDateTime->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Extends the date range of the calendar with the begin and end of an event record.
     * @param array<string,mixed> $eventRecord
     * @param string $iCalMinDateTime Earliest date time of the calendar, passed by reference.
     * @param string $iCalMaxDateTime Latest date time of the calendar, passed by reference.
     */
    private function updateDateRange(array $eventRecord, string &$iCalMinDateTime, string &$iCalMaxDateTime): void
    {
        $this->extendDateRange(
            (string)$eventRecord['dat_begin'],
            (string)$eventRecord['dat_end'],
            $iCalMinDateTime,
            $iCalMaxDateTime
        );
    }

    /**
     * Extends the date range of the calendar with the given period. The range defines the period
     * that the VTIMEZONE definition of the organization time zone must cover.
     * @param string $begin Begin of the period in the format Y-m-d H:i:s.
     * @param string $end End of the period in the format Y-m-d H:i:s.
     * @param string $iCalMinDateTime Earliest date time of the calendar, passed by reference.
     * @param string $iCalMaxDateTime Latest date time of the calendar, passed by reference.
     */
    private function extendDateRange(string $begin, string $end, string &$iCalMinDateTime, string &$iCalMaxDateTime): void
    {
        if ($iCalMinDateTime === '' || $begin < $iCalMinDateTime) {
            $iCalMinDateTime = $begin;
        }

        if ($iCalMaxDateTime === '' || $end > $iCalMaxDateTime) {
            $iCalMaxDateTime = $end;
        }
    }

    /**
     * Extends the date range with the occurrences that a calendar client generates from the
     * exported recurrence rules. A recurrence generates occurrences beyond the exported event
     * records, for example when a single event is exported or the export is restricted to a date
     * range, and every occurrence refers to the organization time zone. The occurrences are
     * expanded like an RFC 5545 client expands the rule, so months and years without the day of
     * the series are skipped instead of clamped. Open-ended rules are expanded with the same
     * limits as the database materialization; occurrences beyond this period would be resolved
     * by calendar clients with the last observance of the definition, so the exported RRULE of
     * these recurrences is bounded with UNTIL at the last covered occurrence. All-day
     * recurrences are skipped: their occurrences are exported as date values without a time
     * zone, so the definition needs no coverage for them and their rule must stay open-ended,
     * because a UNTIL in the date time form would not have the same value type as the DATE
     * value of DTSTART (RFC 5545 section 3.8.5.3).
     * @param array<int,array{masterRecord: array<string,mixed>, rule: EventRecurrenceRule, rrule: string}> $exportedRecurrences
     *     The recurrences whose rule is exported as RRULE property of the master event, keyed by
     *     the spl object hash of the master event.
     * @param string $iCalMinDateTime Earliest date time of the calendar, passed by reference.
     * @param string $iCalMaxDateTime Latest date time of the calendar, passed by reference.
     * @return array<int,string> The UTC instant of the last covered occurrence of each
     *     open-ended timed recurrence, keyed by the spl object hash of the master event; the
     *     exported RRULE of these recurrences is bounded with this instant as UNTIL.
     * @throws DateMalformedStringException
     */
    private function updateDateRangeWithRecurrenceOccurrences(array $exportedRecurrences, string &$iCalMinDateTime, string &$iCalMaxDateTime): array
    {
        $untilBounds = array();
        if (count($exportedRecurrences) === 0) {
            return $untilBounds;
        }

        $occurrenceGenerator = new EventOccurrenceGenerator();
        foreach ($exportedRecurrences as $masterEventHash => $recurrence) {
            $masterRecord = $recurrence['masterRecord'];

            // All-day occurrences are exported as date values without a time zone, so they never
            // refer to the time zone definition: the definition needs no coverage for them and
            // their rule must stay open-ended, because a UNTIL in the date time form would not
            // have the same value type as the DATE value of DTSTART (RFC 5545 section 3.8.5.3).
            if ((bool)($masterRecord['dat_all_day'] ?? false)) {
                continue;
            }

            $begin = new DateTimeImmutable((string)$masterRecord['dat_begin'], $this->timeZone);
            $end = new DateTimeImmutable((string)$masterRecord['dat_end'], $this->timeZone);

            if ($end <= $begin) {
                continue;
            }

            $occurrences = $occurrenceGenerator->generate(
                $begin,
                $end,
                $recurrence['rule'],
                $this->timeZone,
                (bool)($masterRecord['dat_all_day'] ?? false),
                true
            );
            foreach ($occurrences as $occurrence) {
                $this->extendDateRange(
                    $occurrence->getBegin()->format('Y-m-d H:i:s'),
                    $occurrence->getEnd()->format('Y-m-d H:i:s'),
                    $iCalMinDateTime,
                    $iCalMaxDateTime
                );
            }

            if (count($occurrences) > 0 && $recurrence['rule']->getEndType() === EventRecurrenceRule::END_TYPE_NEVER) {
                $untilBounds[$masterEventHash] = $occurrences[array_key_last($occurrences)]->getBegin()
                    ->setTimezone(new DateTimeZone('UTC'))
                    ->format('Ymd\THis\Z');
            }
        }

        return $untilBounds;
    }

    /**
     * Creates the RRULE value of an open-ended recurrence, bounded with UNTIL at the last
     * occurrence that the time zone definition covers. This way a calendar client generates no
     * occurrences whose times the export cannot resolve, while the rule keeps its end type in
     * the database.
     * @param EventRecurrenceRule $rule The recurrence rule of the master event.
     * @param string $until UTC instant of the last covered occurrence in the format Ymd\THis\Z.
     * @return string The recurrence rule as RRULE value.
     */
    private function buildExportRRule(EventRecurrenceRule $rule, string $until): string
    {
        return $rule->toRRule() . ';UNTIL=' . $until;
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
     * Creates the VTIMEZONE definition of the organization time zone for the given period.
     *
     * In contrast to the generation within the iCal library, the onset of every transition is
     * expressed in the local time before the change: RFC 5545 interprets the DTSTART property of
     * an observance with the offset before the transition (TZOFFSETFROM), so only this form
     * encodes the actual instant at which the offset changes.
     * @param DateTimeZone $timeZone Time zone of the organization.
     * @param DateTimeImmutable $rangeBegin Earliest date time that the definition must cover.
     * @param DateTimeImmutable $rangeEnd Latest date time that the definition must cover.
     * @return ICalTimeZone The time zone definition with one observance per transition.
     * @throws DateMalformedStringException
     */
    private function createICalTimeZone(DateTimeZone $timeZone, DateTimeImmutable $rangeBegin, DateTimeImmutable $rangeEnd): ICalTimeZone
    {
        $iCalTimeZone = new ICalTimeZone($timeZone->getName());
        $transitions = $timeZone->getTransitions($rangeBegin->getTimestamp(), $rangeEnd->getTimestamp());

        if ($transitions === false) {
            // zones without transition history have a constant offset, e.g. a manually configured
            // GMT offset; a single observance defines this offset for the whole period
            $offset = $timeZone->getOffset($rangeBegin);
            $iCalTimeZone->addTransition(new TimeZoneTransition(
                TimeZoneTransitionType::STANDARD(),
                $rangeBegin,
                $offset,
                $offset,
                $timeZone->getName()
            ));

            return $iCalTimeZone;
        }

        foreach ($transitions as $transition) {
            // the first returned transition is the state at the begin of the range, which
            // anchors the offset in effect there; all further entries are real transitions
            $transitionInstant = new DateTimeImmutable((string)$transition['time']);
            $offsetTo = (int)$transition['offset'];
            $offsetFrom = $timeZone->getOffset($transitionInstant->modify('-1 second'));

            // the onset is given in the wall time before the change, because the DTSTART
            // property of an observance is interpreted with TZOFFSETFROM
            $onset = $transitionInstant->setTimestamp($transitionInstant->getTimestamp() + $offsetFrom);

            $iCalTimeZone->addTransition(new TimeZoneTransition(
                $transition['isdst'] ? TimeZoneTransitionType::DAYLIGHT() : TimeZoneTransitionType::STANDARD(),
                $onset,
                $offsetFrom,
                $offsetTo,
                (string)$transition['abbr']
            ));
        }

        return $iCalTimeZone;
    }

    /**
     * Read recurrence rules whose master and all stored occurrences are within the export's calendar
     * scope. Check even cancelled occurrences and those outside the requested date range, because
     * clients can generate those slots from the rule.
     * @param array<int,array<string,mixed>> $eventRecords Database records of the exported events.
     * @param array<int,int> $visibleCategoryIds Category IDs visible to the export owner.
     * @param string $categoryUuid Optional calendar UUID that restricts the export scope.
     * @return array<int,array{masterRecord: array<string,mixed>, rule: EventRecurrenceRule, rrule: string}>
     *     The recurrences with the record of the master event, the domain rule and the rule as
     *     RRULE string, grouped by recurrence ID.
     * @throws Exception
     */
    private function readRecurrences(array $eventRecords, array $visibleCategoryIds, string $categoryUuid): array
    {
        $recurrenceIds = array();
        foreach ($eventRecords as $eventRecord) {
            $recurrenceId = (int)($eventRecord['dat_evr_id'] ?? 0);
            if ($recurrenceId > 0) {
                $recurrenceIds[$recurrenceId] = $recurrenceId;
            }
        }

        $visibleCategoryIds = array_map('intval', array_values($visibleCategoryIds));
        if (count($recurrenceIds) === 0 || count($visibleCategoryIds) === 0) {
            return array();
        }

        $categoryPlaceholders = Database::getQmForValues($visibleCategoryIds);
        $sql = 'SELECT dat.*, evr.*
                  FROM ' . TBL_EVENT_RECURRENCES . ' AS evr
            INNER JOIN ' . TBL_EVENTS . ' AS dat
                    ON dat.dat_id = evr.evr_dat_id_master
            INNER JOIN ' . TBL_CATEGORIES . ' AS cat
                    ON cat.cat_id = dat.dat_cat_id
                 WHERE evr.evr_id IN (' . Database::getQmForValues($recurrenceIds) . ')
                   AND dat.dat_cat_id IN (' . $categoryPlaceholders . ')';
        $queryParams = array_merge(array_values($recurrenceIds), $visibleCategoryIds);
        if ($categoryUuid !== '') {
            $sql .= ' AND cat.cat_uuid = ?';
            $queryParams[] = $categoryUuid;
            $outsideScope = 'occurrence.dat_cat_id <> dat.dat_cat_id';
        } else {
            $outsideScope = 'occurrence.dat_cat_id NOT IN (' . $categoryPlaceholders . ')';
            $queryParams = array_merge($queryParams, $visibleCategoryIds);
        }
        $sql .= ' AND NOT EXISTS (SELECT 1
                                  FROM ' . TBL_EVENTS . ' AS occurrence
                                 WHERE occurrence.dat_evr_id = evr.evr_id
                                   AND ' . $outsideScope . ')';
        $statement = $this->database->queryPrepared($sql, $queryParams);

        $recurrenceRepository = new EventRecurrenceRepository($this->database);
        $recurrences = array();
        while ($row = $statement->fetch()) {
            $recurrence = new EventRecurrence($this->database);
            $recurrence->setArray($row);
            $rule = $recurrenceRepository->toRule($recurrence);
            $recurrences[(int)$row['evr_id']] = array(
                'masterRecord' => $row,
                'rule' => $rule,
                'rrule' => $rule->toRRule()
            );
        }

        return $recurrences;
    }

    /**
     * Reads the original begin dates of all cancelled instances of the given recurrences. These
     * dates are exported as EXDATE properties of the recurrence master event. Instances without
     * a stored original begin date are skipped, and only instances in the visible export scope
     * are returned.
     * @param array<int,int> $recurrenceIds IDs of the recurrences whose cancelled instances should
     *     be read.
     * @param array<int,int> $visibleCategoryIds Category IDs visible to the export owner.
     * @param string $categoryUuid Optional calendar UUID that restricts the export scope.
     * @param string $iCalMinDateTime Earliest date time of the calendar, passed by reference. The
     *     date range is extended with the original begin dates, because the EXDATE properties
     *     refer to date times that are not part of the exported event records.
     * @param string $iCalMaxDateTime Latest date time of the calendar, passed by reference.
     * @return array<int,array<int,array<string,mixed>>> Original begin dates of the cancelled
     *     instances, grouped by recurrence ID and ordered by begin date, so that the EXDATE
     *     properties of the master events are exported in a deterministic sequence.
     * @throws Exception
     */
    private function readCancelledRecurrenceOriginalBegins(
        array $recurrenceIds,
        array $visibleCategoryIds,
        string $categoryUuid,
        string &$iCalMinDateTime,
        string &$iCalMaxDateTime
    ): array {
        $visibleCategoryIds = array_map('intval', array_values($visibleCategoryIds));
        if (count($recurrenceIds) === 0 || count($visibleCategoryIds) === 0) {
            return array();
        }

        $sql = 'SELECT dat.dat_evr_id, dat.dat_recurrence_original_begin, dat.dat_all_day
                  FROM ' . TBL_EVENTS . ' AS dat
            INNER JOIN ' . TBL_CATEGORIES . ' AS cat
                    ON cat.cat_id = dat.dat_cat_id
                 WHERE dat.dat_evr_id IN (' . Database::getQmForValues($recurrenceIds) . ')
                   AND dat.dat_recurrence_status = ?
                   AND dat.dat_recurrence_original_begin IS NOT NULL
                   AND dat.dat_cat_id IN (' . Database::getQmForValues($visibleCategoryIds) . ')';
        $queryParams = array_merge(array_values($recurrenceIds), array('cancelled'), $visibleCategoryIds);
        if ($categoryUuid !== '') {
            $sql .= ' AND cat.cat_uuid = ?';
            $queryParams[] = $categoryUuid;
        }
        $sql .= ' ORDER BY dat.dat_evr_id, dat.dat_recurrence_original_begin';
        // the column only holds real date times, so an empty value must not be compared in SQL:
        // PostgreSQL rejects an empty string for a timestamp column, while MariaDB would coerce it
        $statement = $this->database->queryPrepared($sql, $queryParams);

        $cancelledOriginalBegins = array();
        while ($row = $statement->fetch()) {
            if ((string)$row['dat_recurrence_original_begin'] === '') {
                continue;
            }
            $recurrenceId = (int)$row['dat_evr_id'];
            $cancelledOriginalBegins[$recurrenceId][] = $this->createRecurrenceDateValue(
                (string)$row['dat_recurrence_original_begin'],
                (bool)$row['dat_all_day']
            );
            $this->extendDateRange(
                (string)$row['dat_recurrence_original_begin'],
                (string)$row['dat_recurrence_original_begin'],
                $iCalMinDateTime,
                $iCalMaxDateTime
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
     * @return array<string,mixed> Array with the keys allDay, timezone, date and dateTime. The key
     *     timezone contains the name of the organization time zone, or an empty string if the
     *     export uses the UTC date time form, in which case dateTime is formatted as UTC date time.
     *     The key date contains the calendar date in the time zone of the organization, so that
     *     all-day instances do not shift when date times are converted to UTC.
     * @throws DateMalformedStringException
     */
    private function createRecurrenceDateValue(string $dateTime, bool $allDay): array
    {
        $localDateTime = new DateTimeImmutable($dateTime, $this->timeZone);
        $recurrenceDate = $this->createExportDateTime($dateTime);

        if ($this->exportAsUtc) {
            $timezone = '';
            $dateTimeValue = $recurrenceDate->format('Ymd\THis\Z');
        } else {
            $timezone = $this->timeZone->getName();
            $dateTimeValue = $recurrenceDate->format('Ymd\THis');
        }

        return array(
            'allDay' => $allDay,
            'timezone' => $timezone,
            // the date of all-day instances is the calendar date in the time zone of the
            // organization and must not shift with the conversion to UTC
            'date' => $localDateTime->format('Ymd'),
            'dateTime' => $dateTimeValue
        );
    }
}
