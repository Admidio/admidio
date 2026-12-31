<?php
/**
 * Event ICal Export Tests
 *
 * Tests the iCalendar export of events: the time zone anchoring of timed events, the date
 * values of all-day events, the omission of empty properties, the time zone of recurrence
 * exceptions and the coverage of the time zone definition for recurrence rules.
 */

namespace Admidio\Tests\Integration\Events;

use Admidio\Categories\Entity\Category;
use Admidio\Events\Entity\Event;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Events\Repository\EventRepository;
use Admidio\Events\Service\EventICalExportService;
use Admidio\Events\Service\EventService;
use Admidio\Infrastructure\Exception;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Events\ValueObject\EventRecurrenceRule;
use Admidio\Tests\Support\AdministratorTestCase;
use DateTimeImmutable;
use DateTimeZone;

class EventICalExportTest extends AdministratorTestCase
{
    /**
     * Create and save an event in the first event category of the current organization.
     * @param string $headline Headline of the event.
     * @param string $begin Begin date time of the event, stored in the organization time zone.
     * @param string $end End date time of the event, stored in the organization time zone.
     * @param array<string,mixed> $additionalValues Additional dat_* values of the event, e.g.
     *     dat_all_day or dat_recurrence_status.
     * @return int ID of the saved event.
     */
    private function createEvent(string $headline, string $begin, string $end, array $additionalValues = array()): int
    {
        global $gCurrentOrgId;

        $catId = (int) $this->getDatabase()->queryPrepared(
            'SELECT cat_id
               FROM ' . TBL_CATEGORIES . '
              WHERE cat_type = ?
                AND cat_org_id = ?
           ORDER BY cat_id
              LIMIT 1',
            array('EVT', $gCurrentOrgId)
        )->fetchColumn();

        $event = new Event($this->getDatabase());
        $event->setValue('dat_cat_id', $catId);
        $event->setValue('dat_headline', $headline);
        $event->setValue('dat_begin', $begin);
        $event->setValue('dat_end', $end);
        foreach ($additionalValues as $column => $value) {
            $event->setValue($column, $value);
        }
        $event->save();

        return (int) $event->getValue('dat_id');
    }

    /**
     * Export all events of the current organization as iCalendar.
     * @param string $timezone Time zone of the organization that is passed to the export service.
     * @return string The exported VCALENDAR document.
     */
    private function buildExport(string $timezone = 'Europe/Berlin'): string
    {
        $events = new EventRepository($this->getDatabase());
        $events->setDateRange('2000-01-01', DATE_MAX);

        $service = new EventICalExportService($this->getDatabase(), $timezone);

        return (string) $service->createCalendar($events->getDataSet()['recordset']);
    }

    /**
     * Export a single event as iCalendar, like the download of a single event does.
     * @param string $eventUuid UUID of the event that should be exported.
     * @param string $timezone Time zone of the organization that is passed to the export service.
     * @return string The exported VCALENDAR document.
     */
    private function buildEventExport(string $eventUuid, string $timezone = 'Europe/Berlin'): string
    {
        $events = new EventRepository($this->getDatabase());
        $events->setEventUuid($eventUuid);

        $service = new EventICalExportService($this->getDatabase(), $timezone);

        return (string) $service->createCalendar($events->getDataSet()['recordset']);
    }

    /**
     * The export entry point returns a calendar for a visible event or calendar and rejects both after a move.
     * @param bool $singleEvent Whether to export one event or filter the export by calendar.
     * @dataProvider exportTargets
     */
    public function testExportChecksVisibility(bool $singleEvent): void
    {
        global $gCurrentOrgId, $gSettingsManager, $gTimezone;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $eventId = $this->createEvent('Visible export event', '2030-05-01 18:00:00', '2030-05-01 20:00:00');
        $event = new Event($db, $eventId);
        $category = new Category($db, (int)$event->getValue('dat_cat_id'));
        $eventUuid = $singleEvent ? $event->getValue('dat_uuid') : '';
        $categoryUuid = $singleEvent ? '' : $category->getValue('cat_uuid');
        $otherOrg = $fixture->createAndSaveOrganization('Other organization', 'icalother', (int)$gCurrentOrgId);
        $previousSetting = $gSettingsManager->getBool('events_ical_export_enabled');
        $previousTimezone = $gTimezone;
        $gTimezone = 'UTC';
        $gSettingsManager->set('events_ical_export_enabled', '1');

        try {
            $service = new EventService($db);
            $body = $this->captureCalendarExport($service, $eventUuid, $categoryUuid);
            $this->assertStringContainsString('BEGIN:VCALENDAR', $body);
            $this->assertStringContainsString('SUMMARY:Visible export event', $body);

            $category->setValue('cat_org_id', $otherOrg['org_id']);
            $category->save();

            ob_start();
            try {
                $service->exportICal($eventUuid, $categoryUuid, '2030-05-01', '2030-05-02');
                $this->fail('The export must reject a record outside the active organization.');
            } catch (Exception $exception) {
                $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
                $this->assertSame('', ob_get_contents());
            } finally {
                ob_end_clean();
            }
        } finally {
            $gTimezone = $previousTimezone;
            $gSettingsManager->set('events_ical_export_enabled', $previousSetting ? '1' : '0');
        }
    }

    /**
     * Capture the export body in CLI PHPUnit after its own output has already sent the headers.
     * @param EventService $service Entry point responsible for exporting the calendar.
     * @param string $eventUuid Event to export, or an empty string for a calendar export.
     * @param string $categoryUuid Calendar to export when no event was selected.
     * @return string Calendar response body.
     */
    private function captureCalendarExport(EventService $service, string $eventUuid, string $categoryUuid): string
    {
        $serviceFile = (new \ReflectionClass(EventService::class))->getFileName();
        $previousHandler = set_error_handler(static function (int $level, string $message, string $file, int $line) use ($serviceFile, &$previousHandler): bool {
            if ($level === E_WARNING && $file === $serviceFile
                && str_starts_with($message, 'Cannot modify header information - headers already sent')) {
                return true;
            }

            return $previousHandler === null ? false : (bool)$previousHandler($level, $message, $file, $line);
        });
        ob_start();
        try {
            $service->exportICal($eventUuid, $categoryUuid, '2030-05-01', '2030-05-02');
            return ob_get_contents();
        } finally {
            ob_end_clean();
            restore_error_handler();
        }
    }

    /**
     * Provide both iCalendar export targets.
     * @return array<string,array{bool}>
     */
    public static function exportTargets(): array
    {
        return ['single event' => [true], 'calendar' => [false]];
    }

    /**
     * Reject invalid export targets before writing any calendar data.
     * @param string $target Whether the request names an unknown event, an unknown calendar, or a category of another type.
     * @dataProvider invalidExportTargets
     */
    public function testExportRejectsInvalidTargets(string $target): void
    {
        global $gCurrentOrgId, $gSettingsManager;

        $db = $this->getDatabase();
        $missingUuid = '11111111-1111-4111-8111-111111111111';
        $eventUuid = $target === 'event' ? $missingUuid : '';
        $categoryUuid = match ($target) {
            'calendar' => $missingUuid,
            'wrong type' => (new AdmidioTestFixture($db))
                ->createAndSaveCategory('Visible links category', 'LNK', (int)$gCurrentOrgId)['cat_uuid'],
            default => '',
        };
        $previousSetting = $gSettingsManager->getBool('events_ical_export_enabled');
        $gSettingsManager->set('events_ical_export_enabled', '1');

        ob_start();
        try {
            (new EventService($db))->exportICal($eventUuid, $categoryUuid);
            $this->fail('An invalid export target must be rejected.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
            $this->assertSame('', ob_get_contents());
        } finally {
            ob_end_clean();
            $gSettingsManager->set('events_ical_export_enabled', $previousSetting ? '1' : '0');
        }
    }

    /**
     * Provide invalid targets for both branches of the export entry point.
     * @return array<string,array{string}>
     */
    public static function invalidExportTargets(): array
    {
        return [
            'unknown event' => ['event'],
            'unknown calendar' => ['calendar'],
            'visible category of another type' => ['wrong type'],
        ];
    }

    /**
     * Return the VEVENT component that contains the given needle.
     * @param string $ics The exported VCALENDAR document.
     * @param string $needle Text that identifies the searched event.
     */
    private function extractEvent(string $ics, string $needle): string
    {
        foreach ($this->extractEvents($ics) as $event) {
            if (str_contains($event, $needle)) {
                return $event;
            }
        }

        return '';
    }

    /**
     * Return all VEVENT components of the given VCALENDAR document.
     * @return array<int,string>
     */
    private function extractEvents(string $ics): array
    {
        preg_match_all('/BEGIN:VEVENT.*?END:VEVENT/s', $ics, $matches);

        return $matches[0];
    }

    /**
     * Test that timed events are exported with a TZID reference to the organization time zone
     *
     * @testdox Timed events are exported with a TZID reference to the organization time zone
     */
    public function testTimedEventIsExportedWithOrganizationTimeZone(): void
    {
        $this->createEvent(
            'Evening Event',
            '2030-05-01 18:00:00',
            '2030-05-01 20:00:00',
            array('dat_description' => '<p>Description</p>', 'dat_location' => 'AdH')
        );

        $ics = $this->buildExport();

        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20300501T180000', $ics);
        $this->assertStringContainsString('DTEND;TZID=Europe/Berlin:20300501T200000', $ics);
        $this->assertStringContainsString('BEGIN:VTIMEZONE', $ics);
        $this->assertStringContainsString('TZID:Europe/Berlin', $ics);
        $this->assertStringContainsString('PRODID:-//Admidio//Admidio ' . ADMIDIO_VERSION . '//EN', $ics);
        $this->assertMatchesRegularExpression('/DTSTAMP:\d{8}T\d{6}Z/', $ics);
    }

    /**
     * Test that all-day events are exported as date values without time and time zone
     *
     * @testdox All-day events are exported as date values without time and time zone
     */
    public function testAllDayEventsAreExportedAsDateValues(): void
    {
        // single day all-day event
        $this->createEvent(
            'Single Day',
            '2030-07-04 00:00:00',
            '2030-07-04 23:59:59',
            array('dat_all_day' => true)
        );

        // multi day all-day event
        $this->createEvent(
            'Multi Day',
            '2030-12-11 00:00:00',
            '2030-12-13 23:59:59',
            array('dat_all_day' => true)
        );

        $ics = $this->buildExport();

        $singleDayEvent = $this->extractEvent($ics, 'DTSTART;VALUE=DATE:20300704');
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20300704', $singleDayEvent);
        $this->assertStringNotContainsString('DTEND', $singleDayEvent);

        $multiDayEvent = $this->extractEvent($ics, 'DTSTART;VALUE=DATE:20301211');
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20301211', $multiDayEvent);
        // the end date of a multi day all-day event is exclusive
        $this->assertStringContainsString('DTEND;VALUE=DATE:20301214', $multiDayEvent);

        // all-day events must not be exported as midnight to 23:59:59 date times
        foreach ($this->extractEvents($ics) as $eventBlock) {
            $this->assertStringNotContainsString('T000000', $eventBlock);
            $this->assertStringNotContainsString('T235959', $eventBlock);
        }

        // date values refer to no time zone, so the calendar needs no time zone definition
        $this->assertStringNotContainsString('BEGIN:VTIMEZONE', $ics);
    }

    /**
     * Test that events without description and location are exported without these properties
     *
     * @testdox Events without description and location are exported without these properties
     */
    public function testEmptyDescriptionAndLocationAreOmitted(): void
    {
        $this->createEvent(
            'Without Description',
            '2030-08-01 10:00:00',
            '2030-08-01 12:00:00'
        );

        $ics = $this->buildExport();

        $event = $this->extractEvent($ics, 'Without Description');
        $this->assertStringNotContainsString('DESCRIPTION:', $event);
        $this->assertStringNotContainsString('LOCATION:', $event);
    }

    /**
     * Test that recurrence exceptions use the time zone of the organization and generated
     * instances extend the time zone range of the calendar
     *
     * @testdox Recurrence exceptions use the time zone of the organization
     */
    public function testRecurrenceExceptionsUseOrganizationTimeZone(): void
    {
        $masterId = $this->createEvent(
            'Recurring Event',
            '2030-05-01 18:00:00',
            '2030-05-01 20:00:00'
        );

        $recurrence = (new EventRecurrenceRepository($this->getDatabase()))->save(
            $masterId,
            new EventRecurrenceRule('daily')
        );
        $recurrenceId = (int) $recurrence->getValue('evr_id');

        // connect the master event with the recurrence rule like the save workflow does
        $master = new Event($this->getDatabase(), $masterId);
        $master->setValue('dat_evr_id', $recurrenceId);
        $master->setValue('dat_recurrence_status', 'master');
        $master->save();

        // cancelled instance that must be exported as EXDATE of the master event
        $this->createEvent(
            'Cancelled Instance',
            '2030-05-03 18:00:00',
            '2030-05-03 20:00:00',
            array(
                'dat_evr_id' => $recurrenceId,
                'dat_recurrence_status' => 'cancelled',
                'dat_recurrence_original_begin' => '2030-05-03 18:00:00'
            )
        );

        // generated instance far in the future, which is not exported as own event
        $this->createEvent(
            'Generated Instance',
            '2031-01-10 18:00:00',
            '2031-01-10 20:00:00',
            array(
                'dat_evr_id' => $recurrenceId,
                'dat_recurrence_status' => 'generated'
            )
        );

        // modified instance that is exported as own event with the UID of the master and a
        // RECURRENCE-ID that matches the original begin of the instance
        $this->createEvent(
            'Modified Instance',
            '2030-05-05 19:00:00',
            '2030-05-05 21:00:00',
            array(
                'dat_evr_id' => $recurrenceId,
                'dat_recurrence_status' => 'modified',
                'dat_recurrence_original_begin' => '2030-05-05 18:00:00'
            )
        );

        $ics = $this->buildExport();

        // only the master event and the modified instance are exported, not the generated instance
        $this->assertSame(2, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('RRULE:FREQ=DAILY', $ics);
        $this->assertStringContainsString('EXDATE;TZID=Europe/Berlin:20300503T180000', $ics);

        $modifiedEvent = $this->extractEvent($ics, 'RECURRENCE-ID;TZID=Europe/Berlin:20300505T180000');
        $this->assertStringContainsString('RECURRENCE-ID;TZID=Europe/Berlin:20300505T180000', $modifiedEvent);
        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20300505T190000', $modifiedEvent);
        // the modified instance shares the UID of the master event
        $this->assertStringContainsString($this->getMasterUid($ics), $modifiedEvent);

        // the recurrence rule of the master generates occurrences in 2031 that are not part of
        // the exported event records, so the definition of the time zone must contain the switch
        // to standard time in October 2030, encoded at the instant of the actual transition
        $standardObservance = $this->extractObservance($ics, '+0100');
        $this->assertStringContainsString('TZOFFSETFROM:+0200', $standardObservance);
        $transitionInstant = $this->getEncodedTransitionInstant($standardObservance);
        $this->assertNotFalse($transitionInstant);
        $this->assertSame(
            '2030-10-27 01:00',
            $transitionInstant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i')
        );

        // an organization with the time zone UTC exports UTC date times without a TZID
        $icsUtc = $this->buildExport('UTC');
        $this->assertStringContainsString('DTSTART:20300501T180000Z', $icsUtc);
        $this->assertStringContainsString('EXDATE:20300503T180000Z', $icsUtc);
        // the RECURRENCE-ID uses the same UTC form as the DTSTART property
        $this->assertStringContainsString('RECURRENCE-ID:20300505T180000Z', $icsUtc);
        $this->assertStringNotContainsString('TZID=', $icsUtc);
        // without a TZID reference the calendar needs no VTIMEZONE definition
        $this->assertStringNotContainsString('BEGIN:VTIMEZONE', $icsUtc);
    }

    /**
     * Test that the export of a single event contains the transitions of its recurrence rule
     *
     * The recurrence of an event generates occurrences beyond the exported event records. The
     * VTIMEZONE definition must contain an observance for every transition of the time zone
     * between the occurrences, otherwise calendar clients resolve the times of the later
     * occurrences with the offset before the transition.
     *
     * @testdox Single event export contains the transitions of its recurrence rule
     */
    public function testSingleEventExportCoversRecurrenceTransitions(): void
    {
        $masterId = $this->createEvent(
            'Recurring Evening Event',
            '2030-10-25 18:00:00',
            '2030-10-25 20:00:00'
        );

        $recurrence = (new EventRecurrenceRepository($this->getDatabase()))->save(
            $masterId,
            new EventRecurrenceRule(
                EventRecurrenceRule::FREQUENCY_WEEKLY,
                1,
                array(),
                null,
                null,
                EventRecurrenceRule::END_TYPE_COUNT,
                null,
                2
            )
        );
        $recurrenceId = (int) $recurrence->getValue('evr_id');

        // connect the master event with the recurrence rule like the save workflow does
        $master = new Event($this->getDatabase(), $masterId);
        $master->setValue('dat_evr_id', $recurrenceId);
        $master->setValue('dat_recurrence_status', 'master');
        $master->save();

        $ics = $this->buildEventExport((string) $master->getValue('dat_uuid'));

        // only the master event is exported, but its recurrence generates a second occurrence on
        // 2030-11-01, which lies after the switch to standard time on 2030-10-27
        $this->assertSame(1, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('RRULE:FREQ=WEEKLY', $ics);
        $this->assertStringContainsString('COUNT=2', $ics);

        // the first occurrence on 2030-10-25 is anchored with the daylight saving offset
        $daylightObservance = $this->extractObservance($ics, '+0200');
        $this->assertStringContainsString('TZOFFSETFROM:+0200', $daylightObservance);
        $this->assertStringContainsString('TZOFFSETTO:+0200', $daylightObservance);
        $this->assertStringContainsString('DTSTART:20301025T180000', $daylightObservance);

        // the second occurrence is only resolved correctly if the definition contains the switch
        // to standard time, encoded at the instant of the actual transition of 01:00 UTC
        $standardObservance = $this->extractObservance($ics, '+0100');
        $this->assertStringContainsString('TZOFFSETFROM:+0200', $standardObservance);
        $transitionInstant = $this->getEncodedTransitionInstant($standardObservance);
        $this->assertNotFalse($transitionInstant);
        $this->assertSame(
            '2030-10-27 01:00',
            $transitionInstant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i')
        );
    }

    /**
     * Test that the observance of a transition is encoded with the offset before the change
     *
     * The DTSTART property of a time zone observance is interpreted with TZOFFSETFROM, the offset
     * before the transition. The onset must therefore be given in the local time before the
     * change, otherwise the encoded instant of the transition is wrong by the difference of both
     * offsets.
     *
     * @testdox Observance onsets are encoded with the offset before the transition
     */
    public function testObservanceOnsetUsesOffsetBeforeTransition(): void
    {
        $masterId = $this->createEvent(
            'Recurring Spring Event',
            '2030-03-28 18:00:00',
            '2030-03-28 20:00:00'
        );

        $recurrence = (new EventRecurrenceRepository($this->getDatabase()))->save(
            $masterId,
            new EventRecurrenceRule(
                EventRecurrenceRule::FREQUENCY_WEEKLY,
                1,
                array(),
                null,
                null,
                EventRecurrenceRule::END_TYPE_COUNT,
                null,
                2
            )
        );
        $recurrenceId = (int) $recurrence->getValue('evr_id');

        // connect the master event with the recurrence rule like the save workflow does
        $master = new Event($this->getDatabase(), $masterId);
        $master->setValue('dat_evr_id', $recurrenceId);
        $master->setValue('dat_recurrence_status', 'master');
        $master->save();

        $ics = $this->buildExport();

        // the second occurrence on 2030-04-04 lies after the switch to daylight saving time on
        // 2030-03-31, so the definition must contain the observance of the transition
        $daylightObservance = $this->extractObservance($ics, '+0200');
        $this->assertStringContainsString('TZOFFSETFROM:+0100', $daylightObservance);
        $transitionInstant = $this->getEncodedTransitionInstant($daylightObservance);
        $this->assertNotFalse($transitionInstant);
        $this->assertSame(
            '2030-03-31 01:00',
            $transitionInstant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i')
        );
    }

    /**
     * Test that an open-ended recurrence extends the time zone definition beyond the exported
     * events
     *
     * Without an end, the recurrence rule of the master event generates occurrences far beyond
     * the exported event records. The definition of the time zone must contain the observances
     * of the transitions until the period that Admidio materializes for the recurrence.
     *
     * @testdox Open-ended recurrence extends the time zone definition beyond the exported events
     */
    public function testOpenEndedRecurrenceExtendsTimeZoneRange(): void
    {
        $masterId = $this->createEvent(
            'Recurring Evening Event',
            '2030-03-28 18:00:00',
            '2030-03-28 20:00:00'
        );

        $recurrence = (new EventRecurrenceRepository($this->getDatabase()))->save(
            $masterId,
            new EventRecurrenceRule(EventRecurrenceRule::FREQUENCY_DAILY)
        );
        $recurrenceId = (int) $recurrence->getValue('evr_id');

        // connect the master event with the recurrence rule like the save workflow does
        $master = new Event($this->getDatabase(), $masterId);
        $master->setValue('dat_evr_id', $recurrenceId);
        $master->setValue('dat_recurrence_status', 'master');
        $master->save();

        $ics = $this->buildEventExport((string) $master->getValue('dat_uuid'));

        // the recurrence rule generates daily occurrences until the materialization horizon, so
        // the definition must contain the transitions of 2030 and 2031, encoded at the instant of
        // the actual transition of 01:00 UTC
        $this->assertStringContainsString('DTSTART:20300331T020000', $ics);
        $this->assertStringContainsString('DTSTART:20301027T030000', $ics);
        $this->assertStringContainsString('DTSTART:20310330T020000', $ics);

        // the open-ended rule is bounded with UNTIL at the last occurrence that the definition
        // covers, so a calendar client generates no occurrence beyond the materialization horizon
        $this->assertStringContainsString('RRULE:FREQ=DAILY;INTERVAL=1;UNTIL=20310809T160000Z', $ics);

        foreach ($this->extractObservances($ics) as $observance) {
            preg_match('/^TZOFFSETFROM:([+-]\d{4})$/m', $observance, $offsetFrom);
            preg_match('/^TZOFFSETTO:([+-]\d{4})$/m', $observance, $offsetTo);
            if (!isset($offsetFrom[1], $offsetTo[1]) || $offsetFrom[1] === $offsetTo[1]) {
                continue; // the first observance anchors the offset at the begin of the range
            }

            $transitionInstant = $this->getEncodedTransitionInstant($observance);
            $this->assertNotFalse($transitionInstant);
            $this->assertSame(
                '01:00',
                $transitionInstant->setTimezone(new DateTimeZone('UTC'))->format('H:i')
            );
        }
    }

    /**
     * Test that a month-end recurrence covers the months an RFC 5545 client skips
     *
     * Admidio materializes a monthly series on the 31st with the occurrence clamped to the last
     * day of shorter months, while RFC 5545 clients skip these months: the second occurrence of
     * a series beginning on January 31 falls on March 31, which lies after the switch to
     * daylight saving time. The time zone definition must cover the occurrences of the exported
     * rule, not the clamped occurrences of the database.
     *
     * @testdox Month-end recurrence covers the months RFC 5545 clients skip
     */
    public function testMonthlyMonthEndExportCoversSkippedMonths(): void
    {
        $masterId = $this->createEvent(
            'Recurring Month End Event',
            '2030-01-31 18:00:00',
            '2030-01-31 20:00:00'
        );

        $recurrence = (new EventRecurrenceRepository($this->getDatabase()))->save(
            $masterId,
            new EventRecurrenceRule(
                EventRecurrenceRule::FREQUENCY_MONTHLY,
                1,
                array(),
                null,
                null,
                EventRecurrenceRule::END_TYPE_COUNT,
                null,
                2
            )
        );
        $recurrenceId = (int) $recurrence->getValue('evr_id');

        // connect the master event with the recurrence rule like the save workflow does
        $master = new Event($this->getDatabase(), $masterId);
        $master->setValue('dat_evr_id', $recurrenceId);
        $master->setValue('dat_recurrence_status', 'master');
        $master->save();

        $ics = $this->buildEventExport((string) $master->getValue('dat_uuid'));

        $this->assertStringContainsString('RRULE:FREQ=MONTHLY', $ics);
        $this->assertStringContainsString('COUNT=2', $ics);

        // the first occurrence on 2030-01-31 is anchored with the standard time offset
        $standardObservance = $this->extractObservance($ics, '+0100');
        $this->assertStringContainsString('DTSTART:20300131T180000', $standardObservance);

        // the second occurrence on 2030-03-31 lies after the switch to daylight saving time, so
        // the definition must contain the observance of the transition, encoded at the instant of
        // the actual transition of 01:00 UTC
        $daylightObservance = $this->extractObservance($ics, '+0200');
        $this->assertStringContainsString('TZOFFSETFROM:+0100', $daylightObservance);
        $transitionInstant = $this->getEncodedTransitionInstant($daylightObservance);
        $this->assertNotFalse($transitionInstant);
        $this->assertSame(
            '2030-03-31 01:00',
            $transitionInstant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i')
        );
    }

    /**
     * Test that a leap-day recurrence covers the years an RFC 5545 client skips
     *
     * A yearly series on February 29 generates no occurrence for common years, so the second
     * occurrence of a series beginning in 2028 falls on 2032-02-29. The time zone definition must
     * cover this occurrence instead of the clamped occurrence of the database materialization.
     *
     * @testdox Leap-day recurrence covers the years RFC 5545 clients skip
     */
    public function testYearlyLeapDayExportCoversSkippedYears(): void
    {
        $masterId = $this->createEvent(
            'Recurring Leap Day Event',
            '2028-02-29 18:00:00',
            '2028-02-29 20:00:00'
        );

        $recurrence = (new EventRecurrenceRepository($this->getDatabase()))->save(
            $masterId,
            new EventRecurrenceRule(
                EventRecurrenceRule::FREQUENCY_YEARLY,
                1,
                array(),
                null,
                null,
                EventRecurrenceRule::END_TYPE_COUNT,
                null,
                2
            )
        );
        $recurrenceId = (int) $recurrence->getValue('evr_id');

        // connect the master event with the recurrence rule like the save workflow does
        $master = new Event($this->getDatabase(), $masterId);
        $master->setValue('dat_evr_id', $recurrenceId);
        $master->setValue('dat_recurrence_status', 'master');
        $master->save();

        $ics = $this->buildEventExport((string) $master->getValue('dat_uuid'));

        $this->assertStringContainsString('RRULE:FREQ=YEARLY', $ics);
        $this->assertStringContainsString('COUNT=2', $ics);

        // the second occurrence on 2032-02-29 lies more than three years after the clamped
        // occurrence of the database, so the definition must contain the switch to standard
        // time in 2031, encoded at the instant of the actual transition of 01:00 UTC
        $this->assertStringContainsString('DTSTART:20311026T030000', $ics);

        foreach ($this->extractObservances($ics) as $observance) {
            preg_match('/^TZOFFSETFROM:([+-]\d{4})$/m', $observance, $offsetFrom);
            preg_match('/^TZOFFSETTO:([+-]\d{4})$/m', $observance, $offsetTo);
            if (!isset($offsetFrom[1], $offsetTo[1]) || $offsetFrom[1] === $offsetTo[1]) {
                continue; // the first observance anchors the offset at the begin of the range
            }

            $transitionInstant = $this->getEncodedTransitionInstant($observance);
            $this->assertNotFalse($transitionInstant);
            $this->assertSame(
                '01:00',
                $transitionInstant->setTimezone(new DateTimeZone('UTC'))->format('H:i')
            );
        }
    }

    /**
     * Test that exceptions of all-day recurrences are exported as date values without a time zone
     *
     * @testdox Exceptions of all-day recurrences are exported as date values without a time zone
     */
    public function testAllDayRecurrenceExceptionsUseDateValues(): void
    {
        $masterId = $this->createEvent(
            'All-Day Recurring Event',
            '2030-06-01 00:00:00',
            '2030-06-01 23:59:59',
            array('dat_all_day' => true)
        );

        $recurrence = (new EventRecurrenceRepository($this->getDatabase()))->save(
            $masterId,
            new EventRecurrenceRule('daily')
        );
        $recurrenceId = (int) $recurrence->getValue('evr_id');

        // connect the master event with the recurrence rule like the save workflow does
        $master = new Event($this->getDatabase(), $masterId);
        $master->setValue('dat_evr_id', $recurrenceId);
        $master->setValue('dat_recurrence_status', 'master');
        $master->save();

        // cancelled instance that must be exported as EXDATE of the master event
        $this->createEvent(
            'Cancelled Instance',
            '2030-06-03 00:00:00',
            '2030-06-03 23:59:59',
            array(
                'dat_all_day' => true,
                'dat_evr_id' => $recurrenceId,
                'dat_recurrence_status' => 'cancelled',
                'dat_recurrence_original_begin' => '2030-06-03 00:00:00'
            )
        );

        // modified instance that is exported as own event with the UID of the master and a
        // RECURRENCE-ID that matches the original begin of the instance
        $this->createEvent(
            'Modified Instance',
            '2030-06-06 00:00:00',
            '2030-06-06 23:59:59',
            array(
                'dat_all_day' => true,
                'dat_evr_id' => $recurrenceId,
                'dat_recurrence_status' => 'modified',
                'dat_recurrence_original_begin' => '2030-06-05 00:00:00'
            )
        );

        $ics = $this->buildExport();

        // only the master event and the modified instance are exported, not the cancelled instance
        $this->assertSame(2, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('EXDATE;VALUE=DATE:20300603', $ics);

        $modifiedEvent = $this->extractEvent($ics, 'RECURRENCE-ID;VALUE=DATE:20300605');
        $this->assertStringContainsString('RECURRENCE-ID;VALUE=DATE:20300605', $modifiedEvent);
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20300606', $modifiedEvent);
        // the modified instance shares the UID of the master event
        $this->assertStringContainsString($this->getMasterUid($ics), $modifiedEvent);

        // date values refer to no time zone, so the calendar contains no TZID and no VTIMEZONE
        $this->assertStringNotContainsString('TZID=', $ics);
        $this->assertStringNotContainsString('BEGIN:VTIMEZONE', $ics);
    }

    /**
     * Test that an open-ended all-day recurrence is exported without an UNTIL bound
     *
     * All-day occurrences are exported as date values without a time zone, so the recurrence
     * needs no time zone coverage and its rule must stay open-ended: a UNTIL in the UTC date
     * time form would not have the same value type as the DATE value of DTSTART, which RFC
     * 5545 section 3.8.5.3 requires.
     *
     * @testdox Open-ended all-day recurrences are exported without an UNTIL bound
     */
    public function testOpenEndedAllDayRecurrenceIsExportedWithoutUntil(): void
    {
        $masterId = $this->createEvent(
            'All-Day Recurring Event',
            '2030-06-01 00:00:00',
            '2030-06-01 23:59:59',
            array('dat_all_day' => true)
        );

        $recurrence = (new EventRecurrenceRepository($this->getDatabase()))->save(
            $masterId,
            new EventRecurrenceRule(EventRecurrenceRule::FREQUENCY_DAILY)
        );
        $recurrenceId = (int) $recurrence->getValue('evr_id');

        // connect the master event with the recurrence rule like the save workflow does
        $master = new Event($this->getDatabase(), $masterId);
        $master->setValue('dat_evr_id', $recurrenceId);
        $master->setValue('dat_recurrence_status', 'master');
        $master->save();

        $ics = $this->buildEventExport((string) $master->getValue('dat_uuid'));

        // the all-day master event is exported as a date value with an open-ended rule
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20300601', $ics);
        $this->assertStringContainsString('RRULE:FREQ=DAILY;INTERVAL=1', $ics);
        $this->assertStringNotContainsString('UNTIL=', $ics);
    }

    /**
     * Test that the time zone alias GMT is exported like UTC
     *
     * GMT has no transition history and behaves exactly like UTC, so the export must use the UTC
     * date time form instead of referencing an empty time zone definition.
     *
     * @testdox The time zone alias GMT is exported like UTC
     */
    public function testGmtIsExportedAsUtc(): void
    {
        $this->createEvent(
            'Timed Event',
            '2030-05-01 10:00:00',
            '2030-05-01 12:00:00'
        );

        $ics = $this->buildExport('GMT');

        $this->assertStringContainsString('DTSTART:20300501T100000Z', $ics);
        $this->assertStringNotContainsString('TZID=', $ics);
        $this->assertStringNotContainsString('BEGIN:VTIMEZONE', $ics);
    }

    /**
     * Test that a time zone with a constant offset is exported with a valid observance
     *
     * Time zones without transition history like Etc/GMT-2 have a constant offset. Their
     * definition must contain an observance, otherwise the date times refer to an empty time zone
     * definition that calendar clients cannot apply.
     *
     * @testdox Time zones with a constant offset are exported with a valid observance
     */
    public function testFixedOffsetTimeZoneGetsObservance(): void
    {
        $this->createEvent(
            'Timed Event',
            '2030-05-01 10:00:00',
            '2030-05-01 12:00:00'
        );

        $ics = $this->buildExport('Etc/GMT-2');

        $this->assertStringContainsString('DTSTART;TZID=Etc/GMT-2:20300501T100000', $ics);

        $observance = $this->extractObservance($ics, '+0200');
        $this->assertStringContainsString('TZOFFSETFROM:+0200', $observance);
        $this->assertStringContainsString('DTSTART:20300501T100000', $observance);
    }

    /**
     * Test that a numeric offset time zone is exported in the UTC date time form
     *
     * The identifier of a numeric offset time zone like +05:30 contains a colon, which the TZID
     * parameter of date time properties cannot carry unquoted. These organizations are therefore
     * exported with UTC date times, whose instants are identical, because the offset is constant.
     *
     * @testdox Numeric offset time zones are exported in the UTC date time form
     */
    public function testNumericOffsetTimeZoneIsExportedAsUtc(): void
    {
        $this->createEvent(
            'Timed Event',
            '2030-05-01 10:00:00',
            '2030-05-01 12:00:00'
        );

        $ics = $this->buildExport('+05:30');

        $this->assertStringContainsString('DTSTART:20300501T043000Z', $ics);
        $this->assertStringContainsString('DTEND:20300501T063000Z', $ics);
        $this->assertStringNotContainsString('TZID=', $ics);
        $this->assertStringNotContainsString('BEGIN:VTIMEZONE', $ics);
    }

    /**
     * Test that all-day recurrence exceptions of a numeric offset organization keep their date
     *
     * The date value of an all-day recurrence exception is the calendar date in the time zone of
     * the organization and must not shift when the export converts date times to UTC: midnight of
     * a +05:30 organization is 18:30 UTC of the previous day.
     *
     * @testdox All-day recurrence exceptions of numeric offset organizations keep their date
     */
    public function testNumericOffsetAllDayRecurrenceExceptionKeepsDate(): void
    {
        $masterId = $this->createEvent(
            'All-Day Recurring Event',
            '2030-06-01 00:00:00',
            '2030-06-01 23:59:59',
            array('dat_all_day' => true)
        );

        $recurrence = (new EventRecurrenceRepository($this->getDatabase()))->save(
            $masterId,
            new EventRecurrenceRule(EventRecurrenceRule::FREQUENCY_DAILY)
        );
        $recurrenceId = (int) $recurrence->getValue('evr_id');

        // connect the master event with the recurrence rule like the save workflow does
        $master = new Event($this->getDatabase(), $masterId);
        $master->setValue('dat_evr_id', $recurrenceId);
        $master->setValue('dat_recurrence_status', 'master');
        $master->save();

        // cancelled instance that must be exported as EXDATE of the master event
        $this->createEvent(
            'Cancelled Instance',
            '2030-06-03 00:00:00',
            '2030-06-03 23:59:59',
            array(
                'dat_all_day' => true,
                'dat_evr_id' => $recurrenceId,
                'dat_recurrence_status' => 'cancelled',
                'dat_recurrence_original_begin' => '2030-06-03 00:00:00'
            )
        );

        $ics = $this->buildExport('+05:30');

        $this->assertStringContainsString('EXDATE;VALUE=DATE:20300603', $ics);
        $this->assertStringNotContainsString('TZID=', $ics);
        $this->assertStringNotContainsString('BEGIN:VTIMEZONE', $ics);
    }

    /**
     * Return all STANDARD and DAYLIGHT sub-components of the VTIMEZONE definitions.
     * @param string $ics The exported VCALENDAR document.
     * @return array<int,string>
     */
    private function extractObservances(string $ics): array
    {
        // the document uses CRLF line endings, which the following regular expressions do not
        // have to take into account
        $ics = str_replace("\r\n", "\n", $ics);
        preg_match_all('/BEGIN:(STANDARD|DAYLIGHT).*?END:(?:STANDARD|DAYLIGHT)/s', $ics, $matches);

        return $matches[0];
    }

    /**
     * Return the time zone observance that switches to the given target offset.
     * @param string $ics The exported VCALENDAR document.
     * @param string $offsetTo The TZOFFSETTO value of the searched observance, e.g. +0100.
     * @return string The STANDARD or DAYLIGHT sub-component including the BEGIN and END lines, or
     *     an empty string if the calendar contains no such observance.
     */
    private function extractObservance(string $ics, string $offsetTo): string
    {
        foreach ($this->extractObservances($ics) as $observance) {
            if (preg_match('/^TZOFFSETTO:' . preg_quote($offsetTo, '/') . '$/m', $observance) === 1) {
                return $observance;
            }
        }

        return '';
    }

    /**
     * Return the UTC instant that a time zone observance encodes. The DTSTART property of an
     * observance is interpreted with TZOFFSETFROM, the offset before the transition, so this
     * instant must match the actual transition of the time zone.
     * @param string $observance The STANDARD or DAYLIGHT sub-component of a VTIMEZONE.
     * @return DateTimeImmutable|false The encoded instant, or false if the observance does not
     *     contain the required properties.
     */
    private function getEncodedTransitionInstant(string $observance): DateTimeImmutable|false
    {
        preg_match('/^DTSTART:(\d{8}T\d{6})$/m', $observance, $dtstart);
        preg_match('/^TZOFFSETFROM:([+-]\d{4})$/m', $observance, $offsetFrom);

        if (!isset($dtstart[1], $offsetFrom[1])) {
            return false;
        }

        return DateTimeImmutable::createFromFormat('Ymd\THis O', $dtstart[1] . ' ' . $offsetFrom[1]);
    }

    /**
     * Return the UID of the recurrence master event, identified by its RRULE property.
     */
    private function getMasterUid(string $ics): string
    {
        $masterEvent = $this->extractEvent($ics, 'RRULE:FREQ=DAILY');
        preg_match('/^UID:(.+)\r?$/m', $masterEvent, $matches);

        return $matches[1] ?? '';
    }
}
