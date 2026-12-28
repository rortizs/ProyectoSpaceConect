<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

require_once SECURITY_TEST_ROOT . '/Libraries/Core/UploadPolicy.php';

/** S4 (F4): upload input validation is a pure allowlist policy. */
final class UploadPolicyTest extends TestCase
{
    public function testTableAllowlist(): void
    {
        foreach (['ap_clientes', 'ap_emisor', 'ap_receptor'] as $t) {
            $this->assertTrue(\UploadPolicy::isAllowedTable($t), $t);
        }
        foreach (['', 'users', '../../Assets', 'ap_clientes/..', 'AP_CLIENTES', "ap_clientes\0"] as $t) {
            $this->assertFalse(\UploadPolicy::isAllowedTable($t), $t);
        }
    }

    public function testObjectIdBoundaries(): void
    {
        $this->assertTrue(\UploadPolicy::isValidObjectId('1'));
        $this->assertTrue(\UploadPolicy::isValidObjectId('abc_DEF-9'));
        $this->assertTrue(\UploadPolicy::isValidObjectId(str_repeat('a', 64)));
        $this->assertFalse(\UploadPolicy::isValidObjectId(str_repeat('a', 65)));
        $this->assertFalse(\UploadPolicy::isValidObjectId(''));
        foreach (['../x', '1/../../x', 'a b', "1'", '1.2', "1\n", '..'] as $id) {
            $this->assertFalse(\UploadPolicy::isValidObjectId($id), $id);
        }
    }

    public static function traversalNames(): array
    {
        return [
            'unix traversal php' => ['../../index.php'],
            'windows traversal' => ['..\\..\\x.jpg'],
            'absolute path' => ['/etc/passwd'],
        ];
    }

    /** @dataProvider traversalNames */
    public function testTraversalNamesNeverKeepSeparators(string $name): void
    {
        $clean = \UploadPolicy::sanitizeFileName($name);
        if ($clean !== null) {
            $this->assertStringNotContainsString('/', $clean);
            $this->assertStringNotContainsString('\\', $clean);
            $this->assertStringNotContainsString('..', $clean);
        }
        $result = \UploadPolicy::validate('ap_clientes', '1', $name);
        if ($name === '..\\..\\x.jpg') {
            $this->assertTrue($result['ok']);
            $this->assertSame('x.jpg', $result['name']);
        } else {
            $this->assertFalse($result['ok']);
        }
    }

    public static function rejectedNames(): array
    {
        return array_map(fn ($n) => [$n], [
            'shell.php', 'shell.PHP', 'x.phtml', 'x.phar', '.htaccess', 'x.php.jpg', 'x.PhP.png',
            'x.html', 'x.svg', 'x.js', 'x.php5', 'x.pht', 'x.jpg.php', 'noext', '', '.', '..', 'x.php ',
            "x.php\0.jpg", str_repeat('a', 201) . '.jpg',
        ]);
    }

    /** @dataProvider rejectedNames */
    public function testDangerousNamesAreRejected(string $name): void
    {
        $result = \UploadPolicy::validate('ap_clientes', '1', $name);
        $this->assertFalse($result['ok'], $name);
        $this->assertNull($result['dir']);
        $this->assertNull($result['name']);
    }

    public static function acceptedNames(): array
    {
        return [['foto.JPG'], ['contrato.pdf'], ['informe técnico.docx'], ['mapa.kmz']];
    }

    /** @dataProvider acceptedNames */
    public function testAllowedNamesAreAcceptedAndPreserved(string $name): void
    {
        $result = \UploadPolicy::validate('ap_emisor', 'a-1_B', $name);
        $this->assertSame(
            ['ok' => true, 'message' => '', 'name' => $name, 'dir' => 'Uploads/ap_emisor/a-1_B'],
            $result
        );
    }

    public function testSanitizeReplacesUnsafeCharacters(): void
    {
        $this->assertSame('a_b_.jpg', \UploadPolicy::sanitizeFileName("a'b\".jpg"));
        $this->assertNull(\UploadPolicy::sanitizeFileName("\xff\xfe.jpg"));
    }

    public function testValidationMessages(): void
    {
        $this->assertSame('Tabla no permitida', \UploadPolicy::validate('users', '1', 'a.jpg')['message']);
        $this->assertSame('Identificador inválido', \UploadPolicy::validate('ap_emisor', '../x', 'a.jpg')['message']);
        $this->assertSame('Nombre de archivo inválido', \UploadPolicy::validate('ap_emisor', '1', '..')['message']);
        $this->assertSame('Tipo de archivo no permitido', \UploadPolicy::validate('ap_emisor', '1', 'a.php')['message']);
    }
}
