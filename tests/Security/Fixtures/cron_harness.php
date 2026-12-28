<?php

declare(strict_types=1);

/**
 * Child-process harness for S3: loads the REAL Controllers/Cronjob.php or Controllers/Tasks.php
 * against stubbed base class / DB helpers and reports what happened.
 *
 * Input (stdin JSON): controller, method, env (name => value), server, get, sapi (optional).
 * SECURITY_TEST_HARNESS + SPACECONECT_CRON_TEST_SAPI let CronAuth pretend to run under a web SAPI.
 */

define('SECURITY_TEST_HARNESS', true);

$root = dirname(__DIR__, 3);
$in = json_decode((string) stream_get_contents(STDIN), true);

foreach ($in['env'] ?? [] as $name => $value) {
    putenv($name . '=' . $value);
}
if (isset($in['sapi'])) {
    putenv('SPACECONECT_CRON_TEST_SAPI=' . $in['sapi']);
}
$_SERVER = array_merge($_SERVER, $in['server'] ?? []);
$_GET = $in['get'] ?? [];
foreach ($in['constants'] ?? [] as $name => $value) {
    define($name, $value);
}

$observations = ['parent_constructed' => false, 'db_calls' => [], 'model_calls' => [], 'method_reached' => false, 'status' => null];
$GLOBALS['obs'] = &$observations;

/** Aborts the controller as soon as it touches the DB, after recording the call. */
final class HarnessStop extends Exception
{
}

final class RecordingModel
{
    public function __call(string $name, array $args)
    {
        $GLOBALS['obs']['model_calls'][] = $name;
        throw new HarnessStop($name);
    }
}

class Controllers
{
    protected $model;

    public function __construct()
    {
        $GLOBALS['obs']['parent_constructed'] = true;
        $this->model = new RecordingModel();
    }

    public function json($data): void
    {
        $GLOBALS['obs']['model_calls'][] = 'json';
    }
}

/** Services the real tasks instantiate: recording stubs, so no DB / WhatsApp / MikroTik is touched. */
final class BillSendMessageWhatsapp
{
    public function __construct()
    {
        $GLOBALS['obs']['model_calls'][] = 'BillSendMessageWhatsapp';
        throw new HarnessStop('BillSendMessageWhatsapp');
    }
}

final class ClientSuspendMassiveService
{
    public function __construct()
    {
        $GLOBALS['obs']['model_calls'][] = 'ClientSuspendMassiveService';
        throw new HarnessStop('ClientSuspendMassiveService');
    }
}

function sql(...$args)
{
    $GLOBALS['obs']['db_calls'][] = 'sql';
    throw new HarnessStop('sql');
}

function sqlUpdate(...$args)
{
    $GLOBALS['obs']['db_calls'][] = 'sqlUpdate';
    throw new HarnessStop('sqlUpdate');
}

register_shutdown_function(static function () {
    $o = &$GLOBALS['obs'];
    $o['status'] = http_response_code() ?: null;
    echo "\n@@RESULT@@" . json_encode($o);
});

require $root . '/Controllers/' . $in['controller'] . '.php';

try {
    $controller = new $in['controller']();
    $observations['method_reached'] = true;
    $controller->{$in['method']}();
} catch (HarnessStop $e) {
    // The task started doing real work (DB access): that is what "proceeded" means here.
}
