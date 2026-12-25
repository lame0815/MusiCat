<?php
declare(strict_types=1);

/**
 * Handles a POST action of the user administration.
 * @return array{0:string,1:string} flash type ('ok' or 'err') and message
 */
function users_handle_post(array $me): array
{
    if (!auth_check_csrf($_POST['csrf'] ?? null)) {
        return ['err', 'Your session has expired. Please reload the page.'];
    }

    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    $result = static fn(?string $err, string $ok): array => $err !== null ? ['err', $err] : ['ok', $ok];

    switch ($action) {
        case 'create':
            return $result(
                auth_user_create(
                    (string)($_POST['username'] ?? ''),
                    (string)($_POST['email'] ?? ''),
                    (string)($_POST['password'] ?? ''),
                    (string)($_POST['role'] ?? 'user')
                ),
                'User created.'
            );

        case 'update':
            if ($id === (int)$me['id'] && !isset($_POST['active'])) {
                return ['err', 'You cannot deactivate your own account.'];
            }
            return $result(
                auth_user_update($id, (string)($_POST['email'] ?? ''), (string)($_POST['role'] ?? ''), isset($_POST['active'])),
                'Changes saved.'
            );

        case 'setpw':
            return $result(auth_user_set_password($id, (string)($_POST['password'] ?? '')), 'Password set.');

        case 'delete':
            if ($id === (int)$me['id']) {
                return ['err', 'You cannot delete your own account.'];
            }
            return $result(auth_user_delete($id), 'User deleted.');

        default:
            return ['err', 'Unknown action.'];
    }
}
