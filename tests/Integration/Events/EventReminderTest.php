<?php
/**
 * Event reminder tests
 *
 * Reminder state is stored once per event. The tests cover the event claim, the daily gate,
 * duplicate suppression, the due window, invited event-role members and the mail customisation.
 */

namespace Admidio\Tests\Integration\Events;

use Admidio\Events\Entity\Event;
use Admidio\Events\Repository\EventReminderRepository;
use Admidio\Events\Service\EventReminderService;
use Admidio\Events\Service\EventSaveService;
use Admidio\Events\ValueObject\Participants;
use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Email;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\SystemMail;
use Admidio\ProfileFields\Entity\ProfileField;
use Admidio\Roles\Entity\Membership;
use Admidio\Roles\Entity\Role;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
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

    protected function setUp(): void
    {
        parent::setUp();

        $settings = $GLOBALS['gSettingsManager'];
        $this->previousNotificationsEnabled = $settings->getBool('system_notifications_enabled') ? 1 : 0;
        $this->previousEventsModuleEnabled = $settings->getInt('events_module_enabled');
        $this->previousMailSenderEmail = $settings->getString('mail_sender_email');
        $this->previousMailSenderName = $settings->getString('mail_sender_name');

        $settings->set('system_notifications_enabled', 1);
        $settings->set('events_module_enabled', 1);
        $settings->set('mail_sender_email', 'admin@example.org');
        $settings->set('mail_sender_name', 'Admidio Test');
    }

    protected function tearDown(): void
    {
        $settings = $GLOBALS['gSettingsManager'];
        $settings->set('system_notifications_enabled', $this->previousNotificationsEnabled);
        $settings->set('events_module_enabled', $this->previousEventsModuleEnabled);
        $settings->set('mail_sender_email', $this->previousMailSenderEmail);
        $settings->set('mail_sender_name', $this->previousMailSenderName);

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
}
