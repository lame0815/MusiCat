<?php
declare(strict_types=1);

/**
 * Handles a POST action of the account page.
 * @return array{0:string,1:string} flash type ('ok' or 'err') and message
 */
function account_handle_post(array $me): array
{
    if (!auth_check_csrf($_POST['csrf'] ?? null)) {
        return ['err', 'Your session has expired. Please reload the page.'];
    }

    $result = static fn(?string $err, string $ok): array => $err !== null ? ['err', $err] : ['ok', $ok];

    switch ((string)($_POST['action'] ?? '')) {
        case 'email':
            return $result(
                auth_change_email((int)$me['id'], (string)($_POST['email'] ?? ''), (string)($_POST['current'] ?? '')),
                'Email address saved.'
            );

        case 'password':
            return $result(
                auth_change_password(
                    (int)$me['id'],
                    (string)($_POST['current'] ?? ''),
                    (string)($_POST['new'] ?? ''),
                    (string)($_POST['confirm'] ?? '')
                ),
                'Password changed.'
            );

        default:
            return ['err', 'Unknown action.'];
    }
}