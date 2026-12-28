<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;
use Tests\Security\Support\ChildProcess;

/** S2 (F2): assign_permissions() requires a session and the USERS "a" (Asignar permisos) right. */
final class PermissionsAuthTest extends TestCase
{
    private const POST = [
        'idprofile' => '7',
        'modules' => [
            ['idmodule' => '1', 'r' => '1', 'a' => '1'],
            ['idmodule' => '2', 'v' => '1'],
        ],
    ];

    public function testAnonymousRequestIsRejectedWith401(): void
    {
        $out = ChildProcess::run('permissions_harness.php', ['session' => [], 'post' => self::POST]);

        $this->assertSame('', $out['stderr']);
        $this->assertSame(
            '{"status":false,"msg":"Sesión expirada, inicie sesión nuevamente."}',
            $out['stdout']
        );
        $this->assertSame(401, $out['result']['status']);
        $this->assertSame([], $out['result']['calls']);
    }

    public function testLoggedInWithoutAssignRightIsRejectedWith403(): void
    {
        $out = ChildProcess::run('permissions_harness.php', [
            'session' => ['login' => true],
            'permits' => ['r' => 1, 'a' => 0, 'e' => 0, 'v' => 1],
            'post' => self::POST,
        ]);

        $this->assertSame('', $out['stderr']);
        $this->assertSame(
            '{"status":false,"msg":"No tiene permiso para asignar permisos."}',
            $out['stdout']
        );
        $this->assertSame(403, $out['result']['status']);
        $this->assertSame([], $out['result']['calls']);
        $this->assertSame([3], $out['result']['consent']);
    }

    /** Previous behavior holds for an authorized user. */
    public function testAuthorizedUserKeepsCurrentBehavior(): void
    {
        $out = ChildProcess::run('permissions_harness.php', [
            'session' => ['login' => true],
            'permits' => ['r' => 1, 'a' => 1, 'e' => 0, 'v' => 1],
            'post' => self::POST,
        ]);

        $this->assertSame('', $out['stderr']);
        $this->assertSame('{"status":true,"msg":"Los permisos se asignaron con exito."}', $out['stdout']);
        $this->assertNotSame(401, $out['result']['status']);
        $this->assertNotSame(403, $out['result']['status']);
        $this->assertSame([3], $out['result']['consent']);
        $this->assertSame(
            [
                ['remove', 7],
                ['assign_permissions', 7, '1', 1, 1, 0, 0],
                ['assign_permissions', 7, '2', 0, 0, 0, 1],
            ],
            $out['result']['calls']
        );
    }
}
