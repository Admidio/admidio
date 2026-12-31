<?php
namespace Admidio\UI\Presenter;

use Admidio\Infrastructure\Exception;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Presenter\PagePresenter;
use Admidio\Changelog\Service\ChangelogService;

/**
 * @brief Class with methods to display the module pages.
 *
 * This class adds some functions that are used in the organization module to keep the
 * code easy to read and short
 *
 * **Code example**
 * ```
 * // generate html output with available registrations
 * $page = new OrganizationPresenter('adm_organization', $headline);
 * $page->createEditForm();
 * $page->show();
 * ```
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class OrganizationPresenter extends PagePresenter
{
    /**
     * Show the organization form with the current parent and authorized destinations for leaf organizations.
     * @throws Exception
     */
    public function createEditForm()
    {
        global $gL10n, $gCurrentOrganization, $gDb, $gCurrentOrgId, $gCurrentSession;

        $this->setHtmlID('adm_organization_edit');
        $this->setHeadline($gL10n->get('SYS_ORGANIZATION'));

        $this->addJavascript('
            $("#adm_button_save").hide();

            $("input").on("input", function() {
                $("#adm_button_save").show("slow");
            })
            $("select").on("input", function() {
                $("#adm_button_save").show("slow");
            })
        ', true);

        // show link to view profile field change history
        ChangelogService::displayHistoryButton($this, 'organizations', 'organizations');

        // show form
        $formOrganization = new FormPresenter(
            'adm_organization_edit_form',
            'modules/organizations.edit.tpl',
            SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/organizations.php', array('mode' => 'save')),
            $this
        );
        $formOrganization->addInput(
            'org_shortname',
            $gL10n->get('SYS_NAME_ABBREVIATION'),
            $gCurrentOrganization->getValue('org_shortname'),
            array('property' => FormPresenter::FIELD_DISABLED, 'class' => 'form-control-small')
        );
        $formOrganization->addInput(
            'org_longname',
            $gL10n->get('SYS_NAME'),
            $gCurrentOrganization->getValue('org_longname'),
            array('maxLength' => 255, 'property' => FormPresenter::FIELD_REQUIRED)
        );
        $formOrganization->addInput(
            'org_homepage',
            $gL10n->get('SYS_WEBSITE'),
            $gCurrentOrganization->getValue('org_homepage'),
            array('maxLength' => 255, 'property' => FormPresenter::FIELD_REQUIRED)
        );
        $formOrganization->addInput(
            'org_email_administrator',
            $gL10n->get('SYS_EMAIL_ADMINISTRATOR'),
            $gCurrentOrganization->getValue('org_email_administrator'),
            array('type' => 'email', 'property' => FormPresenter::FIELD_REQUIRED, 'maxLength' => 254)
        );

        if ($gCurrentOrganization->countAllRecords() > 1) {
            $hasChildren = $gCurrentOrganization->isParentOrganization();
            $this->addParentSelector($formOrganization, $hasChildren);

            $formOrganization->addCheckbox(
                'org_show_org_select',
                $gL10n->get('SYS_SHOW_ORGANIZATION_SELECT'),
                $gCurrentOrganization->getValue('org_show_org_select'),
                array('helpTextId' => 'SYS_SHOW_ORGANIZATION_SELECT_DESC')
            );
            if (!$gCurrentOrganization->isChildOrganization() && $hasChildren) {
                $formOrganization->addCheckbox(
                    'org_suborg_use_same_members',
                    $gL10n->get('ORG_ENABLE_SUBORGANIZATION_USE_SAME_MEMBERS'),
                    $gCurrentOrganization->getValue('org_suborg_use_same_members'),
                    array('helpTextId' => 'ORG_ENABLE_SUBORGANIZATION_USE_SAME_MEMBERS_DESC')
                );
            }
        }
        $formOrganization->addSubmitButton(
            'adm_button_save',
            $gL10n->get('SYS_SAVE'),
            array('icon' => 'bi-check-lg', 'class' => 'offset-sm-3')
        );

        // create list with all subordinate organizations of the current organization
        $sql = 'SELECT org.* FROM ' . TBL_ORGANIZATIONS . ' org
                 WHERE org_org_id_parent = ? /* $gCurrentOrgId */';
        $queryParameters = array($gCurrentOrgId);
        $organizations = $gDb->getArrayFromSql($sql, $queryParameters);
        $this->assignSmartyVariable('organizationsList', $organizations);

        $formOrganization->addToHtmlPage();
        $gCurrentSession->addFormObject($formOrganization);
    }

    /**
     * Add the assigned parent and eligible destinations, allowing a legacy leaf root to stay a root.
     * @param FormPresenter $formOrganization Organization edit form receiving the parent selector.
     * @param bool $hasChildren Whether the current organization has children and therefore cannot move.
     * @throws Exception
     */
    private function addParentSelector(FormPresenter $formOrganization, bool $hasChildren): void
    {
        global $gCurrentOrganization, $gCurrentOrgId, $gCurrentUser, $gDb, $gL10n;

        $parentId = (int)$gCurrentOrganization->getValue('org_org_id_parent');
        if ($parentId === 0 && $hasChildren) {
            return;
        }

        $statement = $gDb->queryPrepared(
            'SELECT org_id, org_longname
               FROM ' . TBL_ORGANIZATIONS . '
              WHERE org_id <> ?
           ORDER BY org_longname, org_shortname',
            array($gCurrentOrgId)
        );
        $destinations = array();
        while ($row = $statement->fetch()) {
            $organizationId = (int)$row['org_id'];
            if ($organizationId === $parentId || (!$hasChildren && $gCurrentUser->isAdminOfOrganization($organizationId))) {
                $destinations[$organizationId] = (string)$row['org_longname'];
            }
        }
        if ($destinations === array()) {
            return;
        }

        $formOrganization->addSelectBox(
            'org_org_id_parent',
            $gL10n->get('SYS_PARENT_ORGANIZATION'),
            $destinations,
            array(
                'defaultValue' => $parentId > 0 ? $parentId : '',
                'helpTextId' => 'SYS_PARENT_ORGANIZATION_DESC',
                'property' => $hasChildren ? FormPresenter::FIELD_DISABLED
                    : ($parentId > 0 ? FormPresenter::FIELD_REQUIRED : FormPresenter::FIELD_DEFAULT),
                'showContextDependentFirstEntry' => false,
                'firstEntry' => $parentId === 0 ? array('', $gL10n->get('SYS_NONE')) : ''
            )
        );
    }

    /**
     * Create the data for a form to add a new sub-organization to the current organization.
     * @throws Exception
     */
    public function createSubOrganizationForm()
    {
        global $gL10n, $gCurrentSession;

        $form = new FormPresenter(
            'adm_new_sub_organization_form',
            'modules/organizations.new.tpl',
            SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/organizations.php', array('mode' => 'create')),
            $this
        );
        $form->addInput(
            'adm_organization_short_name',
            $gL10n->get('SYS_NAME_ABBREVIATION'),
            '',
            array('maxLength' => 10, 'property' => FormPresenter::FIELD_REQUIRED, 'class' => 'form-control-small')
        );
        $form->addInput(
            'adm_organization_long_name',
            $gL10n->get('SYS_NAME'),
            '',
            array('maxLength' => 255, 'property' => FormPresenter::FIELD_REQUIRED)
        );
        $form->addInput(
            'adm_organization_email',
            $gL10n->get('SYS_EMAIL_ADMINISTRATOR'),
            '',
            array('type' => 'email', 'maxLength' => 254, 'property' => FormPresenter::FIELD_REQUIRED)
        );
        $form->addSubmitButton(
            'adm_button_forward',
            $gL10n->get('INS_SET_UP_ORGANIZATION'),
            array('icon' => 'bi-wrench', 'class' => 'offset-sm-3')
        );

        $form->addToHtmlPage();
        $gCurrentSession->addFormObject($form);
    }
}
