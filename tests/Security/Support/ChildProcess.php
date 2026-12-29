<?php

declare(strict_types=1);

namespace Tests\Security\Support;

/**
 * Runs a fixture script in a separate PHP process so controllers that call
 * session_start(), header(), die() or define globals do not leak into PHPUnit.
 */
final class ChildProcess
{
    /**
     * @param array<string, mixed> $input JSON-encoded and passed to the fixture.
     * @return array{exit:int, stdout:string, stderr:string, result:array<string, mixed>|null}
     */
    public static function run(string $fixture, array $input): array
    {
        $root = dirname(__DIR__, 3);
        $cmd = [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'session.save_path=' . sys_get_temp_dir(),
            __DIR__ . '/../Fixtures/' . $fixture];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        fwrite($pipes[0], json_encode($input));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        // Fixtures print the controller output, then a marker line with their observations.
        $result = null;
        $marker = "\n@@RESULT@@";
        $pos = strrpos($stdout, $marker);
        if ($pos !== false) {
            $result = json_decode(substr($stdout, $pos + strlen($marker)), true);
            $stdout = substr($stdout, 0, $pos);
        }
        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'result' => $result];
    }
}
