<?php

namespace Admidio\Tests\Integration\Organizations;

use Admidio\Infrastructure\Entity\Entity;
use Admidio\Organizations\Entity\Organization;
use Admidio\Organizations\Service\OrganizationService;
use Admidio\Preferences\Service\PreferenceDefinitions;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\FormPresenter;

/**
 * Tests setting up a sub-organization through the service that the organization module calls.
 */
class OrganizationServiceTest extends AdministratorTestCase
{
    use PermissionContext;

    /**
     * Submit the form for a new sub-organization while the given organization is the current one.
     *
     * @param int $parentId ID of the organization that becomes the parent.
     * @param string $shortName Short name of the new organization.
     * @return Organization The new organization, read back from the database.
     */
    private function createSubOrganization(int $parentId, string $shortName): Organization
    {
        $form = new FormPresenter('adm_new_sub_organization_form', 'modules/organizations.new.tpl');
        $form->addInput('adm_organization_short_name', 'Short name', '');
        $form->addInput('adm_organization_long_name', 'Name', '');
        $form->addInput('adm_organization_email', 'Email', '', array('type' => 'email'));
        $GLOBALS['gCurrentSession']->addFormObject($form);
        $_POST = array(
            'adm_csrf_token' => $form->getCsrfToken(),
            'adm_organization_short_name' => $shortName,
            'adm_organization_long_name' => 'Organization ' . $shortName,
            'adm_organization_email' => 'admin@example.org'
        );

        $this->withCurrentUser($GLOBALS['gCurrentUser'], $parentId, true, function (): void {
            (new OrganizationService())->create();
        });

        return new Organization($this->getDatabase(), $shortName);
    }

    /**
     * @testdox A sub-organization and its own sub-organization are set up with the default preferences
     */
    public function testNestedSubOrganizationsAreSetUp(): void
    {
        $previousSession = $GLOBALS['gCurrentSession'] ?? null;
        $previousProfileFields = $GLOBALS['gProfileFields'];
        $previousPost = $_POST;
        $previousLogging = (new \ReflectionProperty(Entity::class, 'loggingEnabled'))->getValue();
        $previousLongName = $_SESSION['organizationLongName'] ?? null;
        $cookieName = COOKIE_PREFIX . '_SESSION_ID';
        $previousCookie = $_COOKIE[$cookieName] ?? null;

        try {
            $_COOKIE[$cookieName] = 'organization-service-test';
            $GLOBALS['gCurrentSession'] = new Session($this->getDatabase());

            $parentId = (int)$GLOBALS['gCurrentOrgId'];
            foreach (array('SUB', 'SSUB') as $shortName) {
                $organization = $this->createSubOrganization($parentId, $shortName);
                $organizationId = (int)$organization->getValue('org_id');

                $this->assertGreaterThan(0, $organizationId);
                $this->assertSame($parentId, (int)$organization->getValue('org_org_id_parent'));

                $names = $this->getDatabase()->queryPrepared(
                    'SELECT prf_name FROM ' . TBL_PREFERENCES . ' WHERE prf_org_id = ?',
                    array($organizationId)
                )->fetchAll(\PDO::FETCH_COLUMN);
                $this->assertSame(array(), array_diff(array_keys(PreferenceDefinitions::defaults()), $names));

                $parentId = $organizationId;
            }
        } finally {
            $GLOBALS['gCurrentSession'] = $previousSession;
            $GLOBALS['gProfileFields'] = $previousProfileFields;
            $_POST = $previousPost;
            Entity::setLoggingEnabled($previousLogging);
            if ($previousLongName === null) {
                unset($_SESSION['organizationLongName']);
            } else {
                $_SESSION['organizationLongName'] = $previousLongName;
            }
            if ($previousCookie === null) {
                unset($_COOKIE[$cookieName]);
            } else {
                $_COOKIE[$cookieName] = $previousCookie;
            }
        }
    }
}
