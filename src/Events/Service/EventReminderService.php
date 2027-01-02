<?php
namespace Admidio\Events\Service;

use Admidio\Events\Entity\Event;
use Admidio\Events\Repository\EventReminderRepository;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Email;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\SystemMail;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Users\Entity\User;
use Throwable;

/**
 * Send reminder emails for upcoming events.
 *
 * The reminder state is stored in dat_reminder_sent on the event. The service uses the
 * Maintenance job **event-reminders** and the request_finished action, so it works with or without
 * a cron job. Reminders run at most once per day and per organization.
 *
 * Delivery follows the organization's global mail sending mode: single mode sends personalized
 * mails per member, bundled mode sends shared recipient-neutral mails through Email's batch logic.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class EventReminderService
{
    public const SETTING = 'events_reminder_date';
    public const LOCK_SETTING = 'events_reminder_lock';

    /** Seconds after which a lock of a run that did not finish counts as abandoned. */
    public const LOCK_TIMEOUT = 3600;

    /** Seconds a failed or budget-limited run waits before it is repeated, except by the cron job. */
    public const RETRY_DELAY = 900;

    /** The mark of a lock that only makes a failed run wait. */
    private const RETRY_MARK = 'retry';

    private const DEFAULT_TIME_BUDGET_SECONDS = 45;
    private const REQUEST_TIME_BUDGET_SECONDS = 10;

    private Database $database;
    private EventReminderRepository $repository;
    private bool $lastRunFailed = false;

    /**
     * @param Database $database Database connection of the current organization.
     */
    public function __construct(Database $database)
    {
        $this->database = $database;
        $this->repository = new EventReminderRepository($database);
    }

    /**
     * Return whether the last runIfDue() call had at least one failure.
     *
     * @return bool
     */
    public function hasLastRunFailed(): bool
    {
        return $this->lastRunFailed;
    }

    /**
     * Create the system mail object used for reminder mails.
     *
     * Kept overridable so tests can inspect the final message passed to the transport.
     *
     * @return SystemMail
     */
    protected function createSystemMail(): SystemMail
    {
        return new SystemMail($this->database);
    }

    /**
     * Send all reminders that are due for the current organization.
     *
     * @param bool $dryRun Only count the reminders, do not send mails and do not write state.
     * @param bool $ignoreRetryDelay Repeat a failed run at once instead of after RETRY_DELAY, as
     *                               the maintenance job does. A run that is working is never joined.
     * @param int $timeBudgetSeconds Stop claiming new events after this many seconds. The current
     *                               event is completed; remaining events stay due for the next run.
     * @return string|null Summary message, or null if nothing is due.
     * @throws Throwable If the run as a whole fails.
     */
    public function runIfDue(
        bool $dryRun = false,
        bool $ignoreRetryDelay = false,
        int $timeBudgetSeconds = self::DEFAULT_TIME_BUDGET_SECONDS
    ): ?string {
        global $gSettingsManager;

        $this->lastRunFailed = false;

        if (!$gSettingsManager->getBool('system_notifications_enabled')
            || $gSettingsManager->getInt('events_module_enabled') === 0) {
            return null;
        }

        $today = DATE_NOW;
        if (!$dryRun && !self::mayBeDue($today)) {
            return null;
        }

        $lock = null;
        try {
            if (!$dryRun) {
                $lock = $this->lock($ignoreRetryDelay);
                if ($lock === null) {
                    return null;
                }

                // mayBeDue() reads the possibly session-cached value. Re-read the database after
                // the lock so a run that another process completed meanwhile does not do the work
                // again. The finally block releases the lock on the early return as well.
                $lastRun = $this->readPreference(self::SETTING);
                if ($lastRun !== false && (string) $lastRun >= $today) {
                    // Refresh the cached preference as well, otherwise every request of this
                    // session would keep passing mayBeDue() and take the lock just to return here.
                    $gSettingsManager->has(self::SETTING, true);
                    return null;
                }
            }

            $startedAt = microtime(true);
            $eventIds = $this->repository->getDueEventIds();
            $timeBudgetSeconds = max(0, $timeBudgetSeconds);
            $budgetReached = false;
            $sent = 0;
            $failed = 0;
            $skipped = 0;
            $retryableFailure = false;
            $processedEvents = 0;
            $templateAvailable = null;

            foreach ($eventIds as $eventId) {
                if ((microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                    $budgetReached = true;
                    break;
                }

                $claimedAt = null;
                $claimOwned = false;
                $sentForEvent = 0;
                $failedForEvent = 0;

                try {
                    if ($dryRun) {
                        $event = new Event($this->database, $eventId);
                        if ($event->deadlineExceeded() || $event->participantLimitReached()) {
                            continue;
                        }

                        $recipients = $this->resolveRecipients($event);
                        if (count($recipients) === 0) {
                            continue;
                        }

                        $processedEvents++;
                        if ($templateAvailable === null) {
                            $templateAvailable = $this->isReminderTemplateAvailable();
                        }
                        foreach ($recipients as $recipient) {
                            if (!$templateAvailable) {
                                $skipped++;
                                continue;
                            }
                            $dryRunMail = $this->createSystemMail();
                            if ($dryRunMail->addRecipientsByUser((string) $recipient['usr_uuid']) > 0) {
                                $sent++;
                            } else {
                                $skipped++;
                            }
                        }
                        continue;
                    }

                    $claimedAt = DATETIME_NOW;
                    if (!$this->claimEvent($eventId, $claimedAt)) {
                        $claimedAt = null;
                        continue;
                    }
                    $claimOwned = true;

                    // Re-read after the claim and resolve all rights and recipients only now.
                    // Another process may have changed memberships, approvals or calendar rights
                    // since the due query.
                    $event = new Event($this->database, $eventId);
                    if (!$this->repository->isEventStillDue($eventId)
                        || $event->deadlineExceeded()
                        || $event->participantLimitReached()) {
                        $this->repository->releaseEvent($eventId, $claimedAt);
                        continue;
                    }

                    $recipients = $this->resolveRecipients($event);
                    if (count($recipients) === 0) {
                        $this->repository->releaseEvent($eventId, $claimedAt);
                        continue;
                    }

                    $processedEvents++;
                    $sendingMode = $gSettingsManager->getInt('mail_sending_mode');
                    if ($sendingMode === Email::SENDINGMODE_SINGLE) {
                        foreach ($recipients as $recipient) {
                            $userId = (int) $recipient['usr_id'];
                            $result = $this->sendReminder($event, $userId, (string) $recipient['usr_uuid']);
                            if ($result['skipped']) {
                                $skipped++;
                                continue;
                            }
                            if ($result['delivered']) {
                                $sent++;
                                $sentForEvent++;
                            }
                            if ($result['failed']) {
                                $failed++;
                                $failedForEvent++;
                            }
                            if ($result['error'] !== null) {
                                $this->logError(
                                    'Could not send event reminder for event ID ' . $eventId
                                    . ' to user ID ' . $userId . ': ' . $result['error']
                                );
                            }
                        }
                    } else {
                        $result = $this->sendBulkReminder($event, $recipients);
                        $sent += $result['sent'];
                        $sentForEvent += $result['sent'];
                        $failed += $result['failed'];
                        $failedForEvent += $result['failed'];
                        $skipped += $result['skipped'];
                        if ($result['error'] !== null) {
                            $this->logError(
                                'Could not send event reminder for event ID ' . $eventId
                                . ': ' . $result['error']
                            );
                        }
                    }

                    // A total failure can be retried. A partially delivered event keeps its claim
                    // to avoid duplicate mails for the recipients that already received one.
                    if ($sentForEvent === 0 && $failedForEvent > 0) {
                        $this->repository->releaseEvent($eventId, $claimedAt);
                        $retryableFailure = true;
                    }
                } catch (Throwable $exception) {
                    if ($claimOwned && $claimedAt !== null) {
                        if ($sentForEvent === 0) {
                            try {
                                $this->repository->releaseEvent($eventId, $claimedAt);
                            } catch (Throwable) {
                                // The next run simply sees the still claimed event.
                            }
                            $retryableFailure = true;
                        }
                    } else {
                        // A failure before the claim must leave the day retryable as well.
                        $retryableFailure = true;
                    }
                    $failed++;
                    $this->logError(
                        'Error processing event reminder for event ID ' . $eventId . ': ' . $exception->getMessage()
                    );
                }
            }

            $this->lastRunFailed = $failed > 0;

            if (!$dryRun) {
                if ($budgetReached || $retryableFailure) {
                    // Leave the day unfinished and let the request route or a later cron run retry.
                    try {
                        $this->replacePreference(
                            self::LOCK_SETTING,
                            $lock,
                            self::lockValue(time() + self::RETRY_DELAY, self::RETRY_MARK)
                        );
                    } catch (Throwable) {
                        // Without the delay the next request simply tries again.
                    }
                } else {
                    $gSettingsManager->set(self::SETTING, $today);
                }
            }

            if ($processedEvents === 0 && $failed === 0) {
                return null;
            }

            $summary = ($dryRun ? 'Would send ' : 'Sent ') . $sent . ' reminder(s) for '
                . $processedEvents . ' event(s).';
            if ($skipped > 0) {
                $summary .= ' ' . $skipped . ' skipped.';
            }
            if ($failed > 0) {
                $summary .= ' ' . $failed . ' failed.';
            }
            if ($budgetReached) {
                $summary .= ' Time budget reached.';
            }

            return $summary;
        } catch (Throwable $exception) {
            $this->lastRunFailed = true;
            if (!$dryRun && $lock !== null) {
                try {
                    $this->replacePreference(
                        self::LOCK_SETTING,
                        $lock,
                        self::lockValue(time() + self::RETRY_DELAY, self::RETRY_MARK)
                    );
                } catch (Throwable) {
                    // The next request will simply try again.
                }
            }
            throw $exception;
        } finally {
            if (!$dryRun && $lock !== null) {
                $this->unlock($lock);
            }
        }
    }

    /**
     * Whether today may still be due, judged by the settings of this request alone - cheap enough
     * for every request. The settings of a session may be cached; only a value that is today
     * already is conclusive, so true does not mean that a run will do anything.
     *
     * @param string|null $today Day to check, defaults to today.
     * @return bool Whether a run may have work to do.
     */
    public static function mayBeDue(?string $today = null): bool
    {
        global $gSettingsManager;

        if (!$gSettingsManager->getBool('system_notifications_enabled')
            || $gSettingsManager->getInt('events_module_enabled') === 0) {
            return false;
        }

        $today ??= DATE_NOW;
        $cached = $gSettingsManager->has(self::SETTING) ? $gSettingsManager->getString(self::SETTING) : '';

        return $cached === '' || $cached < $today;
    }

    /**
     * Run the due check for the request route and never let a failure reach the request.
     *
     * @param Database $db Database connection of the current organization.
     */
    public static function runIfDueSilently(Database $db): void
    {
        global $gLogger;

        try {
            (new self($db))->runIfDue(false, false, self::REQUEST_TIME_BUDGET_SECONDS);
        } catch (Throwable $exception) {
            $gLogger->warning(
                'The event reminder check failed; it is repeated in ' . intdiv(self::RETRY_DELAY, 60) . ' minutes.',
                array('message' => $exception->getMessage())
            );
        }
    }

    /**
     * Atomically claim an event for this run.
     *
     * @param int $eventId Event ID.
     * @param string $claimedAt Timestamp written to dat_reminder_sent.
     * @return bool Whether this run owns the claim.
     */
    protected function claimEvent(int $eventId, string $claimedAt): bool
    {
        return $this->repository->claimEvent($eventId, $claimedAt);
    }

    /**
     * Resolve the recipients that are currently allowed to receive a reminder.
     *
     * @param Event $event Freshly loaded event.
     * @return array<int,array{usr_id:int,usr_uuid:string}> Recipient IDs and UUIDs.
     * @throws Throwable
     */
    protected function resolveRecipients(Event $event): array
    {
        $eventId = (int) $event->getValue('dat_id');
        $eventRoleId = (int) $event->getValue('dat_rol_id');
        if ($eventRoleId <= 0) {
            return array();
        }

        $authorizedRoleIds = $this->filterAuthorizedRolesByCategoryView(
            $event,
            (new RolesRights($this->database, 'event_participation', $eventId))->getRolesIds()
        );

        return $this->repository->getRecipientUsers($eventRoleId, $authorizedRoleIds);
    }

    /**
     * Check whether the event reminder system-mail template has text.
     *
     * @return bool
     * @throws Throwable
     */
    private function isReminderTemplateAvailable(): bool
    {
        $mail = $this->createSystemMail();
        return $mail->getNeutralMailText('SYSMAIL_EVENT_REMINDER', (int) $GLOBALS['gCurrentOrgId']) !== '';
    }

    /**
     * Configure event-specific placeholders, HTML mode and the visible BCC recipient.
     *
     * @param SystemMail $mail Mail object to configure.
     * @param Event $event Event whose data is inserted.
     * @throws Throwable
     */
    private function configureReminderMail(SystemMail $mail, Event $event): void
    {
        global $gL10n, $gSettingsManager, $gTimezone, $gCurrentOrganization;

        $eventUrl = ADMIDIO_URL . FOLDER_MODULES . '/events.php?dat_uuid=' . $event->getValue('dat_uuid');
        $location = trim((string) $event->getValue('dat_location', 'database'));
        if ($location === '') {
            $location = $gL10n->get('SYS_UNKNOWN');
        }

        $calendar = $this->database->queryPrepared(
            'SELECT cat_name FROM ' . TBL_CATEGORIES . ' WHERE cat_id = ?',
            array((int) $event->getValue('dat_cat_id'))
        )->fetchColumn();
        $calendar = $calendar === false ? '' : (string) $calendar;
        if (Language::isTranslationStringId($calendar)) {
            $calendar = $gL10n->get($calendar);
        }
        if ($calendar === '') {
            $calendar = $gL10n->get('SYS_UNKNOWN');
        }

        $room = $gL10n->get('SYS_UNKNOWN');
        if ((int) $event->getValue('dat_room_id') > 0) {
            $roomName = $this->database->queryPrepared(
                'SELECT room_name FROM ' . TBL_ROOMS . ' WHERE room_id = ?',
                array((int) $event->getValue('dat_room_id'))
            )->fetchColumn();
            if ($roomName !== false && (string) $roomName !== '') {
                $room = (string) $roomName;
                if (Language::isTranslationStringId($room)) {
                    $room = $gL10n->get($room);
                }
            }
        }

        $htmlMail = $gSettingsManager->getBool('mail_html_registered_users');
        $eventName = (string) $event->getValue('dat_headline', 'database');
        $eventPeriod = $event->getDateTimePeriod();
        $eventTimezone = $gTimezone ?: date_default_timezone_get();

        // Values are passed as plain text. SystemMail escapes them for HTML bodies and keeps the
        // subject free of HTML entities.
        $mail->setCustomVariable('event_name', $eventName);
        $mail->setCustomVariable('event_period', $eventPeriod);
        $mail->setCustomVariable('event_calendar', $calendar);
        $mail->setCustomVariable('event_location', $location);
        $mail->setCustomVariable('event_room', $room);
        $mail->setCustomVariable('event_timezone', $eventTimezone);
        $safeEventUrl = htmlspecialchars($eventUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $mail->setCustomVariable(
            'event_url',
            $htmlMail ? '<a href="' . $safeEventUrl . '">' . $safeEventUrl . '</a>' : $eventUrl,
            $htmlMail
        );

        if ($htmlMail) {
            $mail->setHtmlMail();
        }

        $visibleEmail = '';
        if (isset($gCurrentOrganization)) {
            $visibleEmail = trim((string) $gCurrentOrganization->getValue('org_email_administrator', 'database'));
        }
        if ($visibleEmail === '') {
            $visibleEmail = trim((string) $gSettingsManager->getString('mail_sender_email'));
        }
        $mail->setBccVisibleRecipient($visibleEmail, $gL10n->get('SYS_ADMINISTRATOR'));
    }

    /**
     * Send one personalized reminder to the given user in single sending mode.
     *
     * @param Event $event Event whose data is inserted.
     * @param int $userId User ID.
     * @param string $userUuid User UUID used to resolve all valid addresses.
     * @return array{delivered:bool,failed:bool,skipped:bool,error:?string}
     */
    private function sendReminder(Event $event, int $userId, string $userUuid): array
    {
        global $gProfileFields;

        $result = array('delivered' => false, 'failed' => false, 'skipped' => false, 'error' => null);

        try {
            $user = new User($this->database, $gProfileFields, $userId);
            $mail = $this->createSystemMail();
            if ($mail->addRecipientsByUser($userUuid) === 0) {
                $result['skipped'] = true;
                return $result;
            }
            $this->configureReminderMail($mail, $event);

            try {
                if ($mail->sendSystemMail('SYSMAIL_EVENT_REMINDER', $user)) {
                    $result['delivered'] = true;
                } else {
                    // Missing/disabled system-mail text is a skipped recipient, not a failure.
                    $result['skipped'] = true;
                }
            } catch (Throwable $exception) {
                $result['failed'] = true;
                $result['error'] = $exception->getMessage();
                // Another address of the same member may already have received the mail.
                $result['delivered'] = $mail->hasSuccessfulDeliveries();
            }
        } catch (Throwable $exception) {
            $result['failed'] = true;
            $result['error'] = $exception->getMessage();
        }

        return $result;
    }

    /**
     * Send one recipient-neutral bundled reminder for all deliverable members of an event.
     *
     * The global mail sending mode and batch size are applied by Email::deliver().
     *
     * @param Event $event Event whose members are reminded.
     * @param array<int,array{usr_id:int,usr_uuid:string}> $recipients Eligible members.
     * @return array{sent:int,failed:int,skipped:int,error:?string}
     */
    private function sendBulkReminder(Event $event, array $recipients): array
    {
        $result = array('sent' => 0, 'failed' => 0, 'skipped' => 0, 'error' => null);

        if (!$this->isReminderTemplateAvailable()) {
            $result['skipped'] = count($recipients);
            return $result;
        }

        $mail = $this->createSystemMail();
        $this->configureReminderMail($mail, $event);

        $emailToUserId = array();
        foreach ($recipients as $recipient) {
            $userId = (int) $recipient['usr_id'];
            $beforeCount = count($mail->getRecipients());
            $mail->addRecipientsByUser((string) $recipient['usr_uuid']);
            $newRecipients = array_slice($mail->getRecipients(), $beforeCount);
            if (count($newRecipients) === 0) {
                $result['skipped']++;
                continue;
            }
            foreach ($newRecipients as $newRecipient) {
                $emailToUserId[(string) $newRecipient['email']] = $userId;
            }
        }

        if (count($emailToUserId) === 0) {
            return $result;
        }

        try {
            if (!$mail->sendNeutralSystemMail('SYSMAIL_EVENT_REMINDER', (int) $GLOBALS['gCurrentOrgId'])) {
                $result['skipped'] = count($recipients);
                return $result;
            }
            $result['sent'] = count(array_unique(array_values($emailToUserId)));
            return $result;
        } catch (Throwable $exception) {
            $result['error'] = $exception->getMessage();
            $successfulUsers = array();
            $failedUsers = array();
            foreach ($mail->getDeliveryOutcomes() as $outcome) {
                $email = (string) $outcome['email'];
                if (!isset($emailToUserId[$email])) {
                    continue;
                }
                $userId = $emailToUserId[$email];
                if (!empty($outcome['success'])) {
                    $successfulUsers[$userId] = true;
                } else {
                    $failedUsers[$userId] = true;
                }
            }
            $result['sent'] = count($successfulUsers);
            $result['failed'] = count($failedUsers);
            if ($result['failed'] === 0 && $result['sent'] === 0) {
                // The transport failed before recording outcomes for any recipient.
                $result['failed'] = count(array_unique(array_values($emailToUserId)));
            }
            return $result;
        }
    }

    /**
     * Remove authorized participation roles that may no longer view the event's calendar.
     *
     * EventSaveService enforces at save time that participation roles are a subset of the
     * category_view roles when the calendar is restricted. Recheck that invariant at send time so
     * later permission changes are respected.
     *
     * @param Event $event Event whose category visibility should be checked.
     * @param array<int,int> $authorizedRoleIds Roles currently configured for event participation.
     * @return array<int,int> Authorized role IDs that are still allowed to view the event category.
     * @throws Throwable
     */
    private function filterAuthorizedRolesByCategoryView(Event $event, array $authorizedRoleIds): array
    {
        $authorizedRoleIds = array_map('intval', $authorizedRoleIds);
        $categoryViewRoles = array_map(
            'intval',
            (new RolesRights($this->database, 'category_view', (int) $event->getValue('dat_cat_id')))->getRolesIds()
        );

        if (count($categoryViewRoles) === 0) {
            return $authorizedRoleIds;
        }

        return array_values(array_intersect($authorizedRoleIds, $categoryViewRoles));
    }

    /**
     * The value of a lock: the time until which it holds, and a mark that tells the locks apart.
     *
     * @param int $until Unix timestamp until which the lock is held.
     * @param string $mark Marker that distinguishes a working lock from a retry delay.
     * @return string
     */
    private static function lockValue(int $until, string $mark): string
    {
        return date('Y-m-d H:i:s', $until) . ' ' . $mark;
    }

    /**
     * Take the lock of the current organization, unless it is held. A lock holds until the time it
     * names, so the lock of a run that was killed expires after LOCK_TIMEOUT.
     *
     * @param bool $ignoreRetryDelay Take a lock that only makes a failed run wait.
     * @return string|null The lock value needed by unlock(), or null if the lock is held.
     * @throws Throwable
     */
    private function lock(bool $ignoreRetryDelay = false): ?string
    {
        global $gCurrentOrgId;

        $now = time();
        $lock = self::lockValue($now + self::LOCK_TIMEOUT, bin2hex(random_bytes(4)));
        $current = $this->readPreference(self::LOCK_SETTING);

        if ($current === false) {
            $inserted = $this->database->queryPrepared(
                'INSERT INTO ' . TBL_PREFERENCES . ' (prf_org_id, prf_name, prf_value) VALUES (?, ?, ?)',
                array((int) $gCurrentOrgId, self::LOCK_SETTING, $lock),
                false
            );
            return $inserted === false ? null : $lock;
        }

        $current = (string) $current;
        $held = $current !== '' && (int) strtotime(substr($current, 0, 19)) > $now;
        if ($held && !($ignoreRetryDelay && str_ends_with($current, ' ' . self::RETRY_MARK))) {
            return null;
        }

        return $this->replacePreference(self::LOCK_SETTING, $current, $lock) ? $lock : null;
    }

    /**
     * Release the lock, unless another run took it over in the meantime.
     *
     * @param string $lock Lock value returned by lock().
     * @throws Throwable
     */
    private function unlock(string $lock): void
    {
        $this->replacePreference(self::LOCK_SETTING, $lock, '');
    }

    /**
     * The value of a preference of the current organization, read from the database and not from
     * the settings of the session, or false if there is none.
     *
     * @param string $name Preference name.
     * @return string|false
     * @throws Throwable
     */
    private function readPreference(string $name): string|false
    {
        global $gCurrentOrgId;

        $value = $this->database->queryPrepared(
            'SELECT prf_value FROM ' . TBL_PREFERENCES . ' WHERE prf_org_id = ? AND prf_name = ?',
            array((int) $gCurrentOrgId, $name)
        )->fetchColumn();

        return $value === false ? false : (string) $value;
    }

    /**
     * Change a preference of the current organization from $expected to $value, but only if it
     * still has the value $expected.
     *
     * @param string $name Preference name.
     * @param string $expected Value the preference must still have.
     * @param string $value New value.
     * @return bool Whether the preference was changed.
     * @throws Throwable
     */
    private function replacePreference(string $name, string $expected, string $value): bool
    {
        global $gCurrentOrgId;

        return $this->database->queryPrepared(
            'UPDATE ' . TBL_PREFERENCES . ' SET prf_value = ?
              WHERE prf_org_id = ? AND prf_name = ? AND prf_value = ?',
            array($value, (int) $gCurrentOrgId, $name, $expected)
        )->rowCount() === 1;
    }

    /**
     * @param string $message Error message.
     */
    private function logError(string $message): void
    {
        global $gLogger;

        $gLogger->error($message);
    }
}
