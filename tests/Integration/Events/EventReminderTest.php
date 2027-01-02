<?php
/**
 * Event reminder tests
 *
 * Reminder state is stored once per event. The tests cover the event claim, the daily gate,
 * duplicate suppression, the due window, invited event-role members and the mail customisation.
 */

namespace Admidio\Tests\Integration\Events;

use Admidio\Application\Navigation;
use Admidio\Events\Entity\Event;
use Admidio\Events\Repository\EventReminderRepository;
use Admidio\Events\Service\EventReminderService;
use Admidio\Events\Service\EventSaveService;
use Admidio\Events\ValueObject\Participants;
use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Cli\CoreTasks;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Email;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\SystemMail;
use Admidio\ProfileFields\Entity\ProfileField;
use Admidio\Roles\Entity\Membership;
use Admidio\Roles\Entity\Role;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\EventFormPresenter;
use Admidio\Users\Entity\User;
use Ramsey\Uuid\Uuid;

class EventReminderTest extends DatabaseTestCase
{
    use PermissionContext;

    private const ORG_ID = 1;

    private int $previousNotificationsEnabled;
    private int $previousEventsModuleEnabled;
    private string $previousMailSenderEmail;
    private string $previousMailSenderName;
    private ?string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $settings = $GLOBALS['gSettingsManager'];
        $this->previousNotificationsEnabled = $settings->getBool('system_notifications_enabled') ? 1 : 0;
        $this->previousEventsModuleEnabled = $settings->getInt('events_module_enabled');
        $this->previousMailSenderEmail = $settings->getString('mail_sender_email');
        $this->previousMailSenderName = $settings->getString('mail_sender_name');
        $this->previousTimezone = isset($GLOBALS['gTimezone']) ? (string)$GLOBALS['gTimezone'] : null;

        $settings->set('system_notifications_enabled', 1);
        $settings->set('events_module_enabled', 1);
        $settings->set('mail_sender_email', 'admin@example.org');
        $settings->set('mail_sender_name', 'Admidio Test');
        $GLOBALS['gTimezone'] = 'UTC';
    }

    protected function tearDown(): void
    {
        $settings = $GLOBALS['gSettingsManager'];
        $settings->set('system_notifications_enabled', $this->previousNotificationsEnabled);
        $settings->set('events_module_enabled', $this->previousEventsModuleEnabled);
        $settings->set('mail_sender_email', $this->previousMailSenderEmail);
        $settings->set('mail_sender_name', $this->previousMailSenderName);
        if ($this->previousTimezone === null) {
            unset($GLOBALS['gTimezone']);
        } else {
            $GLOBALS['gTimezone'] = $this->previousTimezone;
        }

        parent::tearDown();
    }

    protected function getFixture(): AdmidioTestFixture
    {
        return new AdmidioTestFixture($this->getDatabase());
    }

    private function administrator(): User
    {
        $sql = 'SELECT usr_id FROM ' . TBL_USERS . ' WHERE usr_login_name = ?';
        $usrId = (int) $this->getDatabase()->queryPrepared($sql, ['admin'])->fetchColumn();

        return new User($this->getDatabase(), $GLOBALS['gProfileFields'], $usrId);
    }

    private function asAdministrator(callable $callback)
    {
        return $this->withCurrentUser($this->administrator(), self::ORG_ID, true, $callback);
    }

    private function categoryId(string $type): int
    {
        $sql = 'SELECT cat_id FROM ' . TBL_CATEGORIES . ' WHERE cat_type = ? AND cat_org_id = ? ORDER BY cat_id';

        return (int) $this->getDatabase()->queryPrepared($sql, [$type, self::ORG_ID])->fetchColumn();
    }

    private function eventRoleCategoryId(): int
    {
        $sql = 'SELECT cat_id FROM ' . TBL_CATEGORIES . " WHERE cat_name_intern = 'EVENTS' AND cat_org_id = ?";

        return (int) $this->getDatabase()->queryPrepared($sql, [self::ORG_ID])->fetchColumn();
    }

    /**
     * @param string $headline Event headline.
     * @param string $begin Event date in Y-m-d format.
     * @param int $reminderDays Number of days before the event for the reminder.
     * @param string $beginTime Start time in H:i:s format.
     * @param string $endTime End time in H:i:s format.
     * @param int|null $categoryId Optional event category ID; defaults to the current organization's calendar.
     * @return array{dat_id: int, rol_id: int}
     */
    private function createEventWithReminder(
        string $headline,
        string $begin,
        int $reminderDays = 3,
        string $beginTime = '09:00:00',
        string $endTime = '17:00:00',
        ?int $categoryId = null
    ): array {
        return $this->asAdministrator(function () use ($headline, $begin, $reminderDays, $beginTime, $endTime, $categoryId) {
            $db = $this->getDatabase();

            $event = new Event($db);
            $event->saveChangesWithoutRights();
            $event->setValue('dat_cat_id', $categoryId ?? $this->categoryId('EVT'));
            $event->setValue('dat_headline', $headline);
            $event->setValue('dat_begin', $begin . ' ' . $beginTime);
            $event->setValue('dat_end', $begin . ' ' . $endTime);
            $event->setValue('dat_reminder_days', $reminderDays);
            $event->save();

            $role = new Role($db);
            $role->saveChangesWithoutRights();
            $role->setType(Role::ROLE_EVENT);
            $role->setValue('rol_cat_id', $this->eventRoleCategoryId());
            $role->setValue('rol_name', $headline . ' participants');
            $role->save();

            $event->setValue('dat_rol_id', (int) $role->getValue('rol_id'));
            $event->save();

            return array('dat_id' => (int) $event->getValue('dat_id'), 'rol_id' => (int) $role->getValue('rol_id'));
        });
    }

    /**
     * @return array{usr_id: int, usr_uuid: string, usr_login_name: string, org_id: int}
     */
    private function createUserWithEmail(AdmidioTestFixture $fixture, string $login, string $email): array
    {
        $user = $fixture->createAndSaveUser($login, $email);
        $this->addUserData((int) $user['usr_id'], 'EMAIL', $email);
        $this->addUserData((int) $user['usr_id'], 'FIRST_NAME', 'Reminder');
        $this->addUserData((int) $user['usr_id'], 'LAST_NAME', $login);

        return $user;
    }

    private function addUserData(int $userId, string $fieldName, string $value): void
    {
        $fieldId = (int) $this->getDatabase()->queryPrepared(
            'SELECT usf_id FROM ' . TBL_USER_FIELDS . ' WHERE usf_name_intern = ?',
            [$fieldName]
        )->fetchColumn();

        $this->getDatabase()->queryPrepared(
            'INSERT INTO ' . TBL_USER_DATA . ' (usd_usr_id, usd_usf_id, usd_value) VALUES (?, ?, ?)',
            [$userId, $fieldId, $value]
        );
    }

    private function setParticipationMembership(int $roleId, int $userId, int $approvalState): void
    {
        $membership = new Membership($this->getDatabase());
        $membership->startMembership($roleId, $userId, null, $approvalState);
    }

    private function runService(): ?string
    {
        return $this->asAdministrator(function (): ?string {
            return (new EventReminderService($this->getDatabase()))->runIfDue();
        });
    }

    private function runDryService(): ?string
    {
        return $this->asAdministrator(function (): ?string {
            return (new EventReminderService($this->getDatabase()))->runIfDue(true);
        });
    }

    /**
     * Capture settings changed by mail delivery tests.
     *
     * @return array<string,int|string>
     */
    private function captureMailSettings(): array
    {
        $settings = $GLOBALS['gSettingsManager'];

        return array(
            'mail_sending_mode' => $settings->getInt('mail_sending_mode'),
            'mail_into_to' => $settings->getBool('mail_into_to') ? 1 : 0,
            'mail_recipients_with_roles' => $settings->getInt('mail_recipients_with_roles'),
            'mail_number_recipients' => $settings->getInt('mail_number_recipients'),
            'mail_send_to_all_addresses' => $settings->getBool('mail_send_to_all_addresses') ? 1 : 0,
            'mail_html_registered_users' => $settings->getBool('mail_html_registered_users') ? 1 : 0
        );
    }

    /**
     * Restore settings captured with captureMailSettings().
     *
     * @param array<string,int|string> $values Settings values to restore.
     */
    private function restoreMailSettings(array $values): void
    {
        $settings = $GLOBALS['gSettingsManager'];
        foreach ($values as $name => $value) {
            $settings->set($name, $value);
        }
    }

    /**
     * Replace the reminder system-mail template for the current organization.
     *
     * @param string $text New template text.
     */
    private function setReminderTemplate(string $text): void
    {
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_TEXTS . ' SET txt_text = ? WHERE txt_name = ? AND txt_org_id = ?',
            array($text, 'SYSMAIL_EVENT_REMINDER', self::ORG_ID)
        );
    }

    private function eventReminderSentAt(int $eventId): ?string
    {
        $value = $this->getDatabase()->queryPrepared(
            'SELECT dat_reminder_sent FROM ' . TBL_EVENTS . ' WHERE dat_id = ?',
            [$eventId]
        )->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    private function allowNextDailyRun(): void
    {
        $GLOBALS['gSettingsManager']->set(
            EventReminderService::SETTING,
            date('Y-m-d', strtotime(DATE_NOW . ' -1 day'))
        );
    }

    /**
     * Save an existing event through EventSaveService with optional overridden form values.
     *
     * @param array{dat_id:int} $event Event data containing the event ID.
     * @param string $fromTime New event start time in H:i format.
     * @param string|null $headline Optional new headline; keeps the current one when null.
     * @param array<string,mixed> $extraValues Additional or overriding event form values.
     */
    private function saveEventWithNewValues(array $event, string $fromTime, ?string $headline = null, array $extraValues = array()): void
    {
        $db = $this->getDatabase();
        $uuid = (string) $db->queryPrepared('SELECT dat_uuid FROM ' . TBL_EVENTS . ' WHERE dat_id = ?', [$event['dat_id']])->fetchColumn();
        $row = $db->queryPrepared(
            'SELECT dat_headline, dat_begin, dat_end, dat_reminder_days FROM ' . TBL_EVENTS . ' WHERE dat_id = ?',
            [$event['dat_id']]
        )->fetch();
        $catUuid = (string) $db->queryPrepared(
            'SELECT cat_uuid FROM ' . TBL_CATEGORIES . ' WHERE cat_id = ?',
            [$this->categoryId('EVT')]
        )->fetchColumn();

        (new EventSaveService($db))->saveData($uuid, array_merge([
            'dat_headline' => $headline ?? $row['dat_headline'],
            'dat_location' => '',
            'dat_all_day' => '0',
            'event_from' => substr((string) $row['dat_begin'], 0, 10),
            'event_from_time' => $fromTime,
            'event_to' => substr((string) $row['dat_end'], 0, 10),
            'event_to_time' => substr((string) $row['dat_end'], 11, 5),
            'cat_uuid' => $catUuid,
            'dat_max_members' => 0,
            'event_participation_possible' => 0,
            'event_deadline' => '',
            'event_deadline_time' => '',
            'dat_reminder_days' => (int) $row['dat_reminder_days'],
        ], $extraValues));
    }

    private function createSecondEmailProfileField(AdmidioTestFixture $fixture): int
    {
        return $this->asAdministrator(function () use ($fixture): int {
            $category = $fixture->createAndSaveCategory('Second email fields', 'USF', self::ORG_ID);
            $field = new ProfileField($this->getDatabase());
            $field->setValue('usf_cat_id', (int) $category['cat_id']);
            $field->setValue('usf_type', 'EMAIL');
            $field->setValue('usf_name', 'Second email address');
            $field->setValue('usf_name_intern', 'EMAIL_SECOND');
            $field->save();

            return (int) $field->getValue('usf_id');
        });
    }

    /**
     * @testdox A due reminder is sent once per event and persisted on the event
     */
    public function testReminderIsSentOncePerEvent(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder eligible', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'reminderAlice', 'alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Reminder event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
        });

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $this->assertSame('Sent 1 reminder(s) for 1 event(s).', $this->runService());
            $this->assertNotNull($this->eventReminderSentAt($event['dat_id']));

            // The same day is gated even if the event were due again.
            $this->assertNull($this->runService());

            // Clearing the daily gate must still not repeat an already claimed event.
            $this->allowNextDailyRun();
            $this->assertNull($this->runService());
        } finally {
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox Completing the day in another process refreshes the cached preference
     */
    public function testCompletedDayRefreshesCachedPreference(): void
    {
        global $gSettingsManager;

        $previousDate = $gSettingsManager->has(EventReminderService::SETTING)
            ? $gSettingsManager->getString(EventReminderService::SETTING)
            : '';
        $gSettingsManager->set(
            EventReminderService::SETTING,
            date('Y-m-d', strtotime(DATE_NOW . ' -1 day'))
        );

        try {
            // Simulate another process that completed the day while this session still has
            // yesterday in its cached settings.
            $this->getDatabase()->queryPrepared(
                'UPDATE ' . TBL_PREFERENCES . ' SET prf_value = ? WHERE prf_org_id = ? AND prf_name = ?',
                [DATE_NOW, self::ORG_ID, EventReminderService::SETTING]
            );

            // Call the service directly so it uses the same settings manager whose cache still
            // contains yesterday. The helper would create a fresh manager with an empty cache.
            $this->assertNull((new EventReminderService($this->getDatabase()))->runIfDue());
            $this->assertFalse(EventReminderService::mayBeDue());
        } finally {
            $gSettingsManager->set(EventReminderService::SETTING, $previousDate);
        }
    }

    /**
     * @testdox A dry run counts due recipients without claiming the event
     */
    public function testDryRunDoesNotClaimEvent(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder dry run', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'dryRunAlice', 'dry-run-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Dry run event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
        });

        $this->assertSame('Would send 1 reminder(s) for 1 event(s).', $this->runDryService());
        $this->assertNull($this->eventReminderSentAt($event['dat_id']));
    }

    /**
     * @testdox The events module switch stops reminders
     */
    public function testDisabledEventsModuleStopsReminders(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder module disabled', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'moduleDisabledAlice', 'module-disabled-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Module disabled event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
        });

        $GLOBALS['gSettingsManager']->set('events_module_enabled', 0);
        $this->assertNull($this->runService());
        $this->assertNull($this->eventReminderSentAt($event['dat_id']));
    }

    /**
     * @testdox Confirmed and declined participants do not receive a reminder
     */
    public function testConfirmedAndDeclinedParticipantsAreSkipped(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder statuses', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'statusAlice', 'status-alice@example.local');
        $bob = $this->createUserWithEmail($fixture, 'statusBob', 'status-bob@example.local');
        $carol = $this->createUserWithEmail($fixture, 'statusCarol', 'status-carol@example.local');

        foreach ([$alice, $bob, $carol] as $user) {
            $fixture->assignUserToRole($user['usr_id'], $eligibleRole['rol_id']);
        }

        $event = $this->createEventWithReminder('Reminder statuses event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole, $bob, $carol) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
            $this->setParticipationMembership($event['rol_id'], $bob['usr_id'], Participants::STATE_ATTENDING);
            $this->setParticipationMembership($event['rol_id'], $carol['usr_id'], Participants::STATE_REFUSED);
        });

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $this->assertSame('Sent 1 reminder(s) for 1 event(s).', $this->runService());
            $this->assertNotNull($this->eventReminderSentAt($event['dat_id']));
        } finally {
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox An invited member of the event role is reminded even without an authorized role
     */
    public function testInvitedEventRoleMemberIsReminded(): void
    {
        $fixture = $this->getFixture();
        $alice = $this->createUserWithEmail($fixture, 'invitedAlice', 'invited-alice@example.local');

        $event = $this->createEventWithReminder('Invited reminder event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $alice) {
            $this->setParticipationMembership($event['rol_id'], $alice['usr_id'], Participants::STATE_INVITED);
        });

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $this->assertSame('Sent 1 reminder(s) for 1 event(s).', $this->runService());
            $this->assertNotNull($this->eventReminderSentAt($event['dat_id']));
        } finally {
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox The request_finished listener runs the reminder service after a request
     */
    public function testRequestFinishedListenerRunsReminder(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder request route', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'requestRouteAlice', 'request-route-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Request route event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
        });

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        $GLOBALS['gDisableEmailSending'] = true;
        $db = $this->getDatabase();
        Hooks::addAction('request_finished', static function () use ($db): void {
            EventReminderService::runIfDueSilently($db);
        }, 50, null, 'event-reminder-request-test');

        try {
            Hooks::doAction('request_finished');
            $this->assertNotNull($this->eventReminderSentAt($event['dat_id']));
        } finally {
            Hooks::removeAction('request_finished', 'event-reminder-request-test');
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox A skipped recipient without an address does not stop other recipients
     */
    public function testOneSkippedRecipientDoesNotStopOthers(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder skips', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'skipAlice', 'skip-alice@example.local');
        $bob = $fixture->createAndSaveUser('skipBob', 'no-address@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);
        $fixture->assignUserToRole($bob['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Skip event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
        });

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $summary = $this->runService();
            $this->assertStringContainsString('Sent 1 reminder(s)', (string) $summary);
            $this->assertStringContainsString('1 skipped', (string) $summary);
            $this->assertStringNotContainsString('failed', (string) $summary);
            $this->assertNotNull($this->eventReminderSentAt($event['dat_id']));
        } finally {
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox An event with only skipped recipients is marked done without a retry lock
     */
    public function testEventWithoutDeliverableMailIsSkippedAndMarksTheDayDone(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder no addresses', self::ORG_ID);
        $bob = $fixture->createAndSaveUser('noAddressAll', 'no-address-all@example.local');
        $fixture->assignUserToRole($bob['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('No address event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
        });

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $summary = $this->runService();
            $this->assertStringContainsString('Sent 0 reminder(s)', (string) $summary);
            $this->assertStringContainsString('1 skipped', (string) $summary);
            $this->assertNotNull($this->eventReminderSentAt($event['dat_id']));
            $this->assertFalse(EventReminderService::mayBeDue());
        } finally {
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox A missing system-mail text disables the reminder instead of failing forever
     */
    public function testEventWithoutSystemMailTextIsSkipped(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder missing text', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'missingTextAlice', 'missing-text-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Missing text event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
        });

        // An empty or missing system-mail text disables the notification in the preferences UI.
        $this->getDatabase()->queryPrepared(
            'DELETE FROM ' . TBL_TEXTS . ' WHERE txt_name = ? AND txt_org_id = ?',
            ['SYSMAIL_EVENT_REMINDER', self::ORG_ID]
        );

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $dryRunSummary = $this->runDryService();
            $this->assertStringContainsString('Would send 0 reminder(s)', (string) $dryRunSummary);
            $this->assertStringContainsString('1 skipped', (string) $dryRunSummary);
            $this->assertNull($this->eventReminderSentAt($event['dat_id']));

            $summary = $this->runService();
            $this->assertStringContainsString('Sent 0 reminder(s)', (string) $summary);
            $this->assertStringContainsString('1 skipped', (string) $summary);
            $this->assertStringNotContainsString('failed', (string) $summary);
            $this->assertNotNull($this->eventReminderSentAt($event['dat_id']));
            $this->assertFalse(EventReminderService::mayBeDue());
        } finally {
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox A real transport failure releases the event claim for the next run
     */
    public function testEventWithTotalMailFailureReleasesClaim(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder total failure', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'totalFailureAlice', 'total-failure-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Total failure event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
        });

        $settings = $GLOBALS['gSettingsManager'];
        $previousMode = $settings->getInt('mail_sender_mode');
        $previousSender = $settings->getString('mail_sender_email');
        $previousSenderName = $settings->getString('mail_sender_name');
        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;

        // An invalid configured sender makes SystemMail fail before any recipient is processed.
        $settings->set('mail_sender_mode', 1);
        $settings->set('mail_sender_email', 'not-an-email-address');
        $settings->set('mail_sender_name', 'Admidio Test');
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $summary = $this->runService();
            $this->assertStringContainsString('Sent 0 reminder(s)', (string) $summary);
            $this->assertStringContainsString('1 failed', (string) $summary);
            $this->assertNull($this->eventReminderSentAt($event['dat_id']));
        } finally {
            $settings->set('mail_sender_mode', $previousMode);
            $settings->set('mail_sender_email', $previousSender);
            $settings->set('mail_sender_name', $previousSenderName);
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox The manual reminder command throws a failure instead of reporting success
     */
    public function testEventSendRemindersCommandPropagatesFailure(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder CLI failure', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'cliFailureAlice', 'cli-failure-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('CLI failure event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole): void {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles(array((int) $eligibleRole['rol_id']));
        });

        $settings = $GLOBALS['gSettingsManager'];
        $previousMode = $settings->getInt('mail_sender_mode');
        $previousSender = $settings->getString('mail_sender_email');
        $previousSenderName = $settings->getString('mail_sender_name');
        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;

        $settings->set('mail_sender_mode', 1);
        $settings->set('mail_sender_email', 'not-an-email-address');
        $settings->set('mail_sender_name', 'Admidio Test');
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $thrown = null;
            try {
                $this->asAdministrator(static function (): void {
                    CoreTasks::eventSendReminders(array(), array());
                });
            } catch (\RuntimeException $exception) {
                $thrown = $exception;
            }
            $this->assertInstanceOf(\RuntimeException::class, $thrown);
            $this->assertStringContainsString('1 failed', $thrown->getMessage());
            $this->assertNull($this->eventReminderSentAt($event['dat_id']));
        } finally {
            $settings->set('mail_sender_mode', $previousMode);
            $settings->set('mail_sender_email', $previousSender);
            $settings->set('mail_sender_name', $previousSenderName);
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox mail_send_to_all_addresses is delegated to the email class
     */
    public function testMailSendToAllAddressesIsUsed(): void
    {
        $fixture = $this->getFixture();
        $alice = $this->createUserWithEmail($fixture, 'allAddressesAlice', 'all-addresses-alice@example.local');
        $secondEmailFieldId = $this->createSecondEmailProfileField($fixture);
        $this->getDatabase()->queryPrepared(
            'INSERT INTO ' . TBL_USER_DATA . ' (usd_usr_id, usd_usf_id, usd_value) VALUES (?, ?, ?)',
            [$alice['usr_id'], $secondEmailFieldId, 'all-addresses-alice-second@example.local']
        );

        $previousAllAddresses = $GLOBALS['gSettingsManager']->getBool('mail_send_to_all_addresses');
        $GLOBALS['gSettingsManager']->set('mail_send_to_all_addresses', 1);
        try {
            $mail = new SystemMail($this->getDatabase());
            $this->assertGreaterThan(0, $mail->addRecipientsByUser((string) $alice['usr_uuid']));

            $recipientsProperty = new \ReflectionProperty(Email::class, 'emRecipientsArray');
            $recipientsProperty->setAccessible(true);
            $this->assertCount(2, $recipientsProperty->getValue($mail));
        } finally {
            $GLOBALS['gSettingsManager']->set('mail_send_to_all_addresses', $previousAllAddresses ? 1 : 0);
        }
    }

    /**
     * @testdox Saving an event without changing its start keeps the reminder timestamp
     */
    public function testSavingEventWithoutStartChangeKeepsReminderState(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Reminder save state', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'saveStateAlice', 'save-state-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Save state event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole) {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles([$eligibleRole['rol_id']]);
        });

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $this->runService();
            $sentAt = $this->eventReminderSentAt($event['dat_id']);
            $this->assertNotNull($sentAt);

            $this->asAdministrator(function () use ($event): void {
                $this->saveEventWithNewValues($event, '09:00');
            });
            $this->assertSame($sentAt, $this->eventReminderSentAt($event['dat_id']));

            $this->asAdministrator(function () use ($event): void {
                $this->saveEventWithNewValues($event, '10:00');
            });
            $this->assertNull($this->eventReminderSentAt($event['dat_id']));
        } finally {
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox The due window catches up missed days and ignores events outside the window
     */
    public function testDueWindowCatchesUpMissedDays(): void
    {
        $insideWindow = $this->createEventWithReminder('Inside window', date('Y-m-d', strtotime(DATE_NOW . ' +1 day')));
        $outsideWindow = $this->createEventWithReminder('Outside window', date('Y-m-d', strtotime(DATE_NOW . ' +5 days')));

        $dueEventIds = (new EventReminderRepository($this->getDatabase()))->getDueEventIds();
        $this->assertContains($insideWindow['dat_id'], $dueEventIds);
        $this->assertNotContains($outsideWindow['dat_id'], $dueEventIds);
    }

    /**
     * @testdox The due window starts at the beginning of the calendar day, not at the event time
     */
    public function testDueWindowUsesCalendarDaysForLateEvents(): void
    {
        $lateEvent = $this->createEventWithReminder(
            'Late reminder event',
            date('Y-m-d', strtotime(DATE_NOW . ' +3 days')),
            3,
            '23:59:59',
            '23:59:59'
        );

        $dueEventIds = (new EventReminderRepository($this->getDatabase()))->getDueEventIds();
        $this->assertContains($lateEvent['dat_id'], $dueEventIds);
    }

    /**
     * @testdox Due events are limited to the current organization plus global categories
     */
    public function testDueEventsAreLimitedToCurrentOrganization(): void
    {
        $fixture = $this->getFixture();
        $otherOrg = $fixture->createAndSaveOrganization('Other organization', 'OTHER');
        $otherCategory = $fixture->createAndSaveCategory('Other calendar', 'EVT', (int) $otherOrg['org_id']);

        $begin = date('Y-m-d', strtotime(DATE_NOW . ' +3 days')) . ' 09:00:00';
        $end = date('Y-m-d', strtotime(DATE_NOW . ' +3 days')) . ' 17:00:00';
        $eventUuid = (string) Uuid::uuid4();
        $this->getDatabase()->queryPrepared(
            'INSERT INTO ' . TBL_EVENTS . ' (dat_cat_id, dat_uuid, dat_headline, dat_begin, dat_end, dat_reminder_days)
             VALUES (?, ?, ?, ?, ?, ?)',
            [(int) $otherCategory['cat_id'], $eventUuid, 'Other organization reminder', $begin, $end, 3]
        );
        $eventId = (int) $this->getDatabase()->queryPrepared(
            'SELECT dat_id FROM ' . TBL_EVENTS . ' WHERE dat_uuid = ?',
            [$eventUuid]
        )->fetchColumn();

        $dueEventIds = $this->asAdministrator(function (): array {
            return (new EventReminderRepository($this->getDatabase()))->getDueEventIds();
        });
        $this->assertNotContains($eventId, $dueEventIds);

        // Events in global event categories are visible in every organization and are due there as
        // well. Whichever organization claims the event first prevents a duplicate reminder from
        // another organization.
        $globalCategoryUuid = (string) Uuid::uuid4();
        $this->getDatabase()->queryPrepared(
            'INSERT INTO ' . TBL_CATEGORIES . ' (cat_org_id, cat_uuid, cat_type, cat_name_intern, cat_name, cat_default, cat_sequence)
             VALUES (NULL, ?, ?, ?, ?, ?, ?)',
            [$globalCategoryUuid, 'EVT', 'EVT_TEST_GLOBAL', 'Global calendar', 0, 99]
        );
        $globalCategoryId = (int) $this->getDatabase()->queryPrepared(
            'SELECT cat_id FROM ' . TBL_CATEGORIES . ' WHERE cat_uuid = ?',
            [$globalCategoryUuid]
        )->fetchColumn();
        $globalEvent = $this->createEventWithReminder(
            'Global reminder',
            date('Y-m-d', strtotime(DATE_NOW . ' +3 days')),
            3,
            '09:00:00',
            '17:00:00',
            (int) $globalCategoryId
        );

        $dueEventIds = $this->asAdministrator(function (): array {
            return (new EventReminderRepository($this->getDatabase()))->getDueEventIds();
        });
        $this->assertContains($globalEvent['dat_id'], $dueEventIds);

        $childOrg = $fixture->createAndSaveOrganization(
            'Child organization',
            'CHILD',
            (int) $GLOBALS['gCurrentOrgId']
        );
        $childDueEventIds = $this->withOrganization((int) $childOrg['org_id'], function (): array {
            return (new EventReminderRepository($this->getDatabase()))->getDueEventIds();
        });
        $this->assertContains($globalEvent['dat_id'], $childDueEventIds);

        $this->assertTrue(
            (new EventReminderRepository($this->getDatabase()))->claimEvent((int) $globalEvent['dat_id'], DATETIME_NOW)
        );
        $childDueEventIdsAfterClaim = $this->withOrganization((int) $childOrg['org_id'], function (): array {
            return (new EventReminderRepository($this->getDatabase()))->getDueEventIds();
        });
        $this->assertNotContains($globalEvent['dat_id'], $childDueEventIdsAfterClaim);
    }

    /**
     * @testdox Disabled and cancelled events are not returned as due
     */
    public function testDisabledAndCancelledEventsAreNotDue(): void
    {
        $disabledEvent = $this->createEventWithReminder('Disabled reminder', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')), 0);
        $cancelledEvent = $this->createEventWithReminder('Cancelled reminder', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $dueEvent = $this->createEventWithReminder('Due reminder', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));

        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_EVENTS . ' SET dat_recurrence_status = ? WHERE dat_id = ?',
            ['cancelled', $cancelledEvent['dat_id']]
        );

        $dueEventIds = (new EventReminderRepository($this->getDatabase()))->getDueEventIds();
        $this->assertNotContains($disabledEvent['dat_id'], $dueEventIds);
        $this->assertNotContains($cancelledEvent['dat_id'], $dueEventIds);
        $this->assertContains($dueEvent['dat_id'], $dueEventIds);
    }

    /**
     * @testdox Foreign participation roles are excluded from recipients and rejected on save
     */
    public function testForeignParticipationRoleIsRejectedAndExcluded(): void
    {
        $fixture = $this->getFixture();
        $foreignOrg = $fixture->createAndSaveOrganization('Foreign role org', 'FROLE');
        $foreignRole = $fixture->createAndSaveRole('Foreign reminder role', (int) $foreignOrg['org_id']);
        $foreignUser = $fixture->createAndSaveUser('foreignReminderUser', 'foreign-reminder@example.local');
        $fixture->assignUserToRole($foreignUser['usr_id'], $foreignRole['rol_id']);

        $event = $this->createEventWithReminder('Foreign role event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $repository = new EventReminderRepository($this->getDatabase());
        $this->assertSame(
            array(),
            $repository->getRecipientUsers((int) $event['rol_id'], array((int) $foreignRole['rol_id']))
        );

        $this->expectException(Exception::class);
        $this->asAdministrator(function () use ($event, $foreignRole): void {
            $this->saveEventWithNewValues($event, '09:00', null, array(
                'event_participation_possible' => 1,
                'adm_event_participation_right' => array((int) $foreignRole['rol_id']),
                'event_right_list_view' => 0,
                'event_right_send_mail' => 0,
                'event_current_user_assigned' => 0
            ));
        });
    }

    /**
     * @testdox The due query excludes the next calendar day and cancelled or disabled events are rejected during and after claim
     */
    public function testDueBoundaryAndClaimGuards(): void
    {
        $lateEvent = $this->createEventWithReminder(
            'Due boundary event',
            date('Y-m-d', strtotime(DATE_NOW . ' +3 days')),
            3,
            '23:59:59',
            '23:59:59'
        );
        $nextDayEvent = $this->createEventWithReminder(
            'Next day boundary event',
            date('Y-m-d', strtotime(DATE_NOW . ' +4 days')),
            3,
            '00:00:00',
            '00:00:00'
        );

        $repository = new EventReminderRepository($this->getDatabase());
        $dueEventIds = $repository->getDueEventIds();
        $this->assertContains($lateEvent['dat_id'], $dueEventIds);
        $this->assertNotContains($nextDayEvent['dat_id'], $dueEventIds);
        $this->assertFalse($repository->claimEvent($nextDayEvent['dat_id'], DATETIME_NOW));
        $this->assertFalse($repository->isEventStillDue((int) $nextDayEvent['dat_id']));

        $this->assertTrue($repository->isEventStillDue((int) $lateEvent['dat_id']));
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_EVENTS . ' SET dat_recurrence_status = ? WHERE dat_id = ?',
            ['cancelled', $lateEvent['dat_id']]
        );
        $this->assertFalse($repository->claimEvent($lateEvent['dat_id'], DATETIME_NOW));
        $this->assertFalse($repository->isEventStillDue((int) $lateEvent['dat_id']));

        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_EVENTS . ' SET dat_recurrence_status = NULL, dat_reminder_days = 0 WHERE dat_id = ?',
            [$lateEvent['dat_id']]
        );
        $this->assertFalse($repository->claimEvent($lateEvent['dat_id'], DATETIME_NOW));
        $this->assertFalse($repository->isEventStillDue((int) $lateEvent['dat_id']));
    }

    /**
     * @testdox Participation roles are filtered by the current calendar view rights at send time
     */
    public function testParticipationRolesAreFilteredByCurrentCalendarViewRights(): void
    {
        $fixture = $this->getFixture();
        $category = $fixture->createAndSaveCategory('Restricted reminder calendar', 'EVT', self::ORG_ID);
        $allowedRole = $fixture->createAndSaveRole('Reminder still allowed', self::ORG_ID);
        $removedRole = $fixture->createAndSaveRole('Reminder view revoked', self::ORG_ID);
        $allowedUser = $this->createUserWithEmail($fixture, 'viewAllowed', 'view-allowed@example.local');
        $removedUser = $this->createUserWithEmail($fixture, 'viewRevoked', 'view-revoked@example.local');
        $fixture->assignUserToRole($allowedUser['usr_id'], $allowedRole['rol_id']);
        $fixture->assignUserToRole($removedUser['usr_id'], $removedRole['rol_id']);

        $this->asAdministrator(function () use ($category, $allowedRole, $removedRole): void {
            $rights = new RolesRights($this->getDatabase(), 'category_view', (int) $category['cat_id']);
            $rights->addRoles(array((int) $allowedRole['rol_id'], (int) $removedRole['rol_id']));
        });

        $event = $this->createEventWithReminder(
            'Restricted reminder event',
            date('Y-m-d', strtotime(DATE_NOW . ' +3 days')),
            3,
            '09:00:00',
            '17:00:00',
            (int) $category['cat_id']
        );
        $this->asAdministrator(function () use ($event, $allowedRole, $removedRole): void {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles(array((int) $allowedRole['rol_id'], (int) $removedRole['rol_id']));
        });

        $this->asAdministrator(function () use ($category, $removedRole): void {
            (new RolesRights($this->getDatabase(), 'category_view', (int) $category['cat_id']))
                ->removeRoles(array((int) $removedRole['rol_id']));
        });

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        $GLOBALS['gDisableEmailSending'] = true;

        try {
            $summary = $this->runService();
            $this->assertSame('Sent 1 reminder(s) for 1 event(s).', $summary);
            $this->assertNotNull($this->eventReminderSentAt($event['dat_id']));
        } finally {
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox Bundled reminders use the global sending mode, neutral content and the general organization address
     */
    public function testBundledReminderUsesSharedNeutralContentAndGeneralAddress(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Bulk reminder role', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'bulkAlice', 'bulk-alice@example.local');
        $bob = $this->createUserWithEmail($fixture, 'bulkBob', 'bulk-bob@example.local');
        $visitor = $this->createUserWithEmail($fixture, 'bulkVisitor', 'bulk-visitor@example.local');
        $secondEmailFieldId = $this->createSecondEmailProfileField($fixture);
        $this->getDatabase()->queryPrepared(
            'INSERT INTO ' . TBL_USER_DATA . ' (usd_usr_id, usd_usf_id, usd_value) VALUES (?, ?, ?)',
            array((int) $alice['usr_id'], $secondEmailFieldId, 'bulk-alice-second@example.local')
        );
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);
        $fixture->assignUserToRole($bob['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Bulk neutral event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole): void {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles(array((int) $eligibleRole['rol_id']));
        });

        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_ORGANIZATIONS . ' SET org_email_administrator = ? WHERE org_id = ?',
            array('org-general@example.local', self::ORG_ID)
        );
        $this->setReminderTemplate(
            "#subject# Reminder for #user_first_name# #user_last_name# #recipient_email#\n"
            . "#content# Hello #user_first_name# #user_last_name# (#recipient_name#, #recipient_email#), event #event_name#"
        );

        $oldSettings = $this->captureMailSettings();
        $settings = $GLOBALS['gSettingsManager'];
        $settings->set('mail_sending_mode', Email::SENDINGMODE_BULK);
        $settings->set('mail_into_to', 0);
        $settings->set('mail_recipients_with_roles', 1);
        $settings->set('mail_number_recipients', 2);
        $settings->set('mail_send_to_all_addresses', 1);
        $settings->set('mail_html_registered_users', 0);
        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        unset($GLOBALS['gDisableEmailSending']);
        ReminderCapturingSystemMail::reset();

        $visitorUser = new User($this->getDatabase(), $GLOBALS['gProfileFields'], (int) $visitor['usr_id']);
        $service = new ReminderTestService($this->getDatabase());

        try {
            $summary = $this->withCurrentUser($visitorUser, self::ORG_ID, true, static function () use ($service): ?string {
                return $service->runIfDue();
            });
            $this->assertStringContainsString('Sent 2 reminder(s)', (string) $summary);
            $messages = ReminderCapturingSystemMail::$messages;
            $this->assertCount(2, $messages);
            $allBcc = array();
            foreach ($messages as $message) {
                $recipients = array_merge($message['to'], $message['bcc'], $message['cc']);
                $this->assertContains('org-general@example.local', $message['to']);
                $this->assertNotContains('bulk-visitor@example.local', $recipients);
                $this->assertLessThanOrEqual(2, count($message['bcc']));
                $content = $message['subject'] . "\n" . $message['body'];
                $this->assertStringNotContainsString('bulkAlice', $content);
                $this->assertStringNotContainsString('bulkBob', $content);
                $this->assertStringNotContainsString('bulkVisitor', $content);
                $this->assertStringNotContainsString('bulk-alice@example.local', $content);
                $this->assertStringNotContainsString('bulk-bob@example.local', $content);
                $this->assertStringNotContainsString('bulk-visitor@example.local', $content);
                $this->assertStringContainsString('Bulk neutral event', $content);
                $allBcc = array_merge($allBcc, $message['bcc']);
            }
            sort($allBcc);
            $expectedBcc = array('bulk-alice-second@example.local', 'bulk-alice@example.local', 'bulk-bob@example.local');
            sort($expectedBcc);
            $this->assertSame($expectedBcc, $allBcc);
        } finally {
            ReminderCapturingSystemMail::reset();
            $this->restoreMailSettings($oldSettings);
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox Single mode sends personalized reminders per address and never adds the logged-in visitor
     */
    public function testSingleReminderUsesPersonalizedMailAndNoVisitorRecipient(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Single reminder role', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'singleAlice', 'single-alice@example.local');
        $visitor = $this->createUserWithEmail($fixture, 'singleVisitor', 'single-visitor@example.local');
        $secondEmailFieldId = $this->createSecondEmailProfileField($fixture);
        $this->getDatabase()->queryPrepared(
            'INSERT INTO ' . TBL_USER_DATA . ' (usd_usr_id, usd_usf_id, usd_value) VALUES (?, ?, ?)',
            array((int) $alice['usr_id'], $secondEmailFieldId, 'single-alice-second@example.local')
        );
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);

        $event = $this->createEventWithReminder('Single neutral event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole): void {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles(array((int) $eligibleRole['rol_id']));
        });
        $this->setReminderTemplate(
            "#subject# Personal reminder #user_last_name#\n#content# Hello #user_first_name# #user_last_name#, event #event_name#"
        );

        $oldSettings = $this->captureMailSettings();
        $settings = $GLOBALS['gSettingsManager'];
        $settings->set('mail_sending_mode', Email::SENDINGMODE_SINGLE);
        $settings->set('mail_send_to_all_addresses', 1);
        $settings->set('mail_html_registered_users', 0);
        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        unset($GLOBALS['gDisableEmailSending']);
        ReminderCapturingSystemMail::reset();

        $visitorUser = new User($this->getDatabase(), $GLOBALS['gProfileFields'], (int) $visitor['usr_id']);
        $service = new ReminderTestService($this->getDatabase());

        try {
            $summary = $this->withCurrentUser($visitorUser, self::ORG_ID, true, static function () use ($service): ?string {
                return $service->runIfDue();
            });
            $this->assertStringContainsString('Sent 1 reminder(s)', (string) $summary);
            $messages = ReminderCapturingSystemMail::$messages;
            $this->assertCount(2, $messages);
            foreach ($messages as $message) {
                $this->assertCount(1, $message['to']);
                $this->assertContains($message['to'][0], array('single-alice@example.local', 'single-alice-second@example.local'));
                $this->assertSame(array(), $message['bcc']);
                $this->assertNotContains('single-visitor@example.local', array_merge($message['to'], $message['bcc'], $message['cc']));
                $this->assertStringContainsString('singleAlice', $message['body']);
                $this->assertStringNotContainsString('singleVisitor', $message['body']);
            }
        } finally {
            ReminderCapturingSystemMail::reset();
            $this->restoreMailSettings($oldSettings);
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox A successful address keeps the event claim even when another address of the same member fails
     */
    public function testMixedAddressFailureKeepsEventClaim(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Mixed address role', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'mixedAlice', 'mixed-alice@example.local');
        $secondEmailFieldId = $this->createSecondEmailProfileField($fixture);
        $this->getDatabase()->queryPrepared(
            'INSERT INTO ' . TBL_USER_DATA . ' (usd_usr_id, usd_usf_id, usd_value) VALUES (?, ?, ?)',
            array((int) $alice['usr_id'], $secondEmailFieldId, 'mixed-alice-second@example.local')
        );
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);
        $event = $this->createEventWithReminder('Mixed address event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole): void {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles(array((int) $eligibleRole['rol_id']));
        });

        $oldSettings = $this->captureMailSettings();
        $settings = $GLOBALS['gSettingsManager'];
        $settings->set('mail_sending_mode', Email::SENDINGMODE_SINGLE);
        $settings->set('mail_send_to_all_addresses', 1);
        $settings->set('mail_html_registered_users', 0);
        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        unset($GLOBALS['gDisableEmailSending']);
        ReminderCapturingSystemMail::reset();
        ReminderCapturingSystemMail::$failAddresses = array('mixed-alice-second@example.local');
        $service = new ReminderTestService($this->getDatabase());

        try {
            $summary = $this->asAdministrator(static function () use ($service): ?string {
                return $service->runIfDue();
            });
            $this->assertStringContainsString('Sent 1 reminder(s)', (string) $summary);
            $this->assertStringContainsString('1 failed', (string) $summary);
            $this->assertNotNull($this->eventReminderSentAt($event['dat_id']));
            $this->assertCount(2, ReminderCapturingSystemMail::$messages);

            $this->allowNextDailyRun();
            $nextSummary = $this->asAdministrator(static function () use ($service): ?string {
                return $service->runIfDue();
            });
            $this->assertNull($nextSummary);
            $this->assertCount(2, ReminderCapturingSystemMail::$messages);
        } finally {
            ReminderCapturingSystemMail::reset();
            $this->restoreMailSettings($oldSettings);
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox Lost membership after claiming releases the claim without sending a reminder
     */
    public function testRecipientEligibilityIsResolvedAfterClaim(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Late eligibility role', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'lateEligibilityAlice', 'late-eligibility-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);
        $event = $this->createEventWithReminder('Late eligibility event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole): void {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles(array((int) $eligibleRole['rol_id']));
        });

        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        unset($GLOBALS['gDisableEmailSending']);
        ReminderCapturingSystemMail::reset();
        $service = new ReminderTestService($this->getDatabase());
        $database = $this->getDatabase();
        $service->beforeResolve = static function (Event $event) use ($database, $alice, $eligibleRole): void {
            $database->queryPrepared(
                'UPDATE ' . TBL_MEMBERS . ' SET mem_end = ? WHERE mem_usr_id = ? AND mem_rol_id = ?',
                array(date('Y-m-d', strtotime(DATE_NOW . ' -1 day')), (int) $alice['usr_id'], (int) $eligibleRole['rol_id'])
            );
        };

        try {
            $summary = $this->asAdministrator(static function () use ($service): ?string {
                return $service->runIfDue();
            });
            $this->assertNull($summary);
            $this->assertSame(array(), ReminderCapturingSystemMail::$messages);
            $this->assertNull($this->eventReminderSentAt($event['dat_id']));
        } finally {
            ReminderCapturingSystemMail::reset();
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox A claim failure keeps the day retryable and reports a failure instead of nothing due
     */
    public function testClaimFailureKeepsDayRetryableAndReportsFailure(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Claim failure role', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'claimFailureAlice', 'claim-failure-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);
        $event = $this->createEventWithReminder('Claim failure event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole): void {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles(array((int) $eligibleRole['rol_id']));
        });

        $service = new ReminderTestService($this->getDatabase());
        $service->failClaim = true;
        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        unset($GLOBALS['gDisableEmailSending']);
        ReminderCapturingSystemMail::reset();

        try {
            $summary = $this->asAdministrator(static function () use ($service): ?string {
                return $service->runIfDue();
            });
            $this->assertNotNull($summary);
            $this->assertStringContainsString('Sent 0 reminder(s) for 0 event(s)', (string) $summary);
            $this->assertStringContainsString('1 failed', (string) $summary);
            $this->assertTrue($service->hasLastRunFailed());
            $this->assertNull($this->eventReminderSentAt($event['dat_id']));
            $this->assertSame(array(), ReminderCapturingSystemMail::$messages);

            $completedDate = $this->getDatabase()->queryPrepared(
                'SELECT prf_value FROM ' . TBL_PREFERENCES . ' WHERE prf_org_id = ? AND prf_name = ?',
                array(self::ORG_ID, EventReminderService::SETTING)
            )->fetchColumn();
            $this->assertNotSame(DATE_NOW, $completedDate === false ? '' : (string) $completedDate);
        } finally {
            ReminderCapturingSystemMail::reset();
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox HTML recipient placeholders are escaped in the final message sent to the transport
     */
    public function testHtmlRecipientPlaceholdersAreEscapedAtTransport(): void
    {
        $fixture = $this->getFixture();
        $eligibleRole = $fixture->createAndSaveRole('Html escaping role', self::ORG_ID);
        $alice = $this->createUserWithEmail($fixture, 'htmlEscapeAlice', 'html-escape-alice@example.local');
        $fixture->assignUserToRole($alice['usr_id'], $eligibleRole['rol_id']);
        $fieldId = (int) $this->getDatabase()->queryPrepared(
            'SELECT usf_id FROM ' . TBL_USER_FIELDS . ' WHERE usf_name_intern = ?',
            array('FIRST_NAME')
        )->fetchColumn();
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_USER_DATA . ' SET usd_value = ? WHERE usd_usr_id = ? AND usd_usf_id = ?',
            array('<a href="https://example.org">Click</a> #recipient_email#', (int) $alice['usr_id'], $fieldId)
        );
        $event = $this->createEventWithReminder('Html escaping event', date('Y-m-d', strtotime(DATE_NOW . ' +3 days')));
        $this->asAdministrator(function () use ($event, $eligibleRole): void {
            (new RolesRights($this->getDatabase(), 'event_participation', $event['dat_id']))
                ->addRoles(array((int) $eligibleRole['rol_id']));
        });
        $this->setReminderTemplate(
            "#subject# Reminder #event_name#\n#content# #recipient_firstname# | #user_first_name# | #event_name#"
        );

        $oldSettings = $this->captureMailSettings();
        $settings = $GLOBALS['gSettingsManager'];
        $settings->set('mail_sending_mode', Email::SENDINGMODE_SINGLE);
        $settings->set('mail_send_to_all_addresses', 0);
        $settings->set('mail_html_registered_users', 1);
        $previousDisableEmailSending = $GLOBALS['gDisableEmailSending'] ?? null;
        unset($GLOBALS['gDisableEmailSending']);
        ReminderCapturingSystemMail::reset();
        $service = new ReminderTestService($this->getDatabase());

        try {
            $summary = $this->asAdministrator(static function () use ($service): ?string {
                return $service->runIfDue();
            });
            $this->assertStringContainsString('Sent 1 reminder(s)', (string) $summary);
            $this->assertCount(1, ReminderCapturingSystemMail::$messages);
            $body = ReminderCapturingSystemMail::$messages[0]['body'];
            $this->assertStringContainsString('&lt;a href=&quot;https://example.org&quot;&gt;Click&lt;/a&gt;', $body);
            $this->assertStringNotContainsString('<a href="https://example.org">Click</a>', $body);
            // Profile data containing a placeholder token must not be expanded in a second pass.
            $this->assertStringContainsString('#recipient_email#', $body);
            $this->assertStringNotContainsString('html-escape-alice@example.local', $body);
        } finally {
            ReminderCapturingSystemMail::reset();
            $this->restoreMailSettings($oldSettings);
            if ($previousDisableEmailSending === null) {
                unset($GLOBALS['gDisableEmailSending']);
            } else {
                $GLOBALS['gDisableEmailSending'] = $previousDisableEmailSending;
            }
        }
    }

    /**
     * @testdox The default event editor renders the reminder days field and keeps an explicit zero
     */
    public function testEventEditorRendersReminderDaysAndExplicitZero(): void
    {
        $fixture = $this->getFixture();
        $category = $fixture->createAndSaveCategory('Reminder form calendar', 'EVT', self::ORG_ID);
        $previousDefault = $GLOBALS['gSettingsManager']->getInt('events_reminder_days');
        $previousSession = $GLOBALS['gCurrentSession'] ?? null;
        $previousNavigation = $GLOBALS['gNavigation'] ?? null;
        $GLOBALS['gCurrentSession'] = new Session($this->getDatabase(), COOKIE_PREFIX);
        $GLOBALS['gNavigation'] = new Navigation();

        try {
            $GLOBALS['gSettingsManager']->set('events_reminder_days', '5');
            $this->asAdministrator(function (): void {
                $presenter = new EventFormPresenter();
                $presenter->createEditForm();
                $dom = new \DOMDocument();
                @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $presenter->getPageContent());
                $xpath = new \DOMXPath($dom);
                $inputs = $xpath->query('//input[@name="dat_reminder_days"]');
                $this->assertSame(1, $inputs->length);
                $this->assertSame('5', $inputs->item(0)->getAttribute('value'));
            });

            $event = $this->asAdministrator(function () use ($category): Event {
                return (new EventSaveService($this->getDatabase()))->saveData('', array(
                    'dat_headline' => 'Reminder form event',
                    'dat_location' => '',
                    'dat_all_day' => '0',
                    'event_from' => date('Y-m-d', strtotime(DATE_NOW . ' +5 days')),
                    'event_from_time' => '10:00',
                    'event_to' => date('Y-m-d', strtotime(DATE_NOW . ' +5 days')),
                    'event_to_time' => '12:00',
                    'cat_uuid' => $category['cat_uuid'],
                    'dat_max_members' => 0,
                    'event_participation_possible' => 0,
                    'event_deadline' => '',
                    'event_deadline_time' => '',
                    'dat_reminder_days' => 0
                ));
            });
            $this->assertSame(0, (int) $event->getValue('dat_reminder_days'));

            $this->asAdministrator(function () use ($event): void {
                $presenter = new EventFormPresenter();
                $presenter->createEditForm((string) $event->getValue('dat_uuid'));
                $dom = new \DOMDocument();
                @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $presenter->getPageContent());
                $xpath = new \DOMXPath($dom);
                $inputs = $xpath->query('//input[@name="dat_reminder_days"]');
                $this->assertSame(1, $inputs->length);
                $this->assertSame('0', $inputs->item(0)->getAttribute('value'));
            });
        } finally {
            $GLOBALS['gSettingsManager']->set('events_reminder_days', $previousDefault);
            $GLOBALS['gCurrentSession'] = $previousSession;
            $GLOBALS['gNavigation'] = $previousNavigation;
        }
    }

    /**
     * @testdox A series update resets moved reminders inside its transaction and keeps modified occurrences
     */
    public function testSeriesUpdateResetsMovedRemindersAndKeepsModifiedOccurrence(): void
    {
        $fixture = $this->getFixture();
        $category = $fixture->createAndSaveCategory('Reminder series calendar', 'EVT', self::ORG_ID);
        $start = date('Y-m-d', strtotime(DATE_NOW . ' +5 days'));
        $values = array(
            'dat_headline' => 'Reminder series event',
            'dat_location' => '',
            'dat_all_day' => '0',
            'event_from' => $start,
            'event_from_time' => '10:00',
            'event_to' => $start,
            'event_to_time' => '12:00',
            'cat_uuid' => $category['cat_uuid'],
            'dat_max_members' => 0,
            'event_participation_possible' => 0,
            'event_deadline' => '',
            'event_deadline_time' => '',
            'dat_reminder_days' => 3,
            'event_recurrence_frequency' => 'daily',
            'event_recurrence_interval' => 1,
            'event_recurrence_end_type' => 'count',
            'event_recurrence_count' => 3
        );

        $event = $this->asAdministrator(static function () use ($values): Event {
            return (new EventSaveService($GLOBALS['gDb']))->saveData('', $values);
        });
        $recurrenceId = (int) $event->getValue('dat_evr_id');
        $rows = $this->getDatabase()->queryPrepared(
            'SELECT dat_id FROM ' . TBL_EVENTS . ' WHERE dat_evr_id = ? ORDER BY dat_begin',
            array($recurrenceId)
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(3, $rows);
        $modifiedId = (int) $rows[2];
        foreach ($rows as $rowId) {
            $this->getDatabase()->queryPrepared(
                'UPDATE ' . TBL_EVENTS . ' SET dat_reminder_sent = ? WHERE dat_id = ?',
                array(DATETIME_NOW, (int) $rowId)
            );
        }
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_EVENTS . ' SET dat_recurrence_status = ? WHERE dat_id = ?',
            array('modified', $modifiedId)
        );

        $values['event_from_time'] = '14:00';
        $values['event_to_time'] = '16:00';
        $this->asAdministrator(function () use ($event, $values): void {
            (new EventSaveService($this->getDatabase()))
                ->saveData((string) $event->getValue('dat_uuid'), $values, '', false, 'series');
        });

        $updated = $this->getDatabase()->queryPrepared(
            'SELECT dat_id, dat_begin, dat_reminder_sent FROM ' . TBL_EVENTS . ' WHERE dat_evr_id = ? ORDER BY dat_id',
            array($recurrenceId)
        )->fetchAll();
        $byId = array();
        foreach ($updated as $row) {
            $byId[(int) $row['dat_id']] = $row;
        }
        $this->assertSame('10:00:00', (string) substr((string) $byId[$modifiedId]['dat_begin'], 11));
        $this->assertNotNull($byId[$modifiedId]['dat_reminder_sent']);
        foreach ($byId as $id => $row) {
            if ($id === $modifiedId) {
                continue;
            }
            $this->assertSame('14:00:00', (string) substr((string) $row['dat_begin'], 11));
            $this->assertNull($row['dat_reminder_sent']);
        }
    }

    /**
     * @testdox A failed series update rolls back moved reminder resets and keeps the modified occurrence
     */
    public function testSeriesUpdateRollbackKeepsReminderStateAndModifiedOccurrence(): void
    {
        $database = $this->getDatabase();
        $categoryId = $this->categoryId('EVT');
        $categoryUuid = (string) $database->queryPrepared(
            'SELECT cat_uuid FROM ' . TBL_CATEGORIES . ' WHERE cat_id = ?',
            array($categoryId)
        )->fetchColumn();
        $startDate = date('Y-m-d', strtotime(DATE_NOW . ' +5 days'));
        $sentAt = DATETIME_NOW;
        $recurrenceId = 0;
        $masterId = 0;
        $masterUuid = (string) Uuid::uuid4();

        // Commit the test isolation transaction first. The service rollback must hit the real
        // series transaction without wiping the fixture that is inspected afterwards.
        $database->endTransaction();

        try {
            $database->queryPrepared(
                'INSERT INTO ' . TBL_EVENTS . '
                    (dat_cat_id, dat_uuid, dat_headline, dat_begin, dat_end, dat_recurrence_original_begin,
                     dat_recurrence_status, dat_recurrence_scope, dat_reminder_days, dat_reminder_sent)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                array(
                    $categoryId,
                    $masterUuid,
                    'Reminder rollback series',
                    $startDate . ' 10:00:00',
                    $startDate . ' 12:00:00',
                    $startDate . ' 10:00:00',
                    'master',
                    'series',
                    3,
                    $sentAt
                )
            );
            $masterId = $database->lastInsertId();
            $database->queryPrepared(
                'INSERT INTO ' . TBL_EVENT_RECURRENCES . '
                    (evr_uuid, evr_dat_id_master, evr_frequency, evr_interval, evr_end_type, evr_count, evr_timezone)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                array((string) Uuid::uuid4(), $masterId, 'daily', 1, 'count', 3, 'UTC')
            );
            $recurrenceId = $database->lastInsertId();
            $database->queryPrepared(
                'UPDATE ' . TBL_EVENTS . ' SET dat_evr_id = ? WHERE dat_id = ?',
                array($recurrenceId, $masterId)
            );
            foreach (array(1 => 'generated', 2 => 'modified') as $offset => $status) {
                $day = date('Y-m-d', strtotime($startDate . ' +' . $offset . ' day'));
                $database->queryPrepared(
                    'INSERT INTO ' . TBL_EVENTS . '
                        (dat_cat_id, dat_evr_id, dat_uuid, dat_headline, dat_begin, dat_end,
                         dat_recurrence_original_begin, dat_recurrence_status, dat_recurrence_scope,
                         dat_reminder_days, dat_reminder_sent)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    array(
                        $categoryId,
                        $recurrenceId,
                        (string) Uuid::uuid4(),
                        'Reminder rollback series',
                        $day . ' 10:00:00',
                        $day . ' 12:00:00',
                        $day . ' 10:00:00',
                        $status,
                        'series',
                        3,
                        $sentAt
                    )
                );
            }

            $values = array(
                'dat_headline' => 'Reminder rollback series',
                'dat_location' => '',
                'dat_all_day' => '0',
                'event_from' => $startDate,
                'event_from_time' => '14:00',
                'event_to' => $startDate,
                'event_to_time' => '16:00',
                'cat_uuid' => $categoryUuid,
                'dat_max_members' => 0,
                'event_participation_possible' => 0,
                'event_deadline' => '',
                'event_deadline_time' => '',
                'dat_reminder_days' => 3,
                'event_recurrence_frequency' => 'daily',
                'event_recurrence_interval' => 1,
                'event_recurrence_end_type' => 'count',
                'event_recurrence_count' => 3
            );
            $service = new FailingSeriesReminderSaveService($database);
            $service->failAfterReminderReset = true;

            try {
                $this->asAdministrator(static function () use ($service, $masterUuid, $values): void {
                    $service->saveData($masterUuid, $values, '', false, 'series');
                });
                $this->fail('The injected failure must abort the series update.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Simulated failure after reminder reset', $exception->getMessage());
            }
            $this->assertFalse($database->isInTransaction());

            $rows = $database->queryPrepared(
                'SELECT dat_id, dat_begin, dat_recurrence_status, dat_reminder_sent
                   FROM ' . TBL_EVENTS . '
                  WHERE dat_evr_id = ?
               ORDER BY dat_begin',
                array($recurrenceId)
            )->fetchAll();
            $this->assertCount(3, $rows);
            $expectedStatuses = array('master', 'generated', 'modified');
            foreach ($rows as $index => $row) {
                $expectedDay = date('Y-m-d', strtotime($startDate . ' +' . $index . ' day'));
                $this->assertSame($expectedDay . ' 10:00:00', (string) $row['dat_begin']);
                $this->assertSame($expectedStatuses[$index], (string) $row['dat_recurrence_status']);
                $this->assertNotNull($row['dat_reminder_sent']);
            }
        } finally {
            if ($database->isInTransaction()) {
                $database->rollback();
            }
            if ($recurrenceId > 0) {
                $database->queryPrepared(
                    'DELETE FROM ' . TBL_EVENTS . ' WHERE dat_evr_id = ? AND dat_id <> ?',
                    array($recurrenceId, $masterId)
                );
                $database->queryPrepared('DELETE FROM ' . TBL_EVENT_RECURRENCES . ' WHERE evr_id = ?', array($recurrenceId));
            }
            if ($masterId > 0) {
                $database->queryPrepared('DELETE FROM ' . TBL_EVENTS . ' WHERE dat_id = ?', array($masterId));
            }
            $settings = $GLOBALS['gSettingsManager'];
            $settings->set('system_notifications_enabled', $this->previousNotificationsEnabled);
            $settings->set('events_module_enabled', $this->previousEventsModuleEnabled);
            $settings->set('mail_sender_email', $this->previousMailSenderEmail);
            $settings->set('mail_sender_name', $this->previousMailSenderName);
            $database->startTransaction();
        }
    }
}

/**
 * Event save service that can fail after the reminder reset inside the series transaction.
 */
class FailingSeriesReminderSaveService extends EventSaveService
{
    /** @var bool Whether to throw after resetting moved series reminders. */
    public bool $failAfterReminderReset = false;

    /**
     * @param int $recurrenceId Recurrence id.
     * @param array<int,array{dat_begin:string,dat_reminder_days:int}> $snapshots Reminder state before the update.
     */
    protected function resetMovedSeriesReminders(int $recurrenceId, array $snapshots): void
    {
        parent::resetMovedSeriesReminders($recurrenceId, $snapshots);
        if ($this->failAfterReminderReset) {
            throw new \RuntimeException('Simulated failure after reminder reset');
        }
    }
}

/**
 * System mail test double that records the final message and can fail selected addresses.
 */
class ReminderCapturingSystemMail extends SystemMail
{
    /** @var array<int,array{subject:string,body:string,to:array<int,string>,bcc:array<int,string>,cc:array<int,string>}> */
    public static array $messages = array();
    /** @var array<int,string> */
    public static array $failAddresses = array();

    /**
     * Clear captured messages and configured failures.
     */
    public static function reset(): void
    {
        self::$messages = array();
        self::$failAddresses = array();
    }

    /**
     * Capture the prepared PHPMailer message and simulate transport success or failure.
     *
     * @return bool
     * @throws \PHPMailer\PHPMailer\Exception
     */
    public function send(): bool
    {
        $to = array_map(static fn(array $address): string => (string) $address[0], $this->to);
        $bcc = array_map(static fn(array $address): string => (string) $address[0], $this->bcc);
        $cc = array_map(static fn(array $address): string => (string) $address[0], $this->cc);
        self::$messages[] = array(
            'subject' => (string) $this->Subject,
            'body' => (string) $this->Body,
            'to' => $to,
            'bcc' => $bcc,
            'cc' => $cc
        );
        foreach (array_merge($to, $bcc, $cc) as $address) {
            if (in_array($address, self::$failAddresses, true)) {
                throw new \PHPMailer\PHPMailer\Exception('Simulated delivery failure for ' . $address);
            }
        }
        return true;
    }
}

/**
 * Reminder service test double with controllable mail capture and test seams.
 */
class ReminderTestService extends EventReminderService
{
    /** @var callable|null */
    public $beforeResolve = null;
    /** @var bool Whether claimEvent() should throw a simulated failure. */
    public bool $failClaim = false;
    private Database $testDatabase;

    /**
     * @param Database $database Database connection.
     */
    public function __construct(Database $database)
    {
        parent::__construct($database);
        $this->testDatabase = $database;
    }

    /**
     * @return SystemMail
     */
    protected function createSystemMail(): SystemMail
    {
        return new ReminderCapturingSystemMail($this->testDatabase);
    }

    /**
     * @param int $eventId Event ID.
     * @param string $claimedAt Claim timestamp.
     * @return bool
     */
    protected function claimEvent(int $eventId, string $claimedAt): bool
    {
        if ($this->failClaim) {
            throw new \RuntimeException('Simulated claim failure');
        }

        return parent::claimEvent($eventId, $claimedAt);
    }

    /**
     * @param Event $event Freshly loaded event.
     * @return array<int,array{usr_id:int,usr_uuid:string}>
     */
    protected function resolveRecipients(Event $event): array
    {
        if (is_callable($this->beforeResolve)) {
            $callback = $this->beforeResolve;
            $this->beforeResolve = null;
            $callback($event);
        }

        return parent::resolveRecipients($event);
    }
}
