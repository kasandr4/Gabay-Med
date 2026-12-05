<?php
// includes/login_throttle.php
//
// Device-level sign-in lockout (2026-09-29, panel revision; table from
// 044_login_device_lockout.sql). login.php already locks an ACCOUNT after
// too many wrong passwords; this adds the same rule per DEVICE, counting
// every failed attempt from it - wrong password, unknown username, any
// account - so a new tab, an incognito window or a different username
// doesn't reset the count. Same numbers as the account lockout
// (login_max_failed_attempts / login_lockout_seconds in System Settings).
//
// "Device" = its network address as seen by the server (REMOTE_ADDR). On
// the hospital network every computer has its own. Headers such as
// X-Forwarded-For are deliberately NOT trusted - anyone can fake them.
// Everything here is best-effort: if the table doesn't exist yet (before
// the migration), sign-in simply works as it did before.

function login_device_key(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip !== '' ? substr($ip, 0, 45) : 'unknown';
}

/** Seconds this device must still wait (0 = free to try). */
function login_device_wait_seconds(mysqli $conn, string $key): int
{
    try {
        $stmt = $conn->prepare("SELECT lockout_until FROM login_device_attempts WHERE device_key = ?");
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (Throwable $e) {
        return 0;
    }
    if (!$row || $row['lockout_until'] === null) {
        return 0;
    }
    return max(0, strtotime($row['lockout_until']) - time());
}

/**
 * Counts one failed attempt from this device. Returns
 * ['locked' => seconds to wait (0 if not locked), 'remaining' => attempts left].
 */
function login_device_record_failure(mysqli $conn, string $key, int $maxAttempts, int $lockoutSeconds): array
{
    try {
        $stmt = $conn->prepare("SELECT failed_attempts, lockout_until, last_attempt_at FROM login_device_attempts WHERE device_key = ?");
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // Fresh count after a lockout has run out, or after 15 quiet
        // minutes - old mistakes shouldn't add up to a lockout today.
        $fresh = !$row
            || ($row['lockout_until'] !== null && strtotime($row['lockout_until']) <= time())
            || strtotime($row['last_attempt_at']) < time() - 15 * 60;
        $attempts = $fresh ? 1 : (int) $row['failed_attempts'] + 1;

        if ($attempts >= $maxAttempts) {
            $until = date('Y-m-d H:i:s', time() + $lockoutSeconds);
            $stmt = $conn->prepare(
                "INSERT INTO login_device_attempts (device_key, failed_attempts, lockout_until, last_attempt_at)
                 VALUES (?, 0, ?, NOW())
                 ON DUPLICATE KEY UPDATE failed_attempts = 0, lockout_until = VALUES(lockout_until), last_attempt_at = NOW()"
            );
            $stmt->bind_param('ss', $key, $until);
            $stmt->execute();
            $stmt->close();
            return ['locked' => $lockoutSeconds, 'remaining' => 0];
        }

        $stmt = $conn->prepare(
            "INSERT INTO login_device_attempts (device_key, failed_attempts, lockout_until, last_attempt_at)
             VALUES (?, ?, NULL, NOW())
             ON DUPLICATE KEY UPDATE failed_attempts = VALUES(failed_attempts), lockout_until = NULL, last_attempt_at = NOW()"
        );
        $stmt->bind_param('si', $key, $attempts);
        $stmt->execute();
        $stmt->close();
        return ['locked' => 0, 'remaining' => $maxAttempts - $attempts];
    } catch (Throwable $e) {
        return ['locked' => 0, 'remaining' => $maxAttempts];
    }
}

/** A successful sign-in clears this device's count. */
function login_device_reset(mysqli $conn, string $key): void
{
    try {
        $stmt = $conn->prepare("DELETE FROM login_device_attempts WHERE device_key = ?");
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // best-effort
    }
}
