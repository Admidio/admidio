<?php
/**
 * The updater's own login. It is the fallback while maintenance mode is on and Admidio cannot be
 * used: to continue an update from another device, or after the updater cookie was lost. Before
 * that, the updater uses the Admidio login.
 *
 * It checks what the Admidio login checks, with plain database reads: a valid user, the password in
 * the hash formats Admidio uses (an MD5 hash of a very old version is refused with the hint to log
 * in to Admidio once), the code of the authenticator app when two-factor authentication is set up
 * (RFC 6238: SHA-1, 6 digits, 30 seconds, one step tolerance), that Admidio has not locked the
 * account, and an active administrator membership in an organization without a parent. The
 * code is asked for if any organization where the user is an administrator uses two-factor authentication.
 *
 * Every failure says the same thing; every attempt is written to login.log; after
 * MAX_LOGIN_FAILURES failures within LOGIN_WINDOW seconds no login is accepted for LOGIN_BLOCK
 * seconds, counted for the whole installation.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

declare(strict_types=1);

namespace AdmidioCoreUpdater;

use PDO;

const MAX_LOGIN_FAILURES = 5;
const LOGIN_WINDOW = 900;
const LOGIN_BLOCK = 900;

/**
 * Authenticate an administrator of an organization without a parent.
 * @param PDO $pdo Connection to the installation database.
 * @param string $tablePrefix Prefix of the installation tables.
 * @param string $directory adm_my_files/core-update, which holds login-throttle.json and login.log.
 * @param string $loginName Submitted Admidio username.
 * @param string $password Submitted Admidio password.
 * @param string $totpCode Submitted code from the authenticator app.
 * @param string $address Client address recorded in the login log.
 * @param int $now Current Unix timestamp used for login and membership checks.
 * @return int ID of the authenticated administrator.
 * @throws UpdaterException SYS_CORE_UPDATE_LOGIN_BLOCKED, SYS_CORE_UPDATE_LOGIN_OUTDATED_PASSWORD or
 *                          SYS_CORE_UPDATE_LOGIN_FAILED.
 */
function authenticateAdministrator(PDO $pdo, string $tablePrefix, string $directory, string $loginName, string $password,
    string $totpCode, string $address, int $now): int
{
    $throttleFile = $directory . '/login-throttle.json';
    $log = static function (string $result) use ($directory, $now, $address, $loginName): void {
        $line = date('Y-m-d H:i:s', $now) . "\t" . $address . "\t"
            . preg_replace('/[\x00-\x1f\x7f]/', '?', mb_substr($loginName, 0, 100)) . "\t" . $result . PHP_EOL;
        @file_put_contents($directory . '/login.log', $line, FILE_APPEND | LOCK_EX);
    };

    if (loginBlockedUntil($throttleFile, $now) > 0) {
        $log('blocked');
        throw new UpdaterException('SYS_CORE_UPDATE_LOGIN_BLOCKED');
    }

    // Without two-factor authentication in use anywhere there is no secret to read.
    $twoFactor = twoFactorInUse($pdo, $tablePrefix);
    $user = $loginName === '' ? null : dbRow($pdo,
        'SELECT usr_id, usr_password, ' . ($twoFactor ? 'usr_tfa_secret, ' : '') . 'usr_number_invalid, usr_date_invalid FROM ' . $tablePrefix . '_users
          WHERE LOWER(usr_login_name) = LOWER(?) AND usr_valid = true', array($loginName));
    $password = $user === null ? 'invalid' : verifyPassword($password, (string)$user['usr_password']);

    if ($password === 'outdated') {
        $log('outdated password hash');
        throw new UpdaterException('SYS_CORE_UPDATE_LOGIN_OUTDATED_PASSWORD');
    }

    // The organizations whose administrator the user is decide whether the code is required, not
    // only the first organization.
    $organizations = $password === 'valid' ? administratorOrganizations($pdo, $tablePrefix, (int)$user['usr_id'], $now) : array();
    $secret = $twoFactor && twoFactorInUse($pdo, $tablePrefix, array_keys($organizations)) ? (string)($user['usr_tfa_secret'] ?? '') : '';

    $reason = match (true) {
        $password !== 'valid' => 'wrong login name or password',
        !verifyTotp($secret, $totpCode, $now) => 'wrong security code',
        // Admidio's own lock: 3 wrong passwords within 15 minutes (User::hasMaxInvalidLogins())
        (int)($user['usr_number_invalid'] ?? 0) >= 3 && (int)strtotime((string)$user['usr_date_invalid']) > $now - 900 => 'account locked by Admidio',
        !in_array(null, $organizations, true) => 'no administrator of an organization without a parent',
        default => ''
    };

    if ($reason !== '') {
        recordLoginFailure($throttleFile, $now);
        $log('failed: ' . $reason);
        throw new UpdaterException('SYS_CORE_UPDATE_LOGIN_FAILED');
    }

    changeThrottle($throttleFile, static fn(array $data): array => array('blockedUntil' => (int)($data['blockedUntil'] ?? 0)));
    $log('success, user ' . $user['usr_id']);

    return (int)$user['usr_id'];
}

/**
 * Whether the login asks for the code of an authenticator app in at least one of the organizations:
 * the users have a secret for it (Admidio 4.x has none, two-factor authentication came with 5.0) and
 * the preference two_factor_authentication_enabled of the organization does not switch it off, like
 * User::checkLogin() of Admidio.
 * @param list<int>|null $organizations The organizations to check, null for all of them.
 */
function twoFactorInUse(PDO $pdo, string $tablePrefix, ?array $organizations = null): bool
{
    try {
        $pdo->query('SELECT usr_tfa_secret FROM ' . $tablePrefix . '_users WHERE 1 = 0');
    } catch (\Throwable) {
        return false;
    }

    try {
        $statement = $pdo->prepare('SELECT org_id, prf_value FROM ' . $tablePrefix . '_organizations
            LEFT JOIN ' . $tablePrefix . '_preferences ON prf_org_id = org_id AND prf_name = ?');
        $statement->execute(array('two_factor_authentication_enabled'));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable) {
        return true;
    }

    // Only a preference that says no switches it off; without one, as with Admidio, it is in use.
    $switchedOff = array();
    foreach ($rows as $row) {
        if ($row['prf_value'] !== null && !filter_var((string)$row['prf_value'], FILTER_VALIDATE_BOOLEAN)) {
            $switchedOff[] = (int)$row['org_id'];
        }
    }

    return array_diff($organizations ?? array_map('intval', array_column($rows, 'org_id')), $switchedOff) !== array();
}

/**
 * Check a password the way Admidio's PasswordUtils::verify() does. A matching MD5 hash is reported
 * as "outdated" instead of "valid".
 * @return string "valid", "invalid" or "outdated"
 */
function verifyPassword(string $password, string $hash): string
{
    if (str_starts_with($hash, '$argon2id$') || str_starts_with($hash, '$argon2i$') || str_starts_with($hash, '$2y$')) {
        return password_verify($password, $hash) ? 'valid' : 'invalid';
    }
    if (str_starts_with($hash, '$6$')) {
        return hash_equals($hash, crypt($password, $hash)) ? 'valid' : 'invalid';
    }
    if (preg_match('/^[\dA-Fa-f]{32}$/', $hash) === 1) {
        return hash_equals(strtolower($hash), md5($password)) ? 'outdated' : 'invalid';
    }

    return 'invalid';
}

/**
 * Check the code of an authenticator app. Without a secret, two-factor authentication is not set up
 * and any code is accepted.
 */
function verifyTotp(string $secret, string $code, int $now): bool
{
    if ($secret === '') {
        return true;
    }

    $code = preg_replace('/\s+/', '', $code) ?? '';
    $key = decodeBase32($secret);
    if ($key === '' || preg_match('/^\d{6}$/', $code) !== 1) {
        return false;
    }

    // Every step is checked, so the time does not tell which one matched.
    $valid = false;
    for ($step = -1; $step <= 1; $step++) {
        $valid = hash_equals(totpCode($key, intdiv($now, 30) + $step, 6), $code) || $valid;
    }

    return $valid;
}

/** The one-time password of a counter value (RFC 4226 with the counter of RFC 6238). */
function totpCode(string $key, int $counter, int $digits): string
{
    $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16)
        | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

    return str_pad((string)($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

/** Decode base32 (RFC 4648); an empty string if the value is not base32. */
function decodeBase32(string $value): string
{
    $value = strtoupper(rtrim(preg_replace('/\s+/', '', $value) ?? '', '='));
    if ($value === '' || preg_match('/^[A-Z2-7]+$/', $value) !== 1) {
        return '';
    }

    $bits = '';
    foreach (str_split($value) as $character) {
        $bits .= str_pad(decbin(strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $character)), 5, '0', STR_PAD_LEFT);
    }

    $bytes = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $bytes .= chr(bindec($byte));
        }
    }

    return $bytes;
}

/**
 * Find the organizations in which the user has an active administrator membership.
 * @param PDO $pdo Connection to the installation database.
 * @param string $tablePrefix Prefix of the installation tables.
 * @param int $userId User whose administrator memberships are checked.
 * @param int $now Unix timestamp used to determine current membership dates.
 * @return array<int,int|null> Parent IDs keyed by organization ID.
 */
function administratorOrganizations(PDO $pdo, string $tablePrefix, int $userId, int $now): array
{
    $today = date('Y-m-d', $now);
    $statement = $pdo->prepare('SELECT DISTINCT org_id, org_org_id_parent FROM ' . $tablePrefix . '_members
        INNER JOIN ' . $tablePrefix . '_roles ON rol_id = mem_rol_id
        INNER JOIN ' . $tablePrefix . '_categories ON cat_id = rol_cat_id
        INNER JOIN ' . $tablePrefix . '_organizations ON org_id = cat_org_id
        WHERE mem_usr_id = ? AND mem_begin <= ? AND mem_end > ? AND rol_valid = true AND rol_administrator = true');
    $statement->execute(array($userId, $today, $today));

    return $statement->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** The time until which logins are blocked, or 0. */
function loginBlockedUntil(string $throttleFile, int $now): int
{
    $data = is_file($throttleFile) ? json_decode((string)file_get_contents($throttleFile), true) : null;
    $blockedUntil = is_array($data) ? (int)($data['blockedUntil'] ?? 0) : 0;

    return $blockedUntil > $now ? $blockedUntil : 0;
}

/** Count a failed login, and block the login once there were too many. */
function recordLoginFailure(string $throttleFile, int $now): void
{
    changeThrottle($throttleFile, static function (array $data) use ($now): array {
        $failures = array_values(array_filter((array)($data['failures'] ?? array()),
            static fn(mixed $time): bool => is_int($time) && $time > $now - LOGIN_WINDOW));
        $failures[] = $now;
        $data['failures'] = $failures;
        if (count($failures) >= MAX_LOGIN_FAILURES) {
            $data['blockedUntil'] = $now + LOGIN_BLOCK;
            $data['failures'] = array();
        }

        return $data;
    });
}

/**
 * Change the login count under an exclusive lock, so that parallel attempts are all counted.
 * @param callable(array<string,mixed>): array<string,mixed> $change
 */
function changeThrottle(string $throttleFile, callable $change): void
{
    ensureDirectory(dirname($throttleFile));
    $handle = @fopen($throttleFile, 'c+');
    if ($handle === false) {
        throw new UpdaterException('SYS_CORE_UPDATE_FILES_NOT_WRITABLE');
    }

    try {
        flock($handle, LOCK_EX);
        $data = json_decode((string)stream_get_contents($handle), true);
        $data = $change(is_array($data) ? $data : array());
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($data, JSON_THROW_ON_ERROR));
        fflush($handle);
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * The login form.
 * @param array{language: string, texts: array<string,string>} $texts
 * @param string $error An error to show above the form, already translated.
 * @param bool $securityCode Whether to ask for the code of an authenticator app (see twoFactorInUse()).
 */
function loginForm(array $texts, string $csrfToken, string $error = '', bool $securityCode = true): string
{
    $input = static fn(string $id, string $label, string $attributes): string => '<div class="mb-3"><label class="form-label" for="' . $id . '">'
        . h(text($texts, $label)) . '</label><input class="form-control form-control-small" id="' . $id . '" name="' . $id . '" ' . $attributes . '></div>';

    return ($error !== '' ? '<div class="alert alert-danger" role="alert"><i class="bi bi-exclamation-circle-fill"></i>' . h($error) . '</div>' : '')
        . '<p>' . h(text($texts, 'SYS_CORE_UPDATE_LOGIN_DESC')) . '</p>'
        . '<form method="post" action="index.php" autocomplete="off">'
        . '<input type="hidden" name="action" value="login">'
        . '<input type="hidden" name="csrf_token" value="' . h($csrfToken) . '">'
        . $input('login_name', 'SYS_CORE_UPDATE_LOGIN_NAME', 'type="text" required maxlength="254" autocomplete="username"')
        . $input('password', 'SYS_CORE_UPDATE_PASSWORD', 'type="password" required autocomplete="current-password"')
        . ($securityCode ? $input('totp_code', 'SYS_CORE_UPDATE_SECURITY_CODE', 'type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code"') : '')
        . '<button class="btn btn-primary" type="submit"><i class="bi bi-box-arrow-in-right"></i>' . h(text($texts, 'SYS_CORE_UPDATE_LOGIN')) . '</button>'
        . '</form>';
}
