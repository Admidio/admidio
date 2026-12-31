<?php
namespace Admidio\SSO\Service;

use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Organizations\Entity\Organization;
use Admidio\Preferences\ValueObject\SettingsManager;

/**
 * Decides which roles a single sign-on client may offer, map and send.
 *
 * A client belongs to one organization. Its role mapping and its access roles may only refer to
 * roles of that organization, so that the administrator of one organization can neither see the
 * roles of another organization nor have their memberships sent to a client.
 *
 * The parent organization and the child organizations may share their roles with the clients of
 * this organization. That is decided by the organization that owns the roles, with the setting
 * **sso_share_roles_with_related_orgs**. An organization without such a relationship is never included.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class SSORoleScope
{
    /**
     * @var Database Database connection that is used for the role queries.
     */
    private Database $db;
    /**
     * @var int Organization the single sign-on client belongs to.
     */
    private int $organizationId;
    /**
     * @var array<int,int>|null Organizations whose roles the clients may use, once they have been read.
     */
    private ?array $organizationIds = null;

    /**
     * Create the role scope of the clients of one organization.
     * @param Database $database Database connection that is used for the role queries.
     * @param int $organizationId ID of the organization the single sign-on client belongs to.
     */
    public function __construct(Database $database, int $organizationId)
    {
        $this->db = $database;
        $this->organizationId = $organizationId;
    }

    /**
     * Returns the IDs of all organizations whose roles the clients of this organization may use:
     * the organization of the client, and the parent and child organizations that share their roles.
     * @return array<int,int> Organization IDs, the organization of the client always first.
     * @throws Exception
     */
    public function getOrganizationIds(): array
    {
        if ($this->organizationIds === null) {
            $this->organizationIds = array($this->organizationId);

            $organization = new Organization($this->db, $this->organizationId);
            if (!$organization->isNewRecord()) {
                foreach (array_keys($organization->getOrganizationsInRelationship()) as $relatedOrganizationId) {
                    $settings = new SettingsManager($this->db, (int) $relatedOrganizationId);
                    // An organization that has not stored the setting yet does not share its roles.
                    if ($settings->has('sso_share_roles_with_related_orgs')
                        && $settings->getBool('sso_share_roles_with_related_orgs')) {
                        $this->organizationIds[] = (int) $relatedOrganizationId;
                    }
                }
            }
        }

        return $this->organizationIds;
    }

    /**
     * Returns all roles that can be selected in the role mapping and the access roles of a client.
     * System roles and the participant roles of events are not offered.
     * @return array<int,array{rol_id:int,rol_name:string,org_shortname:string,cat_name:string}> The roles, sorted by category and name.
     * @throws Exception
     */
    public function getAvailableRoles(): array
    {
        $organizationIds = $this->getOrganizationIds();
        $sql = 'SELECT rol_id, rol_name, org_shortname, cat_name
                  FROM ' . TBL_ROLES . '
            INNER JOIN ' . TBL_CATEGORIES . '
                    ON cat_id = rol_cat_id
            INNER JOIN ' . TBL_ORGANIZATIONS . '
                    ON org_id = cat_org_id
                 WHERE rol_valid  = true
                   AND rol_system = false
                   AND cat_name_intern <> \'EVENTS\'
                   AND cat_org_id IN (' . Database::getQmForValues($organizationIds) . ')
              ORDER BY cat_name, rol_name';
        $statement = $this->db->queryPrepared($sql, $organizationIds);

        $roles = array();
        while ($row = $statement->fetch()) {
            $roles[] = array(
                'rol_id' => (int) $row['rol_id'],
                'rol_name' => (string) $row['rol_name'],
                'org_shortname' => (string) $row['org_shortname'],
                'cat_name' => (string) $row['cat_name']
            );
        }
        return $roles;
    }

    /**
     * Returns the role IDs of the list that the client may use. A negative ID stands for the
     * leaders of the role and is judged by its role.
     * @param array<int,int|string> $roleIds Role IDs as they are stored in the role mapping or the access roles.
     * @return array<int,int> The allowed role IDs, in their original order and with their sign.
     * @throws Exception
     */
    public function filterAllowedRoleIds(array $roleIds): array
    {
        $roleIds = array_map('intval', $roleIds);
        $baseIds = array_values(array_unique(array_filter(array_map('abs', $roleIds))));
        if (count($baseIds) === 0) {
            return array();
        }

        $organizationIds = $this->getOrganizationIds();
        $sql = 'SELECT rol_id
                  FROM ' . TBL_ROLES . '
            INNER JOIN ' . TBL_CATEGORIES . '
                    ON cat_id = rol_cat_id
                 WHERE rol_id IN (' . Database::getQmForValues($baseIds) . ')
                   AND (  cat_org_id IN (' . Database::getQmForValues($organizationIds) . ')
                       OR cat_org_id IS NULL )';
        $statement = $this->db->queryPrepared($sql, array_merge($baseIds, $organizationIds));
        $allowedIds = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN, 0));

        return array_values(array_filter($roleIds, function (int $roleId) use ($allowedIds) {
            return in_array(abs($roleId), $allowedIds, true);
        }));
    }

    /**
     * Returns the entries of a role mapping whose Admidio role the client may use.
     * @param array<int,array{0:string,1:int}> $roleMapping Role mapping as [client role name, Admidio role ID] pairs, see SSOClient::getRoleMappingList().
     * @return array<int,array{0:string,1:int}> The allowed entries, in their original order.
     * @throws Exception
     */
    public function filterRoleMapping(array $roleMapping): array
    {
        $allowedIds = $this->filterAllowedRoleIds(array_column($roleMapping, 1));
        return array_values(array_filter($roleMapping, function (array $entry) use ($allowedIds) {
            return in_array((int) $entry[1], $allowedIds, true);
        }));
    }

    /**
     * Make sure that all role IDs of the list may be used by the client.
     * @param array<int,int|string> $roleIds Role IDs as they are stored in the role mapping or the access roles.
     * @throws Exception SYS_SSO_ROLE_NOT_AVAILABLE if one of the roles belongs to an organization the client may not use.
     */
    public function assertRoleIdsAllowed(array $roleIds): void
    {
        $roleIds = array_map('intval', $roleIds);
        if (count($this->filterAllowedRoleIds($roleIds)) !== count(array_filter($roleIds))) {
            throw new Exception('SYS_SSO_ROLE_NOT_AVAILABLE');
        }
    }
}
