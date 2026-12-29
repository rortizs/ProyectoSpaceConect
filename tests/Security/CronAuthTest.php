<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

require_once SECURITY_TEST_ROOT . '/Libraries/Core/CronAuth.php';

/** S3 (F3): pure decision logic of the cron token check. */
final class CronAuthTest extends TestCase
{
    private const TOKEN = 'a3f1c9d27b6e4058913ac2d4e7f60b81a3f1c9d27b6e4058913ac2d4e7f60b81';

    /** @var string|false */
    private $savedEnv;

    protected function setUp(): void
    {
        $this->savedEnv = getenv('SPACECONECT_CRON_TOKEN');
        putenv('SPACECONECT_CRON_TOKEN');
    }

    protected function tearDown(): void
    {
        putenv($this->savedEnv === false ? 'SPACECONECT_CRON_TOKEN' : 'SPACECONECT_CRON_TOKEN=' . $this->savedEnv);
    }

    public function testCliIsAlwaysAuthorized(): void
    {
        $this->assertTrue(\CronAuth::isAuthorized('cli', null, null));
        $this->assertTrue(\CronAuth::isAuthorized('cli', 'x', self::TOKEN));
    }

    public function testWebWithoutConfiguredTokenIsDenied(): void
    {
        $this->assertFalse(\CronAuth::isAuthorized('apache2handler', null, null));
        $this->assertFalse(\CronAuth::isAuthorized('apache2handler', self::TOKEN, null));
        $this->assertFalse(\CronAuth::isAuthorized('fpm-fcgi', '', ''));
    }

    public function testWebWithoutProvidedTokenIsDenied(): void
    {
        $this->assertFalse(\CronAuth::isAuthorized('fpm-fcgi', null, self::TOKEN));
        $this->assertFalse(\CronAuth::isAuthorized('fpm-fcgi', '', self::TOKEN));
    }

    public function testWrongTokenIsDenied(): void
    {
        $this->assertFalse(\CronAuth::isAuthorized('fpm-fcgi', strrev(self::TOKEN), self::TOKEN));
        $this->assertFalse(\CronAuth::isAuthorized('fpm-fcgi', substr(self::TOKEN, 0, 40), self::TOKEN));
    }

    public function testCorrectTokenIsAuthorized(): void
    {
        $this->assertTrue(\CronAuth::isAuthorized('fpm-fcgi', self::TOKEN, self::TOKEN));
    }

    public function testProvidedTokenFromHeaderOrQuery(): void
    {
        $this->assertSame(self::TOKEN, \CronAuth::providedToken(['HTTP_X_CRON_TOKEN' => self::TOKEN], []));
        $this->assertSame(self::TOKEN, \CronAuth::providedToken([], ['token' => self::TOKEN]));
        $this->assertSame('hdr', \CronAuth::providedToken(['HTTP_X_CRON_TOKEN' => 'hdr'], ['token' => 'qs']));
        $this->assertNull(\CronAuth::providedToken([], []));
        $this->assertNull(\CronAuth::providedToken([], ['token' => ['array']]));
    }

    public function testConfiguredTokenFromEnvAndLengthRule(): void
    {
        $this->assertNull(\CronAuth::configuredToken());

        putenv('SPACECONECT_CRON_TOKEN=' . self::TOKEN . "\n");
        $this->assertSame(self::TOKEN, \CronAuth::configuredToken());

        putenv('SPACECONECT_CRON_TOKEN=' . str_repeat('a', 31));
        $this->assertNull(\CronAuth::configuredToken(), '31 chars is too short');

        putenv('SPACECONECT_CRON_TOKEN=' . str_repeat('a', 32));
        $this->assertSame(str_repeat('a', 32), \CronAuth::configuredToken());
    }

    public function testRequestHeadersCarryTheConfiguredToken(): void
    {
        $this->assertSame([], \CronAuth::requestHeaders());

        putenv('SPACECONECT_CRON_TOKEN=' . self::TOKEN);
        $this->assertSame(['X-Cron-Token: ' . self::TOKEN], \CronAuth::requestHeaders());
    }

    /** Every internal curl call must send the header (ties CronjobMethods to the check). */
    public function testEveryCronjobMethodsCurlCallSendsTheHeader(): void
    {
        $src = file_get_contents(SECURITY_TEST_ROOT . '/Libraries/MikroTik/CronjobMethods.php');
        $inits = preg_match_all('/curl_init\(/', $src);
        $headers = preg_match_all('/curl_setopt\(\$ch, CURLOPT_HTTPHEADER, CronAuth::requestHeaders\(\)\);/', $src);
        $this->assertSame(4, $inits);
        $this->assertSame($inits, $headers);

        // Each header setopt sits between its own curl_init and curl_exec.
        $blocks = preg_split('/curl_init\(/', $src);
        array_shift($blocks);
        foreach ($blocks as $block) {
            $beforeExec = strstr($block, 'curl_exec', true);
            $this->assertStringContainsString('CURLOPT_HTTPHEADER, CronAuth::requestHeaders()', $beforeExec);
        }
    }
}
