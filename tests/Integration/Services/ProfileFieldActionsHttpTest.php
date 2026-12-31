<?php

namespace Admidio\Tests\Integration\Services;

use Admidio\Categories\Entity\Category;
use Admidio\Organizations\Entity\Organization;
use Admidio\ProfileFields\Entity\ProfileField;
use Admidio\ProfileFields\Entity\SelectOptions;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\AdministratorTestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Verify profile-field administration through the HTTP module with a real test database.
 */
class ProfileFieldActionsHttpTest extends AdministratorTestCase
{
    /**
     * Allow local actions and return JSON errors for foreign fields and invalid CSRF tokens.
     */
    public function testProfileFieldActionsRespectOrganizationScope(): void
    {
        global $gCurrentOrgId, $gCurrentUserId, $gL10n;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $foreignOrgId = $fixture->createAndSaveOrganization('Other profile organization', 'profileorg', (int)$gCurrentOrgId)['org_id'];
        $localCategory = $fixture->createAndSaveCategory('Local profile fields', 'USF', (int)$gCurrentOrgId);
        $foreignCategory = $fixture->createAndSaveCategory('Foreign profile fields', 'USF', $foreignOrgId);
        $local = $this->createField($localCategory['cat_id'], 'Local dropdown');
        $localNext = $this->createField($localCategory['cat_id'], 'Next local dropdown');
        $foreign = $this->createField($foreignCategory['cat_id'], 'Foreign dropdown');
        $foreignNext = $this->createField($foreignCategory['cat_id'], 'Next foreign dropdown');
        // The HTTP server has a separate connection and must see these fixtures.
        $db->endTransaction();

        $directory = sys_get_temp_dir() . '/admidio-profile-http-' . bin2hex(random_bytes(8));
        $server = null;
        try {
            $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
            if ($socket === false) {
                throw new RuntimeException('Cannot bind HTTP test server: ' . $errorMessage);
            }
            $address = stream_socket_get_name($socket, false);
            fclose($socket);

            mkdir($directory, 0700);
            mkdir($directory . '/modules');
            mkdir($directory . '/system');
            copy(ADMIDIO_PATH . '/modules/profile-fields.php', $directory . '/modules/profile-fields.php');
            copy(ADMIDIO_PATH . '/system/login_valid.php', $directory . '/system/login_valid.php');
            copy(ADMIDIO_PATH . '/tests/fixtures/profile-field-actions/common.php', $directory . '/system/common.php');
            $csrfToken = bin2hex(random_bytes(15));
            $server = new Process([PHP_BINARY, '-S', $address, '-t', $directory], ADMIDIO_PATH, [
                'ADMIDIO_PROFILE_ACTIONS_ROOT' => ADMIDIO_PATH,
                'ADMIDIO_PROFILE_ACTIONS_ORG' => (string)$gCurrentOrgId,
                'ADMIDIO_PROFILE_ACTIONS_ADMIN' => (string)$gCurrentUserId,
                'ADMIDIO_PROFILE_ACTIONS_CSRF' => $csrfToken,
            ]);
            $server->setTimeout(10);
            $server->start();
            $this->assertTrue($server->waitUntil(static fn ($type, $output) => str_contains($output, 'Development Server')));

            $url = 'http://' . $address . '/modules/profile-fields.php';
            $denied = ['status' => 'error', 'message' => $gL10n->get('SYS_NO_RIGHTS')];
            foreach (['check_option_entry_status', 'delete_option_entry', 'sequence', 'delete'] as $mode) {
                $this->assertSame($denied, $this->requestAction($url, $mode, $foreign, $csrfToken), $mode);
                $this->assertSame(
                    ['status' => 'error', 'message' => 'Invalid or missing CSRF token!'],
                    $this->requestAction($url, $mode, $local, ''),
                    $mode
                );
            }
            $this->assertSame(1, (int)(new ProfileField($db, $foreign['id']))->getValue('usf_sequence'));
            $this->assertSame(2, (int)(new ProfileField($db, $foreignNext['id']))->getValue('usf_sequence'));
            $this->assertTrue((new SelectOptions($db, $foreign['id']))->readDataById($foreign['option']));
            $this->assertSame(1, (int)(new ProfileField($db, $local['id']))->getValue('usf_sequence'));
            $this->assertSame(2, (int)(new ProfileField($db, $localNext['id']))->getValue('usf_sequence'));
            $this->assertTrue((new SelectOptions($db, $local['id']))->readDataById($local['option']));

            $this->assertSame(['status' => 'unused'], $this->requestAction($url, 'check_option_entry_status', $local, $csrfToken));
            $this->assertSame(['status' => 'success'], $this->requestAction($url, 'delete_option_entry', $local, $csrfToken));
            $this->assertFalse((new SelectOptions($db, $local['id']))->readDataById($local['option']));

            $this->assertSame(['status' => 'success'], $this->requestAction($url, 'sequence', $local, $csrfToken));
            $this->assertSame(2, (int)(new ProfileField($db, $local['id']))->getValue('usf_sequence'));
            $this->assertSame(1, (int)(new ProfileField($db, $localNext['id']))->getValue('usf_sequence'));

            $this->assertSame(['status' => 'success'], $this->requestAction($url, 'delete', $local, $csrfToken));
            $this->assertTrue((new ProfileField($db, $local['id']))->isNewRecord());
        } finally {
            $server?->stop();
            if (is_dir($directory)) {
                unlink($directory . '/modules/profile-fields.php');
                unlink($directory . '/system/login_valid.php');
                unlink($directory . '/system/common.php');
                rmdir($directory . '/modules');
                rmdir($directory . '/system');
                rmdir($directory);
            }

            foreach ([$local, $localNext, $foreign, $foreignNext] as $entry) {
                $field = new ProfileField($db, $entry['id']);
                if (!$field->isNewRecord()) {
                    $field->delete();
                }
            }
            (new Category($db, $localCategory['cat_id']))->delete();
            (new Category($db, $foreignCategory['cat_id']))->delete();
            (new Organization($db, $foreignOrgId))->delete();
        }
    }

    /**
     * Create a dropdown and an unused option in the given category.
     * @param int $categoryId Category that owns the test field.
     * @param string $name Visible name of the test field.
     * @return array{id:int,uuid:string,option:int} Identifiers needed by the HTTP requests.
     */
    private function createField(int $categoryId, string $name): array
    {
        $db = $this->getDatabase();
        $field = new ProfileField($db);
        $field->setValue('usf_cat_id', $categoryId);
        $field->setValue('usf_name', $name);
        $field->setValue('usf_type', 'DROPDOWN');
        $field->save();

        $option = new SelectOptions($db, (int)$field->getValue('usf_id'));
        $option->setValue('ufo_usf_id', $field->getValue('usf_id'));
        $option->setValue('ufo_value', 'Unused option');
        $option->setValue('ufo_sequence', 1);
        $option->save();

        return ['id' => (int)$field->getValue('usf_id'), 'uuid' => $field->getValue('usf_uuid'), 'option' => (int)$option->getValue('ufo_id')];
    }

    /**
     * Submit a profile-field action and decode the unmodified response body.
     * @param string $url URL of the isolated HTTP entry point.
     * @param string $mode Module action to execute.
     * @param array{id:int,uuid:string,option:int} $field Field and option to send.
     * @param string $csrfToken Token of the test administrator session.
     * @return array<string,string> Decoded JSON response.
     */
    private function requestAction(string $url, string $mode, array $field, string $csrfToken): array
    {
        $query = http_build_query(['mode' => $mode, 'uuid' => $field['uuid'], 'option_id' => $field['option']]);
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nX-Requested-With: XMLHttpRequest",
            'content' => http_build_query(['adm_csrf_token' => $csrfToken, 'direction' => 'DOWN']),
            'timeout' => 5,
            'ignore_errors' => true,
        ]]);
        $response = file_get_contents($url . '?' . $query, false, $context);
        $this->assertIsString($response);
        $this->assertJson($response, $mode);

        return json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    }
}
