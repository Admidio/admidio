<?php
namespace Admidio\SSO\Entity;

use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Entity\Entity;
use Admidio\Roles\Entity\Membership;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Roles\Entity\Role;
use Admidio\SSO\Service\SSORoleScope;
use Admidio\Users\Entity\User;



class SSOClient extends Entity 
{
    /**
     * @var RolesRights|null Object with all roles that haver permission for the current client
     */
    protected ?RolesRights $rolesAccess;
    protected string $ssoType = '';

    public function __construct(Database $database, string $type, ?string $tableName, string $columnPrefix, $client_id = null) {
        $this->ssoType = $type;
        if (is_numeric($client_id)) {
            parent::__construct($database, $tableName, $columnPrefix, $client_id);
        } else {
            parent::__construct($database, $tableName, $columnPrefix);
            if (!empty($client_id)) {
                $this->readDataByColumns([$this->columnPrefix . '_client_id' => $client_id]);
            }  else {
                // Set default values for clock skew, assertion lifetime and included fields
                $defaultMapping = array(
                    'username' => 'usr_login_name',
                    'fullname' => 'fullname',
                    'email' => 'EMAIL',
                    'roles' => 'roles'
                );
                $this->dbColumns[$this->columnPrefix . '_field_mapping'] = json_encode($defaultMapping, JSON_THROW_ON_ERROR);
                // Use setValue() so this default participates in Entity change tracking for new clients.
                // A login name can be changed and then names a different person to the client,
                // so a new client starts with the identifier that never changes.
                $this->setValue($this->columnPrefix . '_userid_field', 'usr_uuid');
            }
        }
    }

    public function getIdentifier(): string {
        return $this->getValue($this->columnPrefix . '_client_id')??'';
    }

    public function getName(): string {
        return $this->getValue($this->columnPrefix . '_client_name')??'';
    }

    public function save(bool $updateFingerPrint = true): bool
    {
        if ($this->isNewRecord()) {
            // new clients get the current organization assigned
            $this->setValue($this->columnPrefix . '_org_id', $GLOBALS['gCurrentOrgId']);
        }

        return parent::save($updateFingerPrint);
    }

    /**
     * Deletes the selected record of the table and all references in other tables.
     * @return bool **true** if no error occurred
     * @throws Exception
     */
    public function delete(): bool
    {
        // delete all roles assignments that have the right to login to this client
        if (!empty($this->rolesAccess)) {
            $this->rolesAccess->delete();
        }
        return parent::delete();
    }

    /**
     * Enables/disables the selected record of the table and all references in other tables.
     * @throws Exception
     */
    public function enable(bool $enabled = true)
    {
        $this->setValue($this->columnPrefix . '_enabled', $enabled);
    }

    /**
     * Returns whether the client is enabled or not.
     * @return bool Whether the client is enabled
     */
    public function isEnabled(): bool
    {
        return $this->getValue($this->columnPrefix . '_enabled');
    }

   /**
     * Add all roles of the array to the current SAML/OIDC client. 
     * @param array<int,int> $rolesArray Array with all role IDs that should be added.
     * @throws Exception
     */
    public function addRolesOnClient(array $rolesArray)
    {
        $this->editRolesOnClient('add', $rolesArray);
    }
    /**
     * Remove all roles of the array from the current SAML/OIDC client.
     * @param array<int,int> $rolesArray Array with all role IDs that should be removed.
     * @throws Exception
     */
    public function removeRolesOnClient(array $rolesArray)
    {
        $this->editRolesOnClient('remove', $rolesArray);
    }
    /**
     * Add all roles of the array to the permitted login roles. 
     * @param string $mode "mode" could be "add" or "remove"
     * @param array<int,int> $rolesArray
     * @throws Exception
     */
    private function editRolesOnClient(string $mode, array $rolesArray)
    {
        if (count($rolesArray) === 0) {
            return;
        }
        if (empty($this->rolesAccess)) {
            return;
        }

        if ($mode === 'add') {
            $this->rolesAccess->addRoles($rolesArray);
        } else {
            $this->rolesAccess->removeRoles($rolesArray);
        }
    }

    /**
     * Returns an array with all role IDs that have access rights to log in to the SAML/OIDC client.
     * @return array<int,int> Returns an array with all role ids that have login rights to the SAML client.
     */
    public function getAccessRolesIds(): array
    {
        if (!empty($this->rolesAccess)) {
            return $this->rolesAccess->getRolesIds();
        } else {
            return array();
        }
    }

    /**
     * Returns an array with all role names that have access rights to log in to the SAML client.
     * @return array<int,int> Returns an array with all role names that have login rights to the SAML client.
     */
    public function getAccessRolesNames(): array
    {
        if (empty($this->rolesAccess)) {
            return array();
        } else {
            return $this->rolesAccess->getRolesNames();
        }
    }

    /**
     * Returns the User/Profile field that is used by the particular client to identify users.
     * @return string
     */
    public function getUserIdField(): string
    {
        return $this->getValue($this->columnPrefix . '_userid_field')??'';
    }

    /**
     * Returns an associative array with all selected user fields (internal names) to be submitted to the client / Service Provider upon successful login.
     * The keys are the SAML field names, the values are the Admidio fields. This means, that the same Admidio field can be used for multiple SAML attributes.
     * @return array<string,string> Returns an array with all selected user field names that are sent to the SAML client. The keys are the SAML field names, the values are the Admidio fields.
     */
    public function getFieldMapping(): array
    {
        $fields = $this->getValue($this->columnPrefix . '_field_mapping', 'database'); // Read the raw string from the database, so html tags don't get replaced!
        $mapping = json_decode($fields ?? '', true);
        if (empty($mapping)) {
            return array();
        } else {
            unset($mapping['*']);
            return $mapping;
        }
    }

    /**
     * Returns whether all available Admidio profile fiels shall be submitted to the SAML client, too, with the internal field name as attribute name.
     * @return bool Returns **true** if all available Admidio profile fields shall be submitted to the SAML client, too, with the internal field name as attribute name.
     */
    public function getFieldMappingCatchall(): bool
    {
        $fields = $this->getValue($this->columnPrefix . '_field_mapping', 'database')??''; // Read the raw string from the database, so html tags don't get replaced!
        $mapping = json_decode($fields, true);
        if (empty($mapping)) {
            return false;
        } else {
            return $mapping['*']??false;
        }
    }

    /**
     * Sets the selected user fields to be sent to SAML clients upon login
     */
    public function setFieldMapping($fields, $catchall = false)
    {
        $fields['*'] = $catchall;
        $this->setValue($this->columnPrefix . '_field_mapping', json_encode($fields));
    }

    /**
     * Returns all role mappings, grouped by the role name that is sent to the client / Service Provider.
     * The same Admidio role can be mapped to several client roles, and several Admidio roles can be
     * mapped to the same client role, so each entry holds a list of Admidio role IDs. A negative ID
     * maps the leaders of that role instead of its members.
     * @return array<string,array<int,int>> Returns the client role names as keys, each with the list of Admidio role IDs mapped to it.
     */
    public function getRoleMapping(): array
    {
        $mapping = array();
        foreach ($this->getRoleMappingList() as list($clientRole, $roleId)) {
            $mapping[$clientRole][] = $roleId;
        }
        return $mapping;
    }

    /**
     * Returns the role mappings as a flat list of [client role name, Admidio role ID] pairs, in the
     * configured order. In contrast to getRoleMapping() every single assignment stays a separate
     * entry, which is what the edit form needs to render one row per assignment.
     * @return array<int,array{0:string,1:int}> Returns a list of [client role name, Admidio role ID] pairs.
     */
    public function getRoleMappingList(): array
    {
        $roles = $this->getValue($this->columnPrefix . '_role_mapping', 'database'); // Read the raw string from the database, so html tags don't get replaced!
        if (empty($roles)) {
            return array();
        }
        $mapping = json_decode($roles, true);
        if (empty($mapping) || !is_array($mapping)) {
            return array();
        }
        unset($mapping['*']);

        $list = array();
        foreach ($mapping as $clientRole => $roleIds) {
            // Mappings stored before several Admidio roles per client role were supported hold a
            // single role ID instead of a list.
            if (!is_array($roleIds)) {
                $roleIds = array($roleIds);
            }
            foreach ($roleIds as $roleId) {
                $list[] = array((string) $clientRole, (int) $roleId);
            }
        }
        return $list;
    }

    /**
     * Returns whether all available Admidio profile fiels shall be submitted to the SAML client, too, with the internal role name as attribute name.
     * @return bool Returns **true** if all available Admidio profile roles shall be submitted to the SAML client, too, with the internal role name as attribute name.
     */
    public function getRoleMappingCatchall(): bool
    {
        $roles = $this->getValue($this->columnPrefix . '_role_mapping', 'database')??''; // Read the raw string from the database, so html tags don't get replaced!
        $mapping = json_decode($roles, true);
        if (empty($mapping)) {
            return false;
        } else {
            return $mapping['*']??false;
        }
    }

    /**
     * Sets the selected user roles to be sent to SAML clients upon login
     * @param array<int,array{0:string,1:int|string}> $roles List of [client role name, Admidio role ID] pairs.
     *                                                       The same client role name may be used more than once.
     * @param bool $catchall
     */
    public function setRoleMapping(array $roles, bool $catchall = false)
    {
        $mapping = array();
        foreach ($roles as list($clientRole, $roleId)) {
            $mapping[(string) $clientRole][] = (int) $roleId;
        }
        $mapping['*'] = $catchall;
        $this->setValue($this->columnPrefix . '_role_mapping', json_encode($mapping));
    }

    /**
     * Returns the role names that are sent to the client for the user: the client roles that the
     * user's memberships are mapped to and, if the catch-all is set, the Admidio names of all other
     * roles of the client's organization.
     * @param User $user User whose roles are sent to the client.
     * @return array<int,string> The role names, each only once.
     * @throws Exception
     */
    public function getMappedRoleMemberships(User $user): array
    {
        $mapping = $this->getRoleMapping();
        $includeAll = $this->getRoleMappingCatchall();
        $ownRoleIds = array_map('intval', $user->getRoleMemberships());

        $mappedRoles = array();
        // Loop through all roles of the user. If it is part of the mapping, or catchall is set, append it to the attribute
        foreach ($this->getRoleMembershipsForClient($user) as $roleId => $isLeader) {
            $rolesFound = array();
            $rolesLeaderFound = array();
            foreach ($mapping as $clientRole => $mappedRoleIds) {
                if (in_array($roleId, $mappedRoleIds, true)) {
                    $rolesFound[] = $clientRole;
                }
                if ($isLeader && in_array(-$roleId, $mappedRoleIds, true)) {
                    $rolesLeaderFound[] = $clientRole;
                }
            }
            $mappedRoles = array_merge($mappedRoles, $rolesFound, $rolesLeaderFound);

            // The catchall applies only to "normal" group memberships. Role leaderships are not implicitly
            // added, only when they are explicitly mapped to a particular role. Roles that a related
            // organization shares are only sent when they are mapped explicitly.
            if (empty($rolesFound) && $includeAll && in_array($roleId, $ownRoleIds, true)) {
                // CATCHALL: Add role with its admidio role name
                $role = new Role($this->db, $roleId);
                $mappedRoles[] = $role->getValue('rol_name');
            }
        }
        // Several Admidio roles can be mapped to the same client role, so the same name can be
        // collected more than once. The client expects each role only once.
        return array_values(array_unique($mappedRoles));
    }

    /**
     * Checks if a user has access rights to the client.
     *
     * The user is normally the one who is logged in, but the access right also has to be judged
     * for a user who is not present in the request: when a role membership ends, the tokens that
     * this right justified are revoked for the affected user.
     *
     * @param User|null $user User to judge, by default the currently logged-in user.
     * @return bool Return **true** if the user has access rights to the client
     * @throws Exception
     */
   public function hasAccessRight(?User $user = null): bool
    {
        global $gCurrentUser;

        if ($user === null) {
            $user = $gCurrentUser;
        }

        if (empty($this->rolesAccess) || empty($this->rolesAccess->getRolesIds())) {
            return true;
        } else {
            // NOTE: Administrators are deliberately NOT admitted here. An earlier version let every administrator
            // pass (`|| $user->isAdministrator()`, since the first SAML version, without a recorded reason). That
            // made the access roles meaningless for administrators and kept their tokens alive when they lost
            // the role. A client without access roles is open to everybody (see above); one with roles admits
            // exactly the members of those roles. Existing setups where an administrator relied on the bypass
            // have to add the administrator to one of the roles.
            return $this->rolesAccess->hasRight(array_keys($this->getRoleMembershipsForClient($user)));
        }
    }

    /**
     * Returns the roles of the user that count for this client, each with the information whether
     * the user leads it. These are the memberships in roles of the organization the user object is
     * read for, which is the organization of the client. In addition, the memberships in roles of
     * related organizations count, if the client names these roles in its role mapping or its access
     * roles and the organization still shares its roles (see SSORoleScope).
     * @param User $user User whose memberships are read.
     * @return array<int,bool> Role IDs as keys, **true** as value if the user is a leader of the role.
     * @throws Exception
     */
    protected function getRoleMembershipsForClient(User $user): array
    {
        $memberships = array();
        foreach ($user->getRoleMemberships() as $roleId) {
            $memberships[(int) $roleId] = $user->isLeaderOfRole((int) $roleId);
        }

        $configuredRoleIds = array_map('abs', array_column($this->getRoleMappingList(), 1));
        if (!empty($this->rolesAccess)) {
            $configuredRoleIds = array_merge($configuredRoleIds, array_map('intval', $this->rolesAccess->getRolesIds()));
        }
        $configuredRoleIds = array_values(array_diff(array_unique($configuredRoleIds), array_keys($memberships)));
        if (count($configuredRoleIds) === 0) {
            return $memberships;
        }

        $organizationId = (int) ($this->getValue($this->columnPrefix . '_org_id') ?: $GLOBALS['gCurrentOrgId']);
        $sharedRoleIds = (new SSORoleScope($this->db, $organizationId))->filterAllowedRoleIds($configuredRoleIds);
        if (count($sharedRoleIds) === 0) {
            return $memberships;
        }

        $validMembership = Membership::getSqlValidCondition();
        $sql = 'SELECT mem_rol_id, mem_leader
                  FROM ' . TBL_MEMBERS . '
            INNER JOIN ' . TBL_ROLES . '
                    ON rol_id = mem_rol_id
                 WHERE mem_usr_id = ? -- $user->getValue(\'usr_id\')
                   AND rol_valid  = true
                   AND ' . $validMembership['sql'] . '
                   AND mem_rol_id IN (' . Database::getQmForValues($sharedRoleIds) . ')';
        $statement = $this->db->queryPrepared(
            $sql,
            array_merge(array((int) $user->getValue('usr_id')), $validMembership['params'], $sharedRoleIds)
        );
        while ($row = $statement->fetch()) {
            $roleId = (int) $row['mem_rol_id'];
            $memberships[$roleId] = ($memberships[$roleId] ?? false) || (bool) $row['mem_leader'];
        }

        return $memberships;
    }

    /**
     * Reads a record out of the table in database selected by the conditions of the param **$sqlWhereCondition** out of the table.
     * If the sql find more than one record the method returns **false**.
     * Per default all columns of the default table will be read and stored in the object.
     * @param string $sqlWhereCondition Conditions for the table to select one record
     * @param array<int,mixed> $queryParams The query params for the prepared statement
     * @return bool Returns **true** if one record is found
     * @throws Exception
     * @see Entity#readDataByUuid
     * @see Entity#readDataByColumns
     * @see Entity#readDataById
     */
    protected function readData(string $sqlWhereCondition, array $queryParams = array()): bool
    {
        if (parent::readData($sqlWhereCondition, $queryParams)) {
            $clientId = (int)$this->getValue($this->columnPrefix . '_id');
            $this->rolesAccess = new RolesRights($this->db, 'sso_' . $this->ssoType . '_access', $clientId);
            return true;
        }
        return false;
    }

    public function readDatabyEntityId(string $entityId): bool
    {
        return $this->readDataByColumns([$this->columnPrefix . '_client_id' => $entityId]);
    }

    /**
     * Return a human-readable representation of this client.
     * 
     * @return string The readable representation of the record (can also be a translatable identifier)
     */
    public function readableName(): string
    {
        return $this->filterReadableName($this->dbColumns[$this->columnPrefix . '_client_name']??'');
    }



    /**
     * Retrieve the list of database fields that are ignored for the changelog.
     * In addition to the default ignored columns, don't log fot_views
     *
     * @return array Returns the list of database columns to be ignored for logging.
     */
    public function getIgnoredLogColumns(): array
    {
        return array_merge(parent::getIgnoredLogColumns(),
        ($this->newRecord)?[$this->columnPrefix.'_client_name']:[]);
    }
}
