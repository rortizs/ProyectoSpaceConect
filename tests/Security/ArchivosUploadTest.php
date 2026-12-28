<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;
use Tests\Security\Support\ChildProcess;

/** S4 (F4): POST /archivos/upload validates input before touching the model or the filesystem. */
final class ArchivosUploadTest extends TestCase
{
    /** @var list<string> repository-relative paths created under Uploads/ by a run */
    private array $created = [];

    protected function tearDown(): void
    {
        usort($this->created, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($this->created as $rel) {
            if (!str_starts_with($rel, 'Uploads/') || str_contains($rel, '..')) {
                continue;
            }
            $path = SECURITY_TEST_ROOT . '/' . $rel;
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                rmdir($path);
            }
        }
        $this->created = [];
    }

    private function run_upload(array $input): array
    {
        $run = ChildProcess::run('archivos_harness.php', $input);
        $this->created = $run['result']['new_paths'] ?? [];
        $this->assertNotNull($run['result'], 'harness produced no result: ' . $run['stderr'] . $run['stdout']);
        return $run;
    }

    public static function rejectedUploads(): array
    {
        $base = ['tabla' => 'ap_clientes', 'object_id' => '1', 'name' => 'foto.jpg'];
        return [
            'table traversal' => [
                ['tabla' => '../../Assets'] + $base,
                '{"success":false,"message":"Tabla no permitida"}',
            ],
            'php script' => [
                ['name' => 'shell.php'] + $base,
                '{"success":false,"message":"Tipo de archivo no permitido"}',
            ],
            'double extension' => [
                ['name' => 'shell.php.jpg'] + $base,
                '{"success":false,"message":"Tipo de archivo no permitido"}',
            ],
            'object id traversal' => [
                ['object_id' => '1/../../x'] + $base,
                '{"success":false,"message":"Identificador inv\\u00e1lido"}',
            ],
            'name traversal to script' => [
                ['name' => '../../index.php'] + $base,
                '{"success":false,"message":"Tipo de archivo no permitido"}',
            ],
        ];
    }

    /** @dataProvider rejectedUploads */
    public function testRejectedUploadTouchesNothing(array $input, string $expectedJson): void
    {
        $run = $this->run_upload($input);

        $this->assertSame($expectedJson, $run['stdout']);
        $this->assertSame('', $run['stderr']);
        $this->assertSame([], $run['result']['calls'], 'model must not be called');
        $this->assertSame([], $run['result']['new_paths'], 'no directory or file may be created');
        $this->assertSame([], $run['result']['removed_paths']);
        $this->assertSame('', $run['result']['error_log']);
    }

    public function testUploadErrorIsRejectedWithoutTouchingModel(): void
    {
        $run = $this->run_upload(['tabla' => 'ap_clientes', 'object_id' => '1', 'name' => 'foto.jpg', 'error' => 1]);

        $this->assertSame('{"success":false,"message":"No se pudo subir el archivo"}', $run['stdout']);
        $this->assertSame('', $run['stderr']);
        $this->assertSame([], $run['result']['calls']);
        $this->assertSame([], $run['result']['new_paths']);
    }

    /** Valid input passes validation: the model sees the sanitized name; the failed move leaks no detail. */
    public function testValidUploadReachesModelWithSanitizedNameAndHidesErrorDetail(): void
    {
        $id = 'sectest' . bin2hex(random_bytes(4));
        $run = $this->run_upload(['tabla' => 'ap_clientes', 'object_id' => $id, 'name' => 'dir\\contrato final.pdf']);

        // move_uploaded_file() is false for a non-HTTP upload, so the existing failure path answers.
        $this->assertSame('{"success":false,"message":"No se pudo subir el archivo"}', $run['stdout']);
        $this->assertSame('', $run['stderr']);
        $this->assertSame([['exists', 'ap_clientes', $id, 'contrato final.pdf']], $run['result']['calls']);
        $this->assertStringContainsString('No se pudo mover el archivo', $run['result']['error_log']);

        $dir = SECURITY_TEST_ROOT . '/Uploads/ap_clientes/' . $id;
        $this->assertDirectoryExists($dir);
        $this->assertSame(0755, fileperms($dir) & 0777, 'directories are created 0755 (harness runs with umask 0)');
        $this->assertFileDoesNotExist($dir . '/contrato final.pdf');
    }

    /** Previous behavior holds. */
    public function testExistingFileMessageIsUnchanged(): void
    {
        $id = 'sectest' . bin2hex(random_bytes(4));
        $run = $this->run_upload(['tabla' => 'ap_emisor', 'object_id' => $id, 'name' => 'a.pdf', 'exists' => true]);

        $this->assertSame('{"success":false,"message":"El archivo ya existe!"}', $run['stdout']);
        $this->assertSame([['exists', 'ap_emisor', $id, 'a.pdf']], $run['result']['calls']);
        $this->assertSame('', $run['stderr']);
    }

    public function testMissingFileMessageIsUnchanged(): void
    {
        $run = $this->run_upload(['tabla' => 'ap_emisor', 'object_id' => '1', 'name' => 'a.pdf', 'omit_file' => true]);

        $this->assertSame('{"success":false,"message":"El archivo es obligatorio"}', $run['stdout']);
        $this->assertSame([], $run['result']['calls']);
    }
}
