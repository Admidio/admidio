<?php

use Admidio\Events\Service\EventOccurrenceGenerator;
use Admidio\Events\ValueObject\EventRecurrenceRule;
use Admidio\Infrastructure\Database;
use Ramsey\Uuid\Uuid;

/**
 * @brief Edit date and datetime fields in the database
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class DatabaseDateTimeEdit
{
    /**
     * @var Database An object of the class Database for communication with the database
     */
    protected Database $db;

    /**
     * Constructor creates the form element
     * @param Database $database Object of the class Database. This should be the default global object **$gDb**.
     * @throws Exception
     */
    public function __construct(Database $database)
    {
        $this->db = $database;
    }

    public function addDaysToDate(string $date, int $days, bool $sub = false): string
    {
        $dateTimeObject = DateTime::createFromFormat('Y-m-d', $date);
        $daysOffset = new \DateInterval('P'.$days.'D');
        $newDate = $sub ? $dateTimeObject->sub($daysOffset) : $dateTimeObject->add($daysOffset);

        return $newDate->format('Y-m-d');
    }

    public function addDaysToDateTime(string $dateTime, int $days, bool $sub = false): string
    {
        $dateTimeObject = DateTime::createFromFormat('Y-m-d H:i:s', $dateTime);
        $daysOffset = new \DateInterval('P'.$days.'D');
        $newDate = $sub ? $dateTimeObject->sub($daysOffset) : $dateTimeObject->add($daysOffset);

        return $newDate->format('Y-m-d H:i:s');
    }

    public function updateBirthdays(): void
    {
        $dayInYear = 0;

        $sql = 'SELECT usf_id
                  FROM ' . TBL_USER_FIELDS . '
                 WHERE usf_name_intern = \'BIRTHDAY\' ';
        $birthdayFieldID = $this->db->queryPrepared($sql)->fetchColumn();

        $sql = 'SELECT usd_id, usd_value
                  FROM ' . TBL_USER_DATA . '
                 WHERE usd_usf_id = ?
                   AND usd_value IS NOT NULL ';

        $statement = $this->db->queryPrepared($sql, array($birthdayFieldID));
        while ($row = $statement->fetch()) {
            $dayInYear += 2;
            if ($dayInYear > 365) {
                $dayInYear = 1;
            }
            $year = random_int(1960, 2015);
            $newBirthday =  $this->addDaysToDate($year . '-01-01', $dayInYear);

            $sqlUpdate = 'UPDATE ' . TBL_USER_DATA . '
                             SET usd_value = ?
                           WHERE usd_id = ? ';

            $this->db->queryPrepared($sqlUpdate, array($newBirthday, $row['usd_id']));
        }
    }

    /**
     * Refresh the demo announcement dates, keeping the welcome announcement newest.
     * @throws \Admidio\Infrastructure\Exception
     * @throws \Random\RandomException
     */
    public function updateAnnouncementDates(): void
    {
        $sql = 'SELECT ann_id, ann_uuid
                  FROM ' . TBL_ANNOUNCEMENTS;
        $statement = $this->db->queryPrepared($sql);

        $sqlUpdate = 'UPDATE ' . TBL_ANNOUNCEMENTS . '
                         SET ann_timestamp_create = ?
                       WHERE ann_id = ?';
        while ($announcement = $statement->fetch()) {
            $daysAgo = $announcement['ann_uuid'] === '934346cc-123c-4162-9506-86b07c6c08ce'
                ? 0
                : random_int(1, 15);
            $publishedAt = $this->addDaysToDateTime(DATETIME_NOW, $daysAgo, true);
            $this->db->queryPrepared($sqlUpdate, array($publishedAt, $announcement['ann_id']));
        }
    }

    /**
     * Date demo loans relative to the import day, preserving completed loan durations and open returns.
     * @throws \Admidio\Infrastructure\Exception
     * @throws \Random\RandomException
     */
    public function updateInventoryLoanDates(): void
    {
        $sql = 'SELECT inb_id, inb_borrow_date, inb_return_date
                  FROM ' . TBL_INVENTORY_ITEM_BORROW_DATA . '
                 WHERE inb_borrow_date IS NOT NULL';
        $loans = $this->db->queryPrepared($sql);
        $now = new DateTimeImmutable(DATETIME_NOW);
        $sqlUpdate = 'UPDATE ' . TBL_INVENTORY_ITEM_BORROW_DATA . '
                         SET inb_borrow_date = ?, inb_return_date = ?
                       WHERE inb_id = ?';
        while ($loan = $loans->fetch()) {
            $recentDate = $now->sub(new DateInterval('P' . random_int(1, 14) . 'D'));
            $borrowDate = $recentDate;
            $returnDate = null;
            if ($loan['inb_return_date'] !== null && $loan['inb_return_date'] !== '') {
                $originalBorrowDate = new DateTimeImmutable($loan['inb_borrow_date']);
                $originalReturnDate = new DateTimeImmutable($loan['inb_return_date']);
                $borrowDate = $recentDate->sub($originalBorrowDate->diff($originalReturnDate));
                $returnDate = $recentDate->format('Y-m-d H:i:s');
            }

            $this->db->queryPrepared($sqlUpdate, array(
                $borrowDate->format('Y-m-d H:i:s'),
                $returnDate,
                $loan['inb_id']
            ));
        }
    }

    /**
     * @throws \Admidio\Infrastructure\Exception
     * @throws \Random\RandomException
     */
    public function updateDateTimeField(string $tableName, string $columnName, int $minDaysLimit, int $maxDaysLimit, bool $pastPeriod = false): void
    {
        $sql = 'SELECT ' . $columnName . '
                  FROM ' . $tableName . '
                 WHERE ' . $columnName . ' IS NOT NULL ';

        $statement = $this->db->queryPrepared($sql);
        while ($row = $statement->fetch()) {
            $days = random_int($minDaysLimit, $maxDaysLimit);
            $newDateTime = $this->addDaysToDateTime(DATETIME_NOW, $days, $pastPeriod);

            $sqlUpdate = 'UPDATE ' . $tableName . '
                             SET ' . $columnName . ' = ?
                           WHERE ' . $columnName . ' = ? ';

            $this->db->queryPrepared($sqlUpdate, array($newDateTime, $row[$columnName]));
        }
    }

    /**
     * Move standalone demo events into the next 60 days and refresh the team training series.
     * @throws \Admidio\Infrastructure\Exception
     * @throws \Random\RandomException
     */
    public function updateEventDates(): void
    {
        $sql = 'SELECT dat_id, dat_begin, dat_end
                  FROM ' . TBL_EVENTS . '
                 WHERE dat_begin IS NOT NULL
                   AND dat_end IS NOT NULL
                   AND dat_evr_id IS NULL';
        $statement = $this->db->queryPrepared($sql);
        $sqlUpdate = 'UPDATE ' . TBL_EVENTS . '
                         SET dat_begin = ?, dat_end = ?
                       WHERE dat_id = ?';
        while ($row = $statement->fetch()) {
            $begin = new DateTimeImmutable($row['dat_begin']);
            $end = new DateTimeImmutable($row['dat_end']);
            $newBegin = new DateTimeImmutable(DATE_NOW . ' ' . $begin->format('H:i:s'));
            $newBegin = $newBegin->add(new DateInterval('P' . random_int(0, 60) . 'D'));
            $this->db->queryPrepared($sqlUpdate, array(
                $newBegin->format('Y-m-d H:i:s'),
                $newBegin->add($begin->diff($end))->format('Y-m-d H:i:s'),
                $row['dat_id']
            ));
        }

        $this->updateTeamTrainingDates();
    }

    /**
     * Refresh the weekly demo training from next Monday through the next three calendar months.
     * @throws \Admidio\Infrastructure\Exception
     */
    private function updateTeamTrainingDates(): void
    {
        $sql = 'SELECT evr_id, evr_dat_id_master, evr_timezone, dat_begin, dat_end
                  FROM ' . TBL_EVENT_RECURRENCES . '
                  JOIN ' . TBL_EVENTS . ' ON dat_id = evr_dat_id_master
                 WHERE evr_uuid = ?';
        $series = $this->db->queryPrepared($sql, array('9558d69e-ac5e-47cd-99d5-28f751bd9a40'))->fetch();
        if ($series === false) {
            return;
        }

        $timezone = new DateTimeZone($series['evr_timezone']);
        $today = new DateTimeImmutable(DATE_NOW, $timezone);
        $lastDayOfTargetMonth = $today->modify('last day of +3 months');
        $until = $lastDayOfTargetMonth->setDate(
            (int) $lastDayOfTargetMonth->format('Y'),
            (int) $lastDayOfTargetMonth->format('n'),
            min((int) $today->format('j'), (int) $lastDayOfTargetMonth->format('j'))
        )->setTime(23, 59, 59);

        $previousBegin = new DateTimeImmutable($series['dat_begin'], $timezone);
        $previousEnd = new DateTimeImmutable($series['dat_end'], $timezone);
        $begin = new DateTimeImmutable(
            $today->modify('next monday')->format('Y-m-d') . ' ' . $previousBegin->format('H:i:s'),
            $timezone
        );
        $end = $begin->add($previousBegin->diff($previousEnd));
        $rule = new EventRecurrenceRule(
            EventRecurrenceRule::FREQUENCY_WEEKLY,
            byDay: array('MO'),
            endType: EventRecurrenceRule::END_TYPE_UNTIL,
            until: $until
        );
        $occurrences = (new EventOccurrenceGenerator())->generate($begin, $end, $rule, $timezone);
        $generatedUntil = $occurrences[array_key_last($occurrences)]->getBegin()->format('Y-m-d H:i:s');

        $this->db->startTransaction();
        try {
            $sql = 'SELECT dat_id
                      FROM ' . TBL_EVENTS . '
                     WHERE dat_evr_id = ?
                     ORDER BY dat_recurrence_original_begin, dat_id';
            $eventIds = $this->db->queryPrepared($sql, array($series['evr_id']))->fetchAll(PDO::FETCH_COLUMN);
            $sqlUpdate = 'UPDATE ' . TBL_EVENTS . '
                             SET dat_begin = ?, dat_end = ?, dat_recurrence_original_begin = ?
                           WHERE dat_id = ?';
            $sqlInsert = 'INSERT INTO ' . TBL_EVENTS . '
                             (dat_uuid, dat_begin, dat_end, dat_recurrence_original_begin, dat_recurrence_status,
                              dat_cat_id, dat_evr_id, dat_headline, dat_description, dat_location, dat_country,
                              dat_usr_id_create, dat_timestamp_create)
                          SELECT ?, ?, ?, ?, \'generated\',
                                 dat_cat_id, dat_evr_id, dat_headline, dat_description, dat_location, dat_country,
                                 dat_usr_id_create, dat_timestamp_create
                            FROM ' . TBL_EVENTS . '
                           WHERE dat_id = ?';
            foreach ($occurrences as $index => $occurrence) {
                $occurrenceBegin = $occurrence->getBegin()->format('Y-m-d H:i:s');
                $occurrenceEnd = $occurrence->getEnd()->format('Y-m-d H:i:s');
                if (isset($eventIds[$index])) {
                    $this->db->queryPrepared($sqlUpdate, array(
                        $occurrenceBegin, $occurrenceEnd, $occurrenceBegin, $eventIds[$index]
                    ));
                } else {
                    $this->db->queryPrepared($sqlInsert, array(
                        Uuid::uuid4()->toString(), $occurrenceBegin, $occurrenceEnd, $occurrenceBegin, $series['evr_dat_id_master']
                    ));
                }
            }

            $surplusIds = array_slice($eventIds, count($occurrences));
            if ($surplusIds !== array()) {
                $sql = 'DELETE FROM ' . TBL_EVENTS . '
                              WHERE dat_id IN (' . Database::getQmForValues($surplusIds) . ')';
                $this->db->queryPrepared($sql, $surplusIds);
            }

            $sql = 'UPDATE ' . TBL_EVENT_RECURRENCES . '
                       SET evr_end_type = ?, evr_until = ?, evr_count = NULL, evr_generated_until = ?
                     WHERE evr_id = ?';
            $this->db->queryPrepared($sql, array($rule->getEndType(), $until->format('Y-m-d H:i:s'), $generatedUntil, $series['evr_id']));
            $this->db->endTransaction();
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }
    }
}
