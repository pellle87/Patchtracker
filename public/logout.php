<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

Auth::logout();
header('Location: ' . url('login.php'));
