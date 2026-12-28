<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;
use Tests\Security\Support\ChildProcess;

/** S3 (F3): /cronjob/run and /tasks/* reject callers without a valid cron token. */
final class CronEndpointsTest extends TestCase
{
    private const TOKEN = 'a3f1c9d27b6e4058913ac2d4e7f60b81a3f1c9d27b6e4058913ac2d4e7f60b81';
    private const DENIED = '{"status":false,"msg":"Acceso denegado"}';

    public static function endpoints(): array
    {
        return [
            'cronjob/run' => ['Cronjob', 'run'],
            'tasks/client_deuda_suspend' => ['Tasks', 'client_deuda_suspend'],
            'tasks/invoice_receipts' => ['Tasks', 'invoice_receipts'],
            'tasks/invoice_send_whatsapp' => ['Tasks', 'invoice_send_whatsapp'],
        ];
    }

    private function call(string $controller, string $method, array $input = []): array
    {
        return ChildProcess::run('cron_harness.php', array_merge(
            ['controller' => $controller, 'method' => $method, 'sapi' => 'fpm-fcgi'],
            $input
        ));
    }

    private function assertDenied(array $r): void
    {
        $this->assertSame('', $r['stderr']);
        $this->assertSame(self::DENIED, $r['stdout']);
        $this->assertSame(403, $r['result']['status']);
        $this->assertFalse($r['result']['parent_constructed'], 'no DB connection for rejected calls');
        $this->assertFalse($r['result']['method_reached']);
        $this->assertSame([], $r['result']['db_calls']);
        $this->assertSame([], $r['result']['model_calls']);
    }

    private function assertProceeded(array $r): void
    {
        $this->assertSame('', $r['stderr']);
        $this->assertStringNotContainsString('Acceso denegado', $r['stdout']);
        $this->assertNotSame(403, $r['result']['status']);
        $this->assertTrue($r['result']['parent_constructed']);
        $this->assertTrue($r['result']['method_reached']);
        $this->assertNotSame([], array_merge($r['result']['db_calls'], $r['result']['model_calls']), 'task ran');
    }

    /** @dataProvider endpoints */
    public function testNoTokenConfiguredFailsClosed(string $c, string $m): void
    {
        $this->assertDenied($this->call($c, $m));
        // Even a caller guessing an empty / any token is denied.
        $this->assertDenied($this->call($c, $m, ['server' => ['HTTP_X_CRON_TOKEN' => ''], 'get' => ['token' => '']]));
        $this->assertDenied($this->call($c, $m, ['get' => ['token' => self::TOKEN]]));
    }

    /** @dataProvider endpoints */
    public function testShortConfiguredTokenFailsClosed(string $c, string $m): void
    {
        $this->assertDenied($this->call($c, $m, [
            'env' => ['SPACECONECT_CRON_TOKEN' => 'short'],
            'server' => ['HTTP_X_CRON_TOKEN' => 'short'],
        ]));
    }

    /** @dataProvider endpoints */
    public function testWrongTokenIsDenied(string $c, string $m): void
    {
        $env = ['SPACECONECT_CRON_TOKEN' => self::TOKEN];
        $this->assertDenied($this->call($c, $m, ['env' => $env, 'server' => ['HTTP_X_CRON_TOKEN' => strrev(self::TOKEN)]]));
        $this->assertDenied($this->call($c, $m, ['env' => $env, 'get' => ['token' => 'nope']]));
        $this->assertDenied($this->call($c, $m, ['env' => $env]));
    }

    /** @dataProvider endpoints */
    public function testCorrectTokenInHeaderProceeds(string $c, string $m): void
    {
        $this->assertProceeded($this->call($c, $m, [
            'env' => ['SPACECONECT_CRON_TOKEN' => self::TOKEN],
            'server' => ['HTTP_X_CRON_TOKEN' => self::TOKEN],
        ]));
    }

    /** @dataProvider endpoints */
    public function testCorrectTokenInQueryProceeds(string $c, string $m): void
    {
        $this->assertProceeded($this->call($c, $m, [
            'env' => ['SPACECONECT_CRON_TOKEN' => self::TOKEN],
            'get' => ['token' => self::TOKEN],
        ]));
    }

    /** @dataProvider endpoints */
    public function testConstantTokenIsHonoured(string $c, string $m): void
    {
        $this->assertProceeded($this->call($c, $m, [
            'constants' => ['CRON_TOKEN' => self::TOKEN],
            'server' => ['HTTP_X_CRON_TOKEN' => self::TOKEN],
        ]));
        $this->assertDenied($this->call($c, $m, [
            'constants' => ['CRON_TOKEN' => self::TOKEN],
            'server' => ['HTTP_X_CRON_TOKEN' => 'wrong'],
        ]));
    }

    /** @dataProvider endpoints */
    public function testCliStaysAllowedWithoutToken(string $c, string $m): void
    {
        $this->assertProceeded($this->call($c, $m, ['sapi' => 'cli']));
    }

    /** Without the harness override the real PHP_SAPI (cli here) is used. */
    public function testSapiOverrideIsIgnoredOutsideTheHarness(): void
    {
        $code = 'putenv("SPACECONECT_CRON_TEST_SAPI=fpm-fcgi"); require "Libraries/Core/CronAuth.php";'
            . ' CronAuth::enforce(); echo "passed";';
        $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, SECURITY_TEST_ROOT);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($proc);
        $this->assertSame('passed', $out);
        $this->assertSame('', $err);
    }
}
