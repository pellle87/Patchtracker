<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

if (!Entra::enabled()) {
    redirect('login.php');
}
try {
    header('Location: ' . Entra::authorizeUrl());
} catch (Throwable $e) {
    $_SESSION['login_error'] = $e->getMessage();
    redirect('login.php?err=1');
}
