<?php

/**
 * Token check for the cron-only endpoints (/cronjob/run and every /tasks/* action).
 *
 * The token comes from env SPACECONECT_CRON_TOKEN (first) or constant CRON_TOKEN, must be at least
 * 32 chars, and is sent as header "X-Cron-Token" or "?token=". CLI is always allowed. No usable
 * token configured => every web call is denied (fail closed).
 */
final class CronAuth
{
    public const MIN_LENGTH = 32;

    public static function configuredToken(): ?string
    {
        $token = getenv('SPACECONECT_CRON_TOKEN');
        if ($token === false || trim((string) $token) === '') {
            $token = defined('CRON_TOKEN') ? CRON_TOKEN : null;
        }
        if (!is_string($token)) {
            return null;
        }
        $token = trim($token);
        return strlen($token) >= self::MIN_LENGTH ? $token : null;
    }

    public static function providedToken(array $server, array $get): ?string
    {
        // A present but empty header counts as missing, so it does not shadow ?token=.
        $header = $server['HTTP_X_CRON_TOKEN'] ?? null;
        if (is_string($header) && $header !== '') {
            return $header;
        }
        $token = $get['token'] ?? null;
        return is_string($token) && $token !== '' ? $token : null;
    }

    public static function isAuthorized(string $sapi, ?string $provided, ?string $configured): bool
    {
        if ($sapi === 'cli') {
            return true;
        }
        if ($configured === null || $configured === '' || $provided === null || $provided === '') {
            return false;
        }
        return hash_equals($configured, $provided);
    }

    /** @return list<string> Headers for internal HTTP calls to /tasks/*. */
    public static function requestHeaders(): array
    {
        $token = self::configuredToken();
        return $token === null ? [] : ['X-Cron-Token: ' . $token];
    }

    /** Sends 403 + JSON and exits unless the caller is authorized. */
    public static function enforce(): void
    {
        $authorized = self::isAuthorized(
            self::sapi(),
            self::providedToken($_SERVER, $_GET),
            self::configuredToken()
        );
        if ($authorized) {
            return;
        }
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => false, 'msg' => 'Acceso denegado'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * PHP_SAPI, except that the security test harness (which defines SECURITY_TEST_HARNESS) may
     * pretend to be a web SAPI through env SPACECONECT_CRON_TEST_SAPI. Ignored in production.
     */
    private static function sapi(): string
    {
        if (defined('SECURITY_TEST_HARNESS')) {
            $fake = getenv('SPACECONECT_CRON_TEST_SAPI');
            if (is_string($fake) && $fake !== '') {
                return $fake;
            }
        }
        return PHP_SAPI;
    }
}
