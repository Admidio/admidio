<?php
namespace Admidio\Events\Service;

use Admidio\Changelog\Service\ChangelogService;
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
     * the members table. Administrators, the leaders of the event role and users who may edit the
     * event see them, as in Event::canManageEvent(); the rule is evaluated in one query instead of
     * reading every private event. Every user keeps seeing the history of their own comments, which
     * the participation form shows them anyway. It is decided for the given user, not for the
     * current one, like every other visibility rule of the change history.
     * @param User $user The user who reads the change history.
     * @param User|null $subject The user whose history is shown, if any. Not needed by this rule.
     * @return array{0:string,1:array<int,string|int>}|null Condition and parameters, or **null** if
     *                                                      the user may see every comment.
     * @throws Exception
     */
    public static function getCommentRestriction(User $user, ?User $subject = null): ?array
    {
        global $gDb, $gCurrentOrgId, $gCurrentOrganization;

        if ($user->isAdministrator()) {
            return null;
        }

        $userId = (int) $user->getValue('usr_id');

        // Event::isEditable(): a child organization may not edit the events of all organizations
        $editableOrganizationSql = $gCurrentOrganization->isChildOrganization()
            ? 'COALESCE(cat_org_id, 0) = ?'
            : '(cat_org_id = ? OR cat_org_id IS NULL)';

        // private events of this organization whose role the user does not lead
        $sql = 'SELECT rol_id, rol_uuid
                  FROM ' . TBL_EVENTS . '
            INNER JOIN ' . TBL_ROLES . ' ON rol_id = dat_rol_id
            INNER JOIN ' . TBL_CATEGORIES . ' ON cat_id = dat_cat_id
                 WHERE dat_comment_privacy = true
                   AND (cat_org_id = ? OR cat_org_id IS NULL)
                   AND NOT EXISTS (SELECT 1 FROM ' . TBL_MEMBERS . '
                                    WHERE mem_rol_id = dat_rol_id
                                      AND mem_usr_id = ?
                                      AND mem_leader = true
                                      AND mem_begin <= ?
                                      AND mem_end    > ?)';
        $params = array($gCurrentOrgId, $userId, DATE_NOW, DATE_NOW);

        // ... and that the user may not edit
        if ($user->isAdministratorEvents()) {
            $sql .= ' AND NOT ' . $editableOrganizationSql;
            $params[] = $gCurrentOrgId;
        } else {
            $categoryIds = $user->getAllEditableCategories('EVT');
            if ($categoryIds !== array()) {
                $sql .= ' AND NOT (' . $editableOrganizationSql . '
                              AND COALESCE(dat_usr_id_create, 0) = ?
                              AND dat_cat_id IN (' . Database::getQmForValues($categoryIds) . '))';
                $params = array_merge($params, array($gCurrentOrgId, $userId), $categoryIds);
            }
        }

        $hiddenRoleReferences = array();
        foreach ($gDb->queryPrepared($sql, $params)->fetchAll() as $eventRole) {
            // Current entries use UUIDs; older entries may reference the numeric ID.
            $hiddenRoleReferences[] = (string) $eventRole['rol_id'];
            $hiddenRoleReferences[] = (string) $eventRole['rol_uuid'];
        }

        if ($hiddenRoleReferences === array()) {
            return null;
        }

        return array(
            "log_field <> 'mem_comment' OR log_record_uuid = ? OR log_related_id NOT IN ("
                . Database::getQmForValues($hiddenRoleReferences) . ')',
            array_merge(array((string) $user->getValue('usr_uuid')), $hiddenRoleReferences)
        );
    }
}
