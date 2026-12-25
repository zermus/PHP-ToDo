<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Csrf;
use App\Database;
use App\Mailer;
use App\RateLimiter;
use App\View;
use PDOException;

final class SettingsController
{
    private const URGENCY_GREEN_CHOICES = [60, 120, 240, 480, 720, 1440, 2880, 4320];
    private const URGENCY_CRITICAL_CHOICES = [15, 30, 60, 120, 240, 480, 720, 1440];

    public function form(): void
    {
        $user = Auth::requireLogin();

        $this->render($user, [], []);
    }

    public function save(): void
    {
        $user = Auth::requireLogin();
        Csrf::require();

        $pdo = Database::pdo();
        $userId = (int) $user['id'];

        $errors = [];
        $successes = [];

        // --- Validate everything before committing anything ---------------
        // (all-or-nothing: a bad value in one section must not let another
        // section's change go through silently).
        $newTimezone = input_string('timezone');
        $newEmail = input_string('email');
        $currentPassword = input_password('currentPassword');
        $newPassword = input_password('newPassword');
        $urgencyGreen = (int) ($_POST['urgency_green'] ?? 0);
        $urgencyCritical = (int) ($_POST['urgency_critical'] ?? 0);

        if (!within_character_limit($newEmail, 190)) {
            $errors[] = 'Email must be at most 190 characters.';
        }
        if ($newTimezone !== '' && $newTimezone !== $user['timezone'] && !valid_timezone($newTimezone)) {
            $errors[] = 'Invalid timezone.';
        }
        if ($newEmail !== '' && strcasecmp($newEmail, (string) $user['email']) !== 0) {
            if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Invalid email format.';
            } else {
                $inUse = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ? AND id != ?');
                $inUse->execute([$newEmail, $userId]);
                if ((int) $inUse->fetchColumn() > 0) {
                    $errors[] = 'That email address is already in use.';
                }
            }
        }
        $emailChanged = $newEmail !== '' && strcasecmp($newEmail, (string) $user['email']) !== 0;
        if ($emailChanged || $newPassword !== '') {
            if (!RateLimiter::record('settings', (string) $userId)) {
                http_response_code(429);
                $errors[] = 'Too many sensitive settings changes. Try again later.';
            } elseif ($currentPassword === '' || !password_verify($currentPassword, (string) $user['password'])) {
                $errors[] = 'Current password is incorrect.';
            } elseif ($newPassword !== '' && $newPassword !== input_password('verifyPassword')) {
                $errors[] = 'New passwords do not match.';
            } elseif (strlen($newPassword) > 72) {
                $errors[] = 'Password must not exceed 72 bytes.';
            } elseif ($newPassword !== '' && !password_meets_policy($newPassword)) {
                $errors[] = 'Password requires 8 or more characters, at most 72 bytes, uppercase and lowercase letters, a number, and a non-alphanumeric character (spaces count).';
            }
        }
        if (!in_array($urgencyGreen, self::URGENCY_GREEN_CHOICES, true)
            || !in_array($urgencyCritical, self::URGENCY_CRITICAL_CHOICES, true)
        ) {
            $errors[] = 'Invalid urgency selection.';
        } elseif ($urgencyCritical >= $urgencyGreen) {
            $errors[] = 'Critical urgency must be less than Green urgency.';
        }

        if ($errors !== []) {
            $this->render($user, $errors, $successes);

            return;
        }

        // --- Timezone -----------------------------------------------------
        if ($newTimezone !== '' && $newTimezone !== $user['timezone']) {
            $pdo->prepare('UPDATE users SET timezone = ? WHERE id = ?')
                ->execute([$newTimezone, $userId]);
            $successes[] = 'Timezone updated successfully.';
        }

        // --- Email change (single hop: verify at the new address) ---------
        if ($emailChanged && $newPassword === '') {
            $token = bin2hex(random_bytes(32));
            $pdo->prepare('UPDATE users SET new_email = ?, new_email_token = ?,
                           new_email_token_expiry = DATE_ADD(NOW(), INTERVAL 24 HOUR)
                           WHERE id = ?')
                ->execute([$newEmail, hash('sha256', $token), $userId]);

            $link = url('/settings/verify-new-email?token=' . $token);
            $sent = Mailer::send(
                $newEmail,
                (string) $user['name'],
                'Verify Your New Email Address',
                "Hello {$user['name']},\n\nA request was made to change your To-Do App email "
                . "address to this one. Click the link below to confirm:\n{$link}\n\n"
                . "The link is valid for 24 hours. If you did not request this, you can "
                . "ignore this email.\n\nThank you!"
            );
            if (!$sent) {
                $pdo->prepare('UPDATE users SET new_email = NULL, new_email_token = NULL,
                    new_email_token_expiry = NULL WHERE id = ? AND new_email_token = ?')
                    ->execute([$userId, hash('sha256', $token)]);
                $errors[] = 'The verification email could not be sent. Your email address was not changed.';
            } else {
                Mailer::send(
                    (string) $user['email'],
                    (string) $user['name'],
                    'Email Change Requested',
                    "Hello {$user['name']},\n\nA request was made to change your To-Do App email "
                    . "address to {$newEmail}. A verification link has been sent to that address.\n\n"
                    . "If you did not request this, please change your password immediately."
                );

                $successes[] = "A verification email has been sent to {$newEmail}. "
                    . 'The change takes effect once you confirm it there.';
            }
        }

        // --- Password change ----------------------------------------------
        if ($newPassword !== '') {
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE users SET password = ?, reset_token = NULL, reset_token_expiry = NULL,
                new_email = NULL, new_email_token = NULL, new_email_token_expiry = NULL WHERE id = ?')
                ->execute([$hash, $userId]);
            $user['password'] = $hash;
            Auth::login($user, false);
            // Sign out remembered sessions elsewhere.
            $pdo->prepare('DELETE FROM user_remember_tokens WHERE user_id = ?')->execute([$userId]);
            Auth::clearRememberCookie();
            $successes[] = 'Password updated successfully.';
            if ($emailChanged) {
                $successes[] = 'Submit the new email address separately.';
            }
        }

        // --- Urgency thresholds -------------------------------------------
        if ($urgencyGreen !== (int) $user['urgency_green']
            || $urgencyCritical !== (int) $user['urgency_critical']
        ) {
            $pdo->prepare('UPDATE users SET urgency_green = ?, urgency_critical = ? WHERE id = ?')
                ->execute([$urgencyGreen, $urgencyCritical, $userId]);
            $successes[] = 'Urgency settings updated successfully.';
        }

        // Re-fetch so the form reflects current state.
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        $this->render($user, $errors, $successes);
    }

    public function verifyNewEmailForm(): void
    {
        $token = input_string('token', $_GET);
        if ($this->userForNewEmailToken($token)) {
            echo View::render('auth/confirm_email', ['title' => 'Email Change',
                'path' => '/settings/verify-new-email', 'token' => $token]);
            return;
        }
        $this->emailChangeResult(false, 'This email change link is invalid or has expired.');
    }

    public function verifyNewEmail(): void
    {
        Csrf::require();
        $token = input_string('token');
        $row = $this->userForNewEmailToken($token);
        if ($row) {
            $update = Database::pdo()->prepare('UPDATE users SET email = ?, new_email = NULL,
                new_email_token = NULL, new_email_token_expiry = NULL
                WHERE id = ? AND new_email_token = ? AND new_email = ? AND new_email_token_expiry > NOW()');
            try {
                $update->execute([$row['new_email'], $row['id'], hash('sha256', $token), $row['new_email']]);
                if ($update->rowCount() === 1) {
                    $this->emailChangeResult(true, 'Your email address has been updated successfully.');
                    return;
                }
            } catch (PDOException $error) {
                if ($error->getCode() !== '23000') {
                    throw $error;
                }
                $this->emailChangeResult(false, 'That email address is now in use by another account.');
                return;
            }
        }
        $this->emailChangeResult(false, 'This email change link is invalid or has expired.');
    }

    private function userForNewEmailToken(string $token): array|false
    {
        if ($token === '') {
            return false;
        }
        $stmt = Database::pdo()->prepare('SELECT id, new_email FROM users WHERE new_email_token = ?
            AND new_email IS NOT NULL AND new_email_token_expiry > NOW()');
        $stmt->execute([hash('sha256', $token)]);
        return $stmt->fetch();
    }

    private function emailChangeResult(bool $success, string $message): void
    {
        echo View::render('auth/message', [
            'title'   => 'Email Change',
            'success' => $success,
            'message' => $message,
            'action'  => ['href' => url('/settings'), 'label' => 'Back to Settings'],
        ]);
    }

    /**
     * @param array<string, mixed> $user
     * @param list<string> $errors
     * @param list<string> $successes
     */
    private function render(array $user, array $errors, array $successes): void
    {
        echo View::render('settings/user_settings', [
            'title'           => 'User Settings',
            'user'            => $user,
            'errors'          => $errors,
            'successes'       => $successes,
            'greenChoices'    => self::URGENCY_GREEN_CHOICES,
            'criticalChoices' => self::URGENCY_CRITICAL_CHOICES,
            'scripts'         => [asset('js/password.js')],
        ]);
    }
}
