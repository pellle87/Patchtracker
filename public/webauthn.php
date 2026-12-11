<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$a = get_str('a', 30);

if (Settings::get('passkeys_enabled', '1') !== '1') {
    json_out(['ok' => false, 'error' => t('Passkeys är avstängda.')], 403);
}
if (!is_post()) {
    json_out(['ok' => false, 'error' => 'POST required'], 405);
}
csrf_check();

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) {
    $body = [];
}

try {
    switch ($a) {
        case 'login_options':
            json_out(['ok' => true, 'options' => WebAuthn::authOptions()]);

        case 'login_verify':
            if (Auth::isRateLimited('')) {
                json_out(['ok' => false, 'error' => t('För många misslyckade försök. Vänta en stund och försök igen.')], 429);
            }
            try {
                $uid = WebAuthn::login($body);
            } catch (Throwable $e) {
                Auth::recordFailure('');
                audit('passkey_failed', $e->getMessage());
                json_out(['ok' => false, 'error' => t('Passkey-inloggningen misslyckades.')], 400);
            }
            $active = (int) Db::val('SELECT active FROM users WHERE id = ?', [$uid]);
            if (!$active) {
                json_out(['ok' => false, 'error' => t('Kontot är inaktiverat.')], 403);
            }
            Auth::completeLogin($uid, 'passkey');
            json_out(['ok' => true, 'redirect' => url('index.php')]);

        case 'register_options':
            $u = require_login();
            json_out(['ok' => true, 'options' => WebAuthn::registrationOptions($u)]);

        case 'register_verify':
            $u = require_login();
            $name = mb_substr(trim((string) ($body['name'] ?? '')), 0, 100);
            WebAuthn::register((int) $u['id'], $body, $name);
            audit('passkey_added', $name);
            json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => 'Unknown action'], 400);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 400);
}
