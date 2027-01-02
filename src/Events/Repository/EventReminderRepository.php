<?php
namespace Admidio\Events\Repository;

use Admidio\Events\ValueObject\Participants;
use Admidio\Infrastructure\Database;

/**
 * Read and write the persisted event reminder state.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class EventReminderRepository
{
    private Database $database;

    /**
     * @param Database $database Database connection of the current organization.
     */
    public function __construct(Database $database)
    {
        $this->database = $database;
    }

    /**
     * Return the future events of the current organization whose reminder window is open and that
     * are not cancelled.
     *
     * Events in global event categories (cat_org_id IS NULL) are visible in every organization and
     * are therefore included as well. A global event can be inspected by more than one organization's
     * maintenance run; the reminder timestamp on the event prevents duplicate mails.
     *
     * @return array<int,int> IDs of the due events.
     * @throws \Admidio\Infrastructure\Exception
     */
    public function getDueEventIds(): array
    {
        global $gCurrentOrgId;

        // Reminders are configured in whole days, so the window ends after the complete calendar
        // day N days before the event. Using dat_begin directly keeps idx_dat_begin usable.
        $dueEnd = $this->dueWindowEndSql();

        $sql = 'SELECT dat_id
                  FROM ' . TBL_EVENTS . ' ev
            INNER JOIN ' . TBL_CATEGORIES . ' cat ON cat.cat_id = ev.dat_cat_id
                 WHERE (cat.cat_org_id = ? OR cat.cat_org_id IS NULL)
                   AND ev.dat_begin > ?
                   AND ev.dat_begin < ' . $dueEnd . '
                   AND ev.dat_reminder_days > 0
                   AND ev.dat_reminder_sent IS NULL
                   AND (ev.dat_recurrence_status IS NULL OR ev.dat_recurrence_status <> ?)
              ORDER BY ev.dat_begin';

        return array_map(
            'intval',
            $this->database->queryPrepared(
                $sql,
                array((int) $gCurrentOrgId, DATETIME_NOW, DATETIME_NOW, 'cancelled')
            )->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * Return the users that should receive a reminder for the event.
     *
     * The recipients are the members of the authorized participation roles plus the members of the
     * event role with state INVITED or TENTATIVE. Users with state ATTENDING or REFUSED are excluded.
     * Only valid users and valid roles are returned. Authorized roles must belong to the current
     * organization or to a global category, and the event role must belong to the current
     * organization. The caller resolves the email addresses through Email::addRecipientsByUser(), so
     * mail_send_to_all_addresses and address validation apply.
     *
     * @param int $eventRoleId Role of the event participants in the current organization.
     * @param array<int,int> $authorizedRoleIds Roles that are allowed to participate.
     * @return array<int,array{usr_id:int,usr_uuid:string}> Recipient IDs and UUIDs ordered by user ID.
     * @throws \Admidio\Infrastructure\Exception
     */
    public function getRecipientUsers(int $eventRoleId, array $authorizedRoleIds): array
    {
        global $gCurrentOrgId;

        $authorizedCondition = '1 = 0';
        $queryParams = array();

        if (count($authorizedRoleIds) > 0) {
            $placeholders = implode(',', array_fill(0, count($authorizedRoleIds), '?'));
            $authorizedCondition = 'mem.mem_rol_id IN (' . $placeholders . ')';
            foreach ($authorizedRoleIds as $roleId) {
                $queryParams[] = (int) $roleId;
            }
        }

        $sql = 'SELECT DISTINCT usr_id, usr_uuid
                  FROM ' . TBL_USERS . ' usr
                 WHERE usr.usr_valid = true
                   AND (
                       EXISTS (
                           SELECT 1
                             FROM ' . TBL_MEMBERS . ' mem
                       INNER JOIN ' . TBL_ROLES . ' rol ON rol.rol_id = mem.mem_rol_id
                       INNER JOIN ' . TBL_CATEGORIES . ' rol_cat ON rol_cat.cat_id = rol.rol_cat_id
                            WHERE mem.mem_usr_id = usr.usr_id
                              AND rol.rol_valid = true
                              AND (rol_cat.cat_org_id = ? OR rol_cat.cat_org_id IS NULL)
                              AND ' . $authorizedCondition . '
                              AND mem.mem_begin <= ?
                              AND mem.mem_end > ?
                       )
                       OR EXISTS (
                           SELECT 1
                             FROM ' . TBL_MEMBERS . ' mem_event
                       INNER JOIN ' . TBL_ROLES . ' rol_event ON rol_event.rol_id = mem_event.mem_rol_id
                       INNER JOIN ' . TBL_CATEGORIES . ' rol_event_cat ON rol_event_cat.cat_id = rol_event.rol_cat_id
                            WHERE mem_event.mem_usr_id = usr.usr_id
                              AND rol_event.rol_valid = true
                              AND rol_event_cat.cat_org_id = ?
                              AND mem_event.mem_rol_id = ?
                              AND mem_event.mem_begin <= ?
                              AND mem_event.mem_end > ?
                              AND (mem_event.mem_approved IS NULL OR mem_event.mem_approved IN (?, ?))
                       )
                   )
                   AND NOT EXISTS (
                       SELECT 1
                         FROM ' . TBL_MEMBERS . ' mem_no
                        WHERE mem_no.mem_usr_id = usr.usr_id
                          AND mem_no.mem_rol_id = ?
                          AND mem_no.mem_begin <= ?
                          AND mem_no.mem_end > ?
                          AND mem_no.mem_approved IN (?, ?)
                   )
              ORDER BY usr_id';

        array_unshift($queryParams, (int) $gCurrentOrgId);
        $queryParams[] = DATETIME_NOW;
        $queryParams[] = DATETIME_NOW;
        $queryParams[] = (int) $gCurrentOrgId;
        $queryParams[] = $eventRoleId;
        $queryParams[] = DATETIME_NOW;
        $queryParams[] = DATETIME_NOW;
        $queryParams[] = Participants::STATE_INVITED;
        $queryParams[] = Participants::STATE_TENTATIVE;
        $queryParams[] = $eventRoleId;
        $queryParams[] = DATETIME_NOW;
        $queryParams[] = DATETIME_NOW;
        $queryParams[] = Participants::STATE_ATTENDING;
        $queryParams[] = Participants::STATE_REFUSED;

        $rows = $this->database->queryPrepared($sql, $queryParams)->fetchAll();
        return array_map(
            static fn(array $row): array => array(
                'usr_id' => (int) $row['usr_id'],
                'usr_uuid' => (string) $row['usr_uuid']
            ),
            $rows
        );
    }

    /**
     * Atomically claim the reminder for one event.
     *
     * The timestamp is only written while the event is still due, has reminder days enabled, is
     * not cancelled and has not been reminded yet. This is the event-level equivalent of the old
     * per-recipient claim: two maintenance runs or a maintenance run and a request cannot start
     * the same event twice, and a concurrently cancelled or rescheduled event cannot be claimed.
     *
     * @param int $eventId Event ID.
     * @param string $claimedAt Timestamp written to dat_reminder_sent.
     * @return bool true if this process claimed the event, false if it was already reminded or is no longer due.
     * @throws \Admidio\Infrastructure\Exception
     */
    public function claimEvent(int $eventId, string $claimedAt): bool
    {
        return $this->database->queryPrepared(
            'UPDATE ' . TBL_EVENTS . '
                SET dat_reminder_sent = ?
              WHERE dat_id = ?
                AND dat_reminder_sent IS NULL
                AND dat_reminder_days > 0
                AND dat_begin > ?
                AND dat_begin < ' . $this->dueWindowEndSql() . '
                AND (dat_recurrence_status IS NULL OR dat_recurrence_status <> ?)',
            array($claimedAt, $eventId, DATETIME_NOW, DATETIME_NOW, 'cancelled')
        )->rowCount() === 1;
    }

    /**
     * Return whether the event still satisfies all conditions for a due reminder.
     *
     * Used after claiming an event to catch concurrent cancellation, rescheduling or disabling
     * before any mail is sent.
     *
     * @param int $eventId Event ID.
     * @return bool true if the event is still due for the current organization.
     * @throws \Admidio\Infrastructure\Exception
     */
    public function isEventStillDue(int $eventId): bool
    {
        global $gCurrentOrgId;

        $sql = 'SELECT 1
                  FROM ' . TBL_EVENTS . ' ev
            INNER JOIN ' . TBL_CATEGORIES . ' cat ON cat.cat_id = ev.dat_cat_id
                 WHERE ev.dat_id = ?
                   AND (cat.cat_org_id = ? OR cat.cat_org_id IS NULL)
                   AND ev.dat_reminder_days > 0
                   AND ev.dat_begin > ?
                   AND ev.dat_begin < ' . $this->dueWindowEndSql() . '
                   AND (ev.dat_recurrence_status IS NULL OR ev.dat_recurrence_status <> ?)';

        return $this->database->queryPrepared(
            $sql,
            array($eventId, (int) $gCurrentOrgId, DATETIME_NOW, DATETIME_NOW, 'cancelled')
        )->fetchColumn() !== false;
    }

    /**
     * Release an event claim that has not sent any mail yet.
     *
     * The timestamp guard avoids releasing a claim that another process wrote after this run.
     *
     * @param int $eventId Event ID.
     * @param string $claimedAt Timestamp written by claimEvent().
     * @throws \Admidio\Infrastructure\Exception
     */
    public function releaseEvent(int $eventId, string $claimedAt): void
    {
        $this->database->queryPrepared(
            'UPDATE ' . TBL_EVENTS . '
                SET dat_reminder_sent = NULL
              WHERE dat_id = ?
                AND dat_reminder_sent = ?',
            array($eventId, $claimedAt)
        );
    }

    /**
     * Clear the reminder state of one event after its start or reminder days changed.
     *
     * @param int $eventId Event ID.
     * @throws \Admidio\Infrastructure\Exception
     */
    public function resetForEvent(int $eventId): void
    {
        $this->database->queryPrepared(
            'UPDATE ' . TBL_EVENTS . ' SET dat_reminder_sent = NULL WHERE dat_id = ?',
            array($eventId)
        );
    }

    /**
     * Return the exclusive upper bound for the due window as SQL expression with one parameter.
     *
     * The expression is the midnight after the calendar day N days before the event, so an event
     * at 23:59:59 on the due day is still included and an event at 00:00:00 on the next day is not.
     *
     * @return string SQL expression containing one placeholder for the current date.
     */
    private function dueWindowEndSql(): string
    {
        return DB_TYPE === Database::PDO_ENGINE_PGSQL
            ? 'CAST(? AS date) + CAST(dat_reminder_days AS integer) + 1'
            : 'DATE_ADD(DATE(?), INTERVAL dat_reminder_days DAY) + INTERVAL 1 DAY';
    }

}
