<?php

declare(strict_types=1);

/**
 * Runs the real Controllers/Archivos.php::upload() with a recording model.
 * Input (stdin JSON): tabla, object_id, name, error?, omit_file?, exists?
 * Output: controller JSON, then "\n@@RESULT@@" + observations.
 */
$root = dirname(__DIR__, 3);
chdir($root);
umask(0); // make the requested mkdir mode observable
$input = json_decode((string) stream_get_contents(STDIN), true);

$errorLog = tempnam(sys_get_temp_dir(), 'archivos_errlog_');
ini_set('error_log', $errorLog);

class RecordingArchivosModel
{
    public static array $calls = [];
    public static bool $exists = false;

    public function exists($tabla, $object_id, $name)
    {
        self::$calls[] = ['exists', $tabla, $object_id, $name];
        return self::$exists;
    }

    public function create($payload)
    {
        self::$calls[] = ['create', $payload];
    }
}

class Controllers
{
    protected $model;

    public function __construct()
    {
        $this->model = new RecordingArchivosModel();
    }

    public function json($data)
    {
        echo json_encode($data);
    }
}

function base_url()
{
    return 'http://localhost';
}

RecordingArchivosModel::$exists = (bool) ($input['exists'] ?? false);

// Logged-in session, persisted so the controller's own session_start() picks it up.
session_id('archivostest' . bin2hex(random_bytes(8)));
session_start();
$_SESSION['login'] = true;
session_write_close();

function snapshot(string $root): array
{
    $entries = [];
    $uploads = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/Uploads', FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($uploads as $f) {
        $entries[] = substr($f->getPathname(), strlen($root) + 1);
    }
    foreach (['', '/Assets', '/Uploads'] as $dir) {
        foreach (scandir($root . $dir) as $e) {
            $entries[] = ltrim($dir . '/' . $e, '/');
        }
    }
    $entries = array_values(array_unique($entries));
    sort($entries);
    return $entries;
}

$before = snapshot($root);

$_POST = ['tabla' => $input['tabla'], 'object_id' => $input['object_id']];
$tmp = tempnam(sys_get_temp_dir(), 'archivos_upload_');
file_put_contents($tmp, 'contenido');
if (empty($input['omit_file'])) {
    $_FILES = ['archivo' => [
        'name' => $input['name'],
        'type' => 'application/octet-stream',
        'tmp_name' => $tmp,
        'error' => $input['error'] ?? UPLOAD_ERR_OK,
        'size' => 9,
    ]];
}

require $root . '/Controllers/Archivos.php';
$controller = new Archivos();
$controller->upload();

$after = snapshot($root);
@unlink($tmp);
$log = (string) file_get_contents($errorLog);
@unlink($errorLog);

echo "\n@@RESULT@@" . json_encode([
    'calls' => RecordingArchivosModel::$calls,
    'new_paths' => array_values(array_diff($after, $before)),
    'removed_paths' => array_values(array_diff($before, $after)),
    'error_log' => $log,
]);
