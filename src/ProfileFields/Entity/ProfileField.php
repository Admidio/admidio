<?php
namespace Admidio\ProfileFields\Entity;

use Admidio\CategoryReport\Entity\CategoryReportColumn;
use Admidio\ProfileFields\Entity\SelectOptions;
use Admidio\Changelog\Entity\LogChanges;
use Admidio\Roles\Entity\ListColumns;
use Admidio\Users\Entity\UserData;
use Admidio\Categories\Entity\Category;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Image;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Entity\Entity;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\StringUtils;
use Admidio\Infrastructure\Utils\SecurityUtils;

/**
 * @brief Class manages access to database table adm_user_fields
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class ProfileField extends Entity
{
    public const MOVE_UP = 'UP';
    public const MOVE_DOWN = 'DOWN';

    const USER_FIELD_REQUIRED_INPUT_NO = 0;
    const USER_FIELD_REQUIRED_INPUT_YES = 1;
    const USER_FIELD_REQUIRED_INPUT_ONLY_REGISTRATION = 2;
    const USER_FIELD_REQUIRED_INPUT_NOT_REGISTRATION = 3;

    /**
     * @var bool|null Flag if the current user could view this user
     */
    protected ?bool $mViewUserField;
    /**
     * @var int|null Flag with the user id of which user the view property was saved
     */
    protected ?int $mViewUserFieldUserId;

    /**
     * Constructor that will create an object of a recordset of the table adm_user_fields.
     * If the id is set than the specific user field will be loaded.
     * @param Database $database Object of the class Database. This should be the default global object **$gDb**.
     * @param int $usfId The recordset of the user field with this id will be loaded. If id isn't set than an empty object of the table is created.
     * @throws Exception
     */
    public function __construct(Database $database, int $usfId = 0)
    {
        // read also data of assigned category
        $this->connectAdditionalTable(TBL_CATEGORIES, 'cat_id', 'usf_cat_id');

        parent::__construct($database, TBL_USER_FIELDS, 'usf', $usfId);
    }

    /**
     * @return string|null Returns the hook ID of this entity.
     * @see Entity::getHookId()
     */
    public function getHookId(): ?string
    {
        return 'profile_field';
    }

    /**
     * Load an existing profile field for administration in the current organization.
     * @param string $uuid UUID of the profile field to administer.
     * @throws Exception If the field does not exist or belongs to another organization.
     */
    public function readDataForAdministration(string $uuid): void
    {
        global $gCurrentOrgId;

        if (!$this->readDataByUuid($uuid)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $categoryOrgId = (int)$this->getValue('cat_org_id');
        if ($categoryOrgId !== 0 && $categoryOrgId !== (int)$gCurrentOrgId) {
            throw new Exception('SYS_NO_RIGHTS');
        }
    }

    /**
     * Additional to the parent method visible roles array and flag will be initialized.
     * @throws Exception
     */
    public function clear(): void
    {
        parent::clear();

        $this->mViewUserField = null;
        $this->mViewUserFieldUserId = null;
    }

    /**
     * Deletes the selected field and all references in other tables.
     * Also, the gap in sequence will be closed. After that the class will be initialized.
     * @return true true if no error occurred
     * @throws Exception
     */
    public function delete(): bool
    {
        global $gCurrentSession;

        if ($this->getValue('usf_system') == 1) {
            // System fields could not be deleted
            throw new Exception('Profile fields with the flag "system" could not be deleted.');
        }

        $this->db->startTransaction();

        // Deleting a profile field is one action of the user, so the field and every value that is
        // removed with it belong into one change set of the changelog.
        $previousChangeSet = LogChanges::startChangeSet();

        // close gap in sequence
        $sql = 'UPDATE ' . TBL_USER_FIELDS . '
                   SET usf_sequence = usf_sequence - 1
                 WHERE usf_cat_id   = ? -- $this->getValue(\'usf_cat_id\')
                   AND usf_sequence > ? -- $this->getValue(\'usf_sequence\')';
        $this->db->queryPrepared($sql, array((int)$this->getValue('usf_cat_id'), (int)$this->getValue('usf_sequence')));

        $usfId = (int)$this->getValue('usf_id');

        // close gap in sequence of saved lists
        $sql = 'SELECT lsc_lst_id, lsc_number
                  FROM ' . TBL_LIST_COLUMNS . '
                 WHERE lsc_usf_id = ? -- $usfId';
        $listsStatement = $this->db->queryPrepared($sql, array($usfId));

        while ($rowLst = $listsStatement->fetch()) {
            $sql = 'UPDATE ' . TBL_LIST_COLUMNS . '
                       SET lsc_number = lsc_number - 1
                     WHERE lsc_lst_id = ? -- $rowLst[\'lsc_lst_id\']
                       AND lsc_number > ? -- $rowLst[\'lsc_number\']';
            $this->db->queryPrepared($sql, array($rowLst['lsc_lst_id'], $rowLst['lsc_number']));
        }

        // delete all dependencies in other tables, except for the changelog (which needs to be audit proof)
        $this->deleteDependentRecords(
            new UserData($this->db),
            array('usd_id'),
            'usd_usf_id = ?',
            array($usfId)
        );

        $this->deleteDependentRecords(
            new ListColumns($this->db),
            array('lsc_id'),
            'lsc_usf_id = ?',
            array($usfId)
        );

        $this->deleteDependentRecords(
            new SelectOptions($this->db, $usfId),
            array('ufo_id'),
            'ufo_usf_id = ?',
            array($usfId)
        );

        $this->deleteDependentRecords(
            new CategoryReportColumn($this->db),
            array('crc_id'),
            'crc_usf_id = ?',
            array($usfId)
        );

        $return = parent::delete();

        LogChanges::endChangeSet($previousChangeSet);

        if (isset($gCurrentSession) && is_object($gCurrentSession)) {
            // all active users must renew their user data because the user field structure has been changed
            $gCurrentSession->reloadAllSessions();
        }

        $this->db->endTransaction();

        return $return;
    }

    /**
     * This recursive method creates from the parameter name a unique name that only have
     * capital letters followed by the next free number (index)
     * Example: 'Membership' => 'MEMBERSHIP_2'
     * @param string $name The name from which the unique name should be created
     * @param int $index The index of the name. Should be startet with 1
     * @return string Returns the unique name with capital letters and number
     * @throws Exception
     */
    private function getNewNameIntern(string $name, int $index): string
    {
        $newNameIntern = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', str_replace(' ', '_', $name)));

        if ($index > 1) {
            $newNameIntern = $newNameIntern . '_' . $index;
        }

        $sql = 'SELECT usf_id
                  FROM ' . TBL_USER_FIELDS . '
                 WHERE UPPER(usf_name_intern) = UPPER(?) -- $newNameIntern';
        $userFieldsStatement = $this->db->queryPrepared($sql, array($newNameIntern));

        if ($userFieldsStatement->rowCount() > 0) {
            ++$index;
            $newNameIntern = $this->getNewNameIntern($name, $index);
        }

        return $newNameIntern;
    }

    /**
     * Returns the configured regular expression with PCRE delimiters, or null if none is configured.
     * @throws Exception
     */
    public function getRegularExpressionPattern(): ?string
    {
        $regex = $this->getValue('usf_regex');
        if ($regex === '') {
            return null;
        }

        foreach (str_split('/+#äüö@§%&=°µ|<>') as $delimiter) {
            if (!str_contains($regex, $delimiter)) {
                return $delimiter . $regex . $delimiter;
            }
        }

        return '/' . $regex . '/';
    }

    /**
     * Get the value of a column of the database table.
     * If the value was manipulated before with **setValue** than the manipulated value is returned.
     * @param string $columnName The name of the database column whose value should be read
     * @param string $format For column **ufo_usf_options** the following format is accepted:
     *                           * **database** returns database value of **ufo_usf_options** without any transformations
     *                           * **text** extract only text from **ufo_usf_options**, image infos will be ignored
     *                           * For date or timestamp columns the format should be the date/time format e.g. **d.m.Y = '02.04.2011'**
     * @param bool $withObsoleteEnries If set to **false** then the obsolete entries of the profile field will not be considered.
     * @return mixed Returns the value of the database column.
     *               If the value was manipulated before with **setValue** than the manipulated value is returned.
     * @throws Exception
     */
    public function getValue(string $columnName, string $format = '', bool $withObsoleteEnries = true): mixed
    {
        if ($columnName === 'usf_description') {
            if (!isset($this->dbColumns['usf_description'])) {
                $value = '';
            } elseif ($format === 'database') {
                $value = html_entity_decode(StringUtils::strStripTags($this->dbColumns['usf_description']), ENT_QUOTES, 'UTF-8');
            } else {
                $value = $this->dbColumns['usf_description'];
            }
        } elseif ($columnName === 'usf_name_intern') {
            // internal name should be read with no conversion
            $value = parent::getValue($columnName, 'database');
        } elseif ($columnName === 'ufo_usf_options') {
            // if value is a list of options then return the options as array
            $options = new SelectOptions($this->db, (int)$this->dbColumns['usf_id']);
            $value = $options->getAllOptions($withObsoleteEnries);
        } else {
            $value = parent::getValue($columnName, $format);
        }

        if ((is_array($value) && empty($value)) || (!is_array($value) && $value === null)) {
            return '';
        }

        if ($format !== 'database') {
            switch ($columnName) {
                case 'usf_description': // fallthrough
                case 'usf_name': // fallthrough
                case 'cat_name':
                    // if text is a translation-id then translate it
                    $value = Language::translateIfTranslationStrId($value);

                    break;
                case 'ufo_usf_options':
                    if ($this->dbColumns['usf_type'] === 'DROPDOWN' ||  $this->dbColumns['usf_type'] === 'DROPDOWN_MULTISELECT' || $this->dbColumns['usf_type'] === 'RADIO_BUTTON') {
                        $arrOptionValuesWithKeys = array(); // array with list values and keys that represents the internal value
                        $arrOptions = $value;

                        foreach ($arrOptions as &$option) {
                            if ($this->dbColumns['usf_type'] === 'RADIO_BUTTON') {
                                // if value is bootstrap icon or icon separated from text
                                if (Image::isBootstrapIcon($option['value']) || str_contains($option['value'], '|')) {
                                    // if there is bootstrap icon and text separated by | then explode them
                                    if (str_contains($option['value'], '|')) {
                                        list($optionValueImage, $optionValueText) = explode('|', $option['value']);
                                    } else {
                                        $optionValueImage = $option['value'];
                                        $optionValueText = $this->getValue('usf_name', 'database');
                                    }

                                    // if text is a translation-id then translate it
                                    $optionValueText = Language::translateIfTranslationStrId($optionValueText);

                                    if ($format === 'html') {
                                        $option['value'] = Image::getIconHtml($optionValueImage, $optionValueText) . ' ' . SecurityUtils::encodeHTML($optionValueText);
                                    } else {
                                        // if no image is wanted then return the text part or only the position of the entry
                                        if (str_contains($option['value'], '|')) {
                                            $option['value'] = $optionValueText;
                                        } else {
                                            $option['value'] = $option['id'];
                                        }
                                    }
                                }
                            }

                            // if text is a translation-id then translate it
                            $option['value'] = Language::translateIfTranslationStrId($option['value']);

                            // save values in new array that starts with key = 1
                            $arrOptionValuesWithKeys[$option['id']] = $option['value'];
                        }
                        unset($option);
                        $value = $arrOptionValuesWithKeys;
                    }

                    break;
                case 'usf_icon':
                    // if value is bootstrap icon then show image
                    $value = '<i class="bi bi-' . $value . '"></i>';

                    break;
                default:
                    // do nothing
            }
        }

        return $value;
    }

    /**
     * Checks if a profile field must have a value. This check is done against the configuration of that
     * profile field. It is possible that the input is always required or only in a registration form or only in
     * the own profile. Another case is always a required value except within a registration form.
     * @param int $userId Optional the ID of the user for which the required profile field should be checked.
     * @param bool $registration Set to **true** if the check should be done for a registration form. The default is **false**
     * @return bool Returns true if the profile field has a required input.
     * @throws Exception
     */
    public function hasRequiredInput(int $userId = 0, bool $registration = false): bool
    {
        global $gCurrentUserId;

        $requiredInput = (int)$this->getValue('usf_required_input');

        if ($requiredInput === ProfileField::USER_FIELD_REQUIRED_INPUT_YES) {
            return true;
        } elseif ($requiredInput === ProfileField::USER_FIELD_REQUIRED_INPUT_ONLY_REGISTRATION) {
            if ($userId === $gCurrentUserId || $registration) {
                return true;
            }
        } elseif ($requiredInput === ProfileField::USER_FIELD_REQUIRED_INPUT_NOT_REGISTRATION && !$registration) {
            return true;
        }

        return false;
    }

    /**
     * This method checks if the current user is allowed to view this profile field. Therefore,
     * the visibility of the category is checked. This method will not check the context if
     * the user is allowed to view the field because he has the right to edit the profile.
     * @return bool Return true if the current user is allowed to view this profile field
     * @throws Exception
     */
    public function isVisible(): ?bool
    {
        global $gCurrentUserId, $gCurrentUser;

        if ($this->mViewUserField === null || $this->mViewUserFieldUserId !== $gCurrentUserId) {
            $this->mViewUserFieldUserId = $gCurrentUserId;

            // check if the current user could view the category of the profile field
            $this->mViewUserField = in_array((int)$this->getValue('cat_id'), $gCurrentUser->getAllVisibleCategories('USF'), true);
        }

        return $this->mViewUserField;
    }

    /**
     * Profile field will change the sequence one step up or one step down.
     * @param string $mode mode if the profile field move up or down, values are ProfileField::MOVE_UP, ProfileField::MOVE_DOWN
     * @return bool Return true if the sequence of the category could be changed, otherwise false.
     * @throws Exception
     */
    public function moveSequence(string $mode): bool
    {
        $usfSequence = (int)$this->getValue('usf_sequence');
        $usfCatId = (int)$this->getValue('usf_cat_id');
        $sql = 'UPDATE ' . TBL_USER_FIELDS . '
                   SET usf_sequence = ? -- $usfSequence
                 WHERE usf_cat_id   = ? -- $usfCatId
                   AND usf_sequence = ? -- $usfSequence -/+ 1';

        // profile field will get one number lower and therefore move a position up in the list
        if ($mode === self::MOVE_UP) {
            $newSequence = $usfSequence - 1;
        } // profile field will get one number higher and therefore move a position down in the list
        elseif ($mode === self::MOVE_DOWN) {
            $newSequence = $usfSequence + 1;
        }

        // update the existing entry with the sequence of the field that should get the new sequence
        $this->db->queryPrepared($sql, array($usfSequence, $usfCatId, $newSequence));

        $this->setValue('usf_sequence', $newSequence);
        return $this->save();
    }

    /**
     * Profile field will change the complete sequence.
     * @param array $sequence the new sequence of profile fields (field IDs)
     * @return bool Return true if the sequence of the category could be changed, otherwise false.
     * @throws Exception
     */
    public function setSequence(array $sequence): bool
    {
        $usfCatId = $this->getValue('usf_cat_id');
        $usfUuid = $this->getValue('usf_uuid');

        $sql = 'UPDATE ' . TBL_USER_FIELDS . '
                   SET usf_sequence = ? -- new order sequence
                 WHERE usf_uuid     = ? -- field ID;
                   AND usf_cat_id   = ? -- $usfCatId;
            ';

        $newSequence = -1;
        foreach ($sequence as $pos => $id) {
            if ($id == $usfUuid) {
                // Store position for later update
                $newSequence = $pos + 1;
            } else {
                $this->db->queryPrepared($sql, array($pos + 1, $id, $usfCatId));
            }
        }

        if ($newSequence > 0) {
            $this->setValue('usf_sequence', $newSequence);
        }
        return $this->save();
    }

    /**
     * Save all changed columns of the recordset in table of database. Therefore, the class remembers if it's
     * a new record or if only an update is necessary. The update statement will only update
     * the changed columns. If the table has columns for creator or editor than these column
     * with their timestamp will be updated.
     * For new records the name intern will be set per default.
     * @param bool $updateFingerPrint Default **true**. Will update the creator or editor of the recordset if table has columns like **usr_id_create** or **usr_id_changed**
     * @return bool If an update or insert into the database was done then return true, otherwise false.
     * @throws Exception
     */
    public function save(bool $updateFingerPrint = true): bool
    {
        global $gCurrentSession, $gCurrentUser;

        // only administrators can edit profile fields
        if (!$gCurrentUser->isAdministrator() && !$this->saveChangesWithoutRights) {
            throw new Exception('Profile field could not be saved because only administrators are allowed to edit profile fields.');
            // => EXIT
        }

        $fieldsChanged = $this->columnsValueChanged;

        $checkName = $this->isNewRecord() || $this->columnsInfos['usf_name']['changed'] || $this->columnsInfos['usf_cat_id']['changed'];
        $ownsTransaction = $checkName && !$this->db->isInTransaction();
        if ($ownsTransaction) {
            $this->db->startTransaction();
        }

        try {
            if ($checkName) {
                $this->assertNameAvailableInCategory();
            }
            if ($this->newRecord && $this->getValue('usf_name_intern') === '') {
                $this->setValue('usf_name_intern', $this->getNewNameIntern($this->getValue('usf_name', 'database'), 1));
            }
            $returnValue = parent::save($updateFingerPrint);
            if ($ownsTransaction) {
                $this->db->endTransaction();
            }
        } catch (\Throwable $exception) {
            if ($ownsTransaction) {
                $this->db->rollback();
            }
            throw $exception;
        }

        if ($fieldsChanged && isset($gCurrentSession)) {
            // all active users must renew their user data because the user field structure has been changed
            $gCurrentSession->reloadAllSessions();
        }

        return $returnValue;
    }

    /**
     * Reject a profile field label already used by another field in the destination category.
     * The category lock serializes name checks with other saves targeting that category.
     * @throws Exception
     */
    private function assertNameAvailableInCategory(): void
    {
        $categoryId = (int)$this->getValue('usf_cat_id');
        $this->db->queryPrepared(
            'SELECT cat_id FROM ' . TBL_CATEGORIES . ' WHERE cat_id = ? FOR UPDATE',
            array($categoryId)
        )->closeCursor();

        // Compare both labels as translated plain text, before HTML escaping for display.
        $name = StringUtils::strToUpper(Language::translateIfTranslationStrId($this->getValue('usf_name', 'database')));
        $statement = $this->db->queryPrepared(
            'SELECT usf_name FROM ' . TBL_USER_FIELDS . ' WHERE usf_cat_id = ? AND usf_id <> ? FOR UPDATE',
            array($categoryId, (int)$this->getValue('usf_id'))
        );
        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $existingName) {
            if (StringUtils::strToUpper(Language::translateIfTranslationStrId($existingName)) === $name) {
                throw new Exception('ORG_FIELD_EXIST');
            }
        }
    }

    /**
     * Set a new value for a column of the database table.
     * The value is only saved in the object. You must call the method **save** to store the new value to the database
     * @param string $columnName The name of the database column whose value should get a new value
     * @param mixed $newValue The new value that should be stored in the database field
     * @param bool $checkValue The value will be checked if it's valid. If set to **false** than the value will not be checked.
     * @return bool Returns **true** if the value is stored in the current object and **false** if a check failed
     * @throws Exception
     */
    public function setValue(string $columnName, mixed $newValue, bool $checkValue = true): bool
    {
        global $gL10n;

        if ($newValue !== parent::getValue($columnName)) {
            if ($checkValue) {
                if ($columnName === 'usf_description') {
                    // don't check value because it contains expected html tags
                    $checkValue = false;
                } elseif ($columnName === 'usf_default_value' && is_array($newValue)) {
                    // if default value is an array (for multiselect) then convert it to a string for database storage
                    $newValue = implode(',', $newValue);
                } elseif ($columnName === 'usf_cat_id') {
                    $category = new Category($this->db);
                    if (is_int($newValue)) {
                        if (!$category->readDataById($newValue)) {
                            throw new Exception('No Category with the given id ' . $newValue . ' was found in the database.');
                        }
                    } else {
                        if (!$category->readDataByUuid($newValue)) {
                            throw new Exception('No Category with the given uuid ' . $newValue . ' was found in the database.');
                        }
                        $newValue = $category->getValue('cat_id');
                    }
                } elseif ($columnName === 'usf_icon' && $newValue !== '') {
                    // check if bootstrap icon syntax is used
                    if (preg_match('/[^a-z0-9-]/', $newValue)) {
                        throw new Exception('SYS_INVALID_ICON_NAME');
                    }
                } elseif ($columnName === 'usf_url' && $newValue !== '') {
                    $newValue = admFuncCheckUrl($newValue);

                    if ($newValue === false) {
                        throw new Exception('SYS_URL_INVALID_CHAR', array($gL10n->get('SYS_URL')));
                    }
                }

                // name, category and type couldn't be edited if it's a system field
                if (in_array($columnName, array('usf_cat_id', 'usf_type', 'usf_name'), true) && (int)$this->getValue('usf_system') === 1) {
                    throw new Exception('The user field ' . $this->getValue('usf_name_intern') . ' as a system field. You could
                        not change the category, type or name.');
                }
            }

            if ($columnName === 'usf_cat_id' && (int)$this->getValue($columnName) !== (int)$newValue) {
                // first determine the highest sequence number of the category
                $sql = 'SELECT COUNT(*) AS count
                          FROM ' . TBL_USER_FIELDS . '
                         WHERE usf_cat_id = ? -- $newValue';
                $pdoStatement = $this->db->queryPrepared($sql, array($newValue));

                $this->setValue('usf_sequence', $pdoStatement->fetchColumn() + 1);
            }

            return parent::setValue($columnName, $newValue, $checkValue);
        }
        return false;
    }

    /**
     * Set the values of the options of a dropdown, radio button or multiselect field.
     * The values are stored in the database and the sequence of the options is updated.
     * @param array $newValues Array with new values for the options. The key is the option ID and the value is an array with the new values.
     * @return bool Returns true if the values could be saved, otherwise false.
     * @throws Exception
     */
    public function setSelectOptions(array $newValues): bool
    {
        return (new SelectOptions($this->db, (int)$this->getValue('usf_id')))->setOptionValues($newValues);
    }
}
