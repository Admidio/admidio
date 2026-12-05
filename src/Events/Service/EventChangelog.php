<?php
namespace Admidio\Events\Service;

use Admidio\Changelog\Service\ChangelogService;
use Admidio\Events\Entity\Event;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Users\Entity\User;

/**
 * The rules of the events module for the change history, so that the changelog itself does not
 * have to know them:
 *
 * - the participation comments of an event with comment privacy are hidden from users who may not
 *   manage that event, because the history of the memberships would otherwise reveal them.
 *
 * register() is called once per request and once by the command line bootstrap, like
 * SSOHooks::register().
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class EventChangelog
{
    /**
     * Register the rules of the events module with the change history.
     * @return void
     */
    public static function register(): void
    {
        ChangelogService::registerCallback('getVisibilityRestriction', 'members', array(self::class, 'getCommentRestriction'));
    }

    /**
     * The condition that hides the participation comments the user may not see, for the entries of
     * the members table. Administrators, event administrators and the leaders of the event role
     * may manage the event and see them, see Event::canManageEvent(). It is decided for the given
     * user, not for the current one, like every other visibility rule of the change history.
     * @param User $user The user who reads the change history.
     * @param User|null $subject The user whose history is shown, if any.
     * @return array{0:string,1:array<int,string>}|null Condition and parameters, or **null** if the
     *                                                  user may see every comment.
     * @throws Exception
     */
    public static function getCommentRestriction(User $user, ?User $subject = null): ?array
    {
        global $gDb, $gCurrentOrgId;

        // Roles are not scoped by organization, so the category has to be joined; otherwise an
        // event of another organization is read here and Event::readData() throws SYS_NO_RIGHTS.
        $hiddenRoleReferences = array();
        $eventRoles = $gDb->queryPrepared(
            'SELECT rol_id, rol_uuid FROM ' . TBL_ROLES . '
         INNER JOIN ' . TBL_CATEGORIES . ' ON cat_id = rol_cat_id
              WHERE rol_id IN (SELECT dat_rol_id FROM ' . TBL_EVENTS . ' WHERE dat_comment_privacy = true)
                AND (cat_org_id = ? OR cat_org_id IS NULL)',
            array($gCurrentOrgId)
        );
        while ($eventRole = $eventRoles->fetch()) {
            $event = new Event($gDb);
            $event->readDataByRoleId((int) $eventRole['rol_id']);
            if (!$event->canManageEvent($user)) {
                // Current entries use UUIDs; older entries may reference the numeric ID.
                $hiddenRoleReferences[] = (string) $eventRole['rol_id'];
                $hiddenRoleReferences[] = $eventRole['rol_uuid'];
            }
        }

        if ($hiddenRoleReferences === array()) {
            return null;
        }

        return array(
            "log_field <> 'mem_comment' OR log_related_id NOT IN (" . Database::getQmForValues($hiddenRoleReferences) . ')',
            $hiddenRoleReferences
        );
    }
}
