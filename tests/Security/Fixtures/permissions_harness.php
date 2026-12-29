<?php

declare(strict_types=1);

// Runs Controllers/Permissions.php::assign_permissions() against stubbed framework pieces.
// Input (JSON, stdin): session (array seeded into the session store), permits (array that the
// stubbed consent_permission() loads into $_SESSION['permits_module']), post (array for $_POST).

$root = dirname(__DIR__, 3);
$input = json_decode((string) stream_get_contents(STDIN), true);

$GLOBALS['observed'] = ['calls' => [], 'consent' => []];

class RecordingPermissionsModel
{
    public function remove(int $idprofile): bool
    {
        $GLOBALS['observed']['calls'][] = ['remove', $idprofile];
        return true;
    }

    public function assign_permissions($idprofile, $idmodule, $r, $a, $e, $v): string
    {
        $GLOBALS['observed']['calls'][] = ['assign_permissions', $idprofile, $idmodule, $r, $a, $e, $v];
        return 'success';
    }
}

class Controllers
{
    protected $views;
    protected $model;

    public function __construct()
    {
        $this->model = new RecordingPermissionsModel();
    }
}

const USERS = 3;

function base_url(): string
{
    return 'http://test';
}

function consent_permission(int $module): void
{
    $GLOBALS['observed']['consent'][] = $module;
    $_SESSION['permits_module'] = $GLOBALS['input']['permits'] ?? [];
}

// Seed the session store so the controller's own session_start() loads it.
ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '0');
ini_set('session.cache_limiter', '');
$sid = 'permtest' . bin2hex(random_bytes(8));
session_id($sid);
session_start();
$_SESSION = $input['session'] ?? [];
session_write_close();
$_SESSION = [];

register_shutdown_function(static function (): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    $GLOBALS['observed']['status'] = http_response_code();
    echo "\n@@RESULT@@" . json_encode($GLOBALS['observed']);
});

$_POST = $input['post'] ?? [];

require $root . '/Controllers/Permissions.php';

(new Permissions())->assign_permissions();
