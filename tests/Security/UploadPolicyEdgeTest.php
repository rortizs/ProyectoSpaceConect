<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

require_once SECURITY_TEST_ROOT . '/Libraries/Core/UploadPolicy.php';
require_once SECURITY_TEST_ROOT . '/Libraries/Core/CronAuth.php';

/** Edge cases raised by the independent verification of S3/S4. */
final class UploadPolicyEdgeTest extends TestCase
{
    public static function bypassNames(): array
    {
        return array_map(fn ($n) => [$n], [
            'shell.php.', 'shell.php ', 'shell.PHP .jpg', 'shell.pHp5.jpg', 'a.pht.jpg',
            '.user.ini', 'x.htaccess', "shell.php\0.jpg", "shell.php\n.jpg", "\xff\xfe.jpg",
        ]);
    }

    /** @dataProvider bypassNames */
    public function testRejectsBypassNames(string $name): void
    {
        $this->assertFalse(\UploadPolicy::validate('ap_clientes', '1', $name)['ok']);
    }

    public function testQuoteNeverReachesSql(): void
    {
        $this->assertSame('o_brien.pdf', \UploadPolicy::validate('ap_clientes', '1', "o'brien.pdf")['name']);
    }

    /** archivos.nombre is varchar(100): longer names must be rejected before touching disk. */
    public function testNameLimitMatchesTheDatabaseColumn(): void
    {
        $this->assertTrue(\UploadPolicy::validate('ap_clientes', '1', str_repeat('ñ', 96) . '.pdf')['ok']);
        $this->assertFalse(\UploadPolicy::validate('ap_clientes', '1', str_repeat('a', 97) . '.pdf')['ok']);
    }

    /** Common names keep their characters instead of becoming underscores. */
    public function testCommonNameCharactersArePreserved(): void
    {
        $this->assertSame('Factura (1).pdf', \UploadPolicy::validate('ap_clientes', '1', 'Factura (1).pdf')['name']);
        $this->assertSame('A&B, v+2.xlsx', \UploadPolicy::validate('ap_clientes', '1', 'A&B, v+2.xlsx')['name']);
    }

    public function testDoubleDotsAreCollapsed(): void
    {
        $this->assertSame('a.jpg', \UploadPolicy::validate('ap_clientes', '1', 'a..jpg')['name']);
    }

    public function testCommonImageFormatsFromPhonesAndScannersAreAllowed(): void
    {
        foreach (['foto.heic', 'scan.tif', 'scan.TIFF'] as $name) {
            $this->assertTrue(\UploadPolicy::validate('ap_clientes', '1', $name)['ok'], $name);
        }
    }

    public function testHeaderWinsOverQuery(): void
    {
        $c = str_repeat('k', 32);
        $this->assertFalse(\CronAuth::isAuthorized('fpm-fcgi', \CronAuth::providedToken(['HTTP_X_CRON_TOKEN' => 'bad'], ['token' => $c]), $c));
    }

    public function testEmptyHeaderFallsBackToQueryToken(): void
    {
        $c = str_repeat('k', 32);
        $this->assertSame($c, \CronAuth::providedToken(['HTTP_X_CRON_TOKEN' => ''], ['token' => $c]));
    }
}
