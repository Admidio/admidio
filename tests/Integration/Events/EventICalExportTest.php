<?php
/**
 * Event ICal Export Tests
 *
 * Tests the iCalendar export of events: the time zone anchoring of timed events, the date
 * values of all-day events, the omission of empty properties and the time zone of recurrence
 * exceptions.
 */

namespace Admidio\Tests\Integration\Events;

use Admidio\Events\Entity\Event;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Events\Repository\EventRepository;
use Admidio\Events\Service\EventICalExportService;
use Admidio\Events\ValueObject\EventRecurrenceRule;
use Admidio\Tests\Support\AdministratorTestCase;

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

        // generated instance far in the future that must extend the time zone range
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

        // the generated instance of 2031 must extend the time zone range so that the time zone
        // definition contains the switch to standard time in October 2030
        $this->assertStringContainsString('DTSTART:20301027T020000', $ics);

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
     * Return the UID of the recurrence master event, identified by its RRULE property.
     */
    private function getMasterUid(string $ics): string
    {
        $masterEvent = $this->extractEvent($ics, 'RRULE:FREQ=DAILY');
        preg_match('/^UID:(.+)\r?$/m', $masterEvent, $matches);

        return $matches[1] ?? '';
    }
}
