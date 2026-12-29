<?php

declare(strict_types=1);

// Isolated security suite: no database, no network, no global app bootstrap.
$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
require_once __DIR__ . '/Support/ChildProcess.php';

define('SECURITY_TEST_ROOT', $root);
