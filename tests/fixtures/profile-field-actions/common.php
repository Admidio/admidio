<?php
/**
 * Supply a logged-in test administrator to the copied profile-field HTTP entry point.
 * The entry point, login check, CSRF validation, persistence and error handler remain production code.
 */

use Admidio\Organizations\Entity\Organization;
use Admidio\ProfileFields\ValueObjects\ProfileFields;
use Admidio\Session\Entity\Session;
use Admidio\Users\Entity\User;

$root = getenv('ADMIDIO_PROFILE_ACTIONS_ROOT');
chdir($root);
require $root . '/tests/bootstrap.php';
require_once $root . '/tests/env.php';
admidioTestLoadEnvironment();
TestEnvironment::validateTestEnvironment();
require $root . '/tests/bootstrap-admidio.php';

$gCurrentOrgId = (int)getenv('ADMIDIO_PROFILE_ACTIONS_ORG');
$gCurrentUserId = (int)getenv('ADMIDIO_PROFILE_ACTIONS_ADMIN');
$gCurrentOrganization = new Organization($gDb, $gCurrentOrgId);
$gSettingsManager = $gCurrentOrganization->getSettingsManager();
$gProfileFields = new ProfileFields($gDb, $gCurrentOrgId);
$gCurrentUser = new User($gDb, $gProfileFields, $gCurrentUserId);
$gValidLogin = true;
$gCurrentSession = new Session($gDb);
(new ReflectionProperty(Session::class, 'csrfToken'))->setValue($gCurrentSession, getenv('ADMIDIO_PROFILE_ACTIONS_CSRF'));

$purifierConfig = HTMLPurifier_Config::createDefault();
$purifierConfig->set('Cache.DefinitionImpl', null);
$gHtmlPurifierFilter = new HTMLPurifier($purifierConfig);
$gDebug = false;
