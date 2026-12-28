<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

require_once SECURITY_TEST_ROOT . '/Libraries/Core/Conexion.php';
require_once SECURITY_TEST_ROOT . '/Libraries/Core/Mysql.php';
require_once SECURITY_TEST_ROOT . '/Models/LoginModel.php';

/** Records every prepared statement and the parameters bound to it. */
final class RecordingPdo
{
    /** @var list<array{sql:string, params:array}> */
    public array $calls = [];
    /** @var array<string, mixed>|false */
    public $row = false;

    public function prepare(string $sql): RecordingStatement
    {
        return new RecordingStatement($this, $sql);
    }
}

final class RecordingStatement
{
    public function __construct(private RecordingPdo $pdo, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->pdo->calls[] = ['sql' => $this->sql, 'params' => $params ?? []];
        return true;
    }

    public function fetch(int $mode = 0)
    {
        return $this->pdo->row;
    }
}

/** S1 (F1): login queries must bind request data, never interpolate it. */
final class LoginModelSqlInjectionTest extends TestCase
{
    private RecordingPdo $pdo;
    private \LoginModel $model;

    protected function setUp(): void
    {
        $this->pdo = new RecordingPdo();
        $this->model = (new \ReflectionClass(\LoginModel::class))->newInstanceWithoutConstructor();
        $prop = new \ReflectionProperty(\Mysql::class, 'conexion');
        $prop->setValue($this->model, $this->pdo);
    }

    public static function payloads(): array
    {
        return [
            'hash comment bypass' => ["admin' #"],
            'dash comment bypass' => ["admin' -- "],
            'tautology' => ["' OR '1'='1"],
        ];
    }

    /** @dataProvider payloads */
    public function testValidationBindsUsernameAndPassword(string $payload): void
    {
        $this->model->validation($payload, 'encrypted-pass');

        $this->assertCount(1, $this->pdo->calls);
        $call = $this->pdo->calls[0];
        $this->assertStringNotContainsString($payload, $call['sql']);
        $this->assertSame(
            'SELECT id,state FROM users WHERE username = ? AND password = ? AND state != 0',
            $call['sql']
        );
        $this->assertSame([$payload, 'encrypted-pass'], $call['params']);
    }

    /** @dataProvider payloads */
    public function testValidationEmailBindsEmail(string $payload): void
    {
        $this->model->validation_email($payload);

        $call = $this->pdo->calls[0];
        $this->assertStringNotContainsString($payload, $call['sql']);
        $this->assertSame('SELECT id,names,surnames FROM users WHERE email = ? AND state = 1', $call['sql']);
        $this->assertSame([$payload], $call['params']);
    }

    /** @dataProvider payloads */
    public function testUserInformationBindsEmailAndToken(string $payload): void
    {
        $this->model->user_information($payload, $payload);

        $call = $this->pdo->calls[0];
        $this->assertStringNotContainsString($payload, $call['sql']);
        $this->assertSame(
            'SELECT id,names,surnames FROM users WHERE email = ? AND token = ? AND state = 1',
            $call['sql']
        );
        $this->assertSame([$payload, $payload], $call['params']);
    }

    /** Previous behavior holds: a matching row is returned unchanged; no row returns false. */
    public function testValidationReturnsTheRowForValidCredentials(): void
    {
        $this->pdo->row = ['id' => 1, 'state' => 1];
        $this->assertSame(['id' => 1, 'state' => 1], $this->model->validation('admin', 'enc'));

        $this->pdo->row = false;
        $this->assertFalse($this->model->validation('admin', 'wrong'));
    }
}
