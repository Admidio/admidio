<?php
namespace Admidio\ProfileFields\Service;

use Admidio\Categories\Entity\Category;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Database;
use Admidio\ProfileFields\Entity\ProfileField;

/**
 * @brief Class with methods to display the module pages.
 *
 * This class adds some functions that are used in the menu module to keep the
 * code easy to read and short
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class ProfileFieldService
{
    protected ProfileField $profileFieldRessource;
    protected Database $db;
    protected string $UUID;

    /**
     * Initialize a new profile field or load an existing one for administration.
     * @param Database $database Object of the class Database. This should be the default global object **$gDb**.
     * @param string $profileFieldUUID UUID of the existing profile field to administer, or an empty string for a new field.
     * @throws Exception
     */
    public function __construct(Database $database, string $profileFieldUUID = '')
    {
        $this->db = $database;
        $this->profileFieldRessource = new ProfileField($database);
        $this->UUID = $profileFieldUUID;

        if ($profileFieldUUID !== '') {
            $this->profileFieldRessource->readDataForAdministration($profileFieldUUID);
        }
    }

    /**
     * Delete the current profile field form into the database.
     * @throws Exception
     */
    public function delete()
    {
        $this->profileFieldRessource->delete();
    }

    /**
     * Save data from the profile field form into the database.
     * @throws Exception
     */
    public function save()
    {
        global $gCurrentSession;

        // Swap input, because the field name is different from the dialog
        if (isset($_POST['usf_hidden'])) {
            $_POST['usf_hidden'] = 0;
        } else {
            $_POST['usf_hidden'] = 1;
        }

        // check form field input and sanitized it from malicious content
        $profileFieldsEditForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
        $formValues = $profileFieldsEditForm->validate($_POST);

        $this->saveData($formValues);
    }

    /**
     * Save validated profile field data after checking category access and the default value.
     *
     * @param array $formValues Validated profile field values.
     * @throws Exception
     */
    public function saveData(array $formValues): void
    {
        global $gCurrentOrgId;

        $categoryId = (int)$this->profileFieldRessource->getValue('usf_cat_id');
        if (array_key_exists('usf_cat_id', $formValues)) {
            $category = new Category($this->db);
            $categoryReference = $formValues['usf_cat_id'];
            $categoryFound = is_int($categoryReference)
                ? $category->readDataById($categoryReference)
                : (is_string($categoryReference) && $category->readDataByUuid($categoryReference));

            if (!$categoryFound || $category->getValue('cat_type') !== 'USF') {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }

            $categoryOrgId = (int)$category->getValue('cat_org_id');
            if ($categoryOrgId !== 0 && $categoryOrgId !== (int)$gCurrentOrgId) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            $categoryId = (int)$category->getValue('cat_id');
        }

        // lastname and firstname must always be mandatory fields and visible in registration dialog
        if ($this->profileFieldRessource->getValue('usf_name_intern') === 'LAST_NAME'
            || $this->profileFieldRessource->getValue('usf_name_intern') === 'FIRST_NAME') {
            $formValues['usf_required_input'] = 1;
            $formValues['usf_registration'] = 1;
        }

        // email must always be visible in registration dialog
        if ($this->profileFieldRessource->getValue('usf_name_intern') === 'EMAIL') {
            $formValues['usf_registration'] = 1;
        }

        if (isset($formValues['usf_name'])
            && $this->profileFieldRessource->getValue('usf_name') !== $formValues['usf_name']) {
            // See if the field already exists
            $sql = 'SELECT COUNT(*) AS count
                  FROM ' . TBL_USER_FIELDS . '
                 WHERE usf_name   = ? -- $formValues[\'usf_name\']
                   AND usf_cat_id = ? -- $categoryId
                   AND usf_uuid  <> ? -- $this->UUID';
            $pdoStatement = $this->db->queryPrepared($sql, array($formValues['usf_name'], $categoryId, $this->UUID));

            if ($pdoStatement->fetchColumn() > 0) {
                throw new Exception('ORG_FIELD_EXIST');
            }
        }

        // write form values in user field object
        foreach ($formValues as $key => $value) {
            if (str_starts_with($key, 'usf_')) {
                $this->profileFieldRessource->setValue($key, $value);
            } elseif (str_starts_with($key, 'ufo_')) {
                // if the key starts with 'ufo_' then it is a user field option,
                // and we save it in the user field options table
                $options = array_map(function ($item) {
                    if ($item['obsolete'] === '') {
                        $item['obsolete'] = '0';
                    }
                    return $item;
                }, $value);
            }
        }

        $defaultValue = $this->profileFieldRessource->getValue('usf_default_value');
        $pattern = $this->profileFieldRessource->getRegularExpressionPattern();
        if ($defaultValue !== '' && $pattern !== null && @preg_match($pattern, $defaultValue) !== 1) {
            throw new Exception('SYS_DEFAULT_VALUE_INVALID_REGEX');
        }

        $this->profileFieldRessource->save();

        // safe the field options after the new field has been saved
        if (isset($options) && is_array($options)) {
            $this->profileFieldRessource->setSelectOptions($options);
        }
    }
}
