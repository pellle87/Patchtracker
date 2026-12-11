<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

if (!Entra::enabled()) {
    redirect('login.php');
}
try {
    $uid = Entra::handleCallback($_GET);
    Auth::completeLogin($uid, 'entra');
    redirect('index.php');
} catch (Throwable $e) {
    audit('entra_login_failed', $e->getMessage());
    $_SESSION['login_error'] = t('Inloggning med Microsoft misslyckades: {e}', ['e' => $e->getMessage()]);
    redirect('login.php?err=1');
}
