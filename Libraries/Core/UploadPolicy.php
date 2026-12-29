<?php

/**
 * Allowlist policy for POST /archivos/upload (OWASP A04/A08).
 * Pure static helpers: no I/O, no globals.
 */
final class UploadPolicy
{
    public const ALLOWED_TABLES = ['ap_clientes', 'ap_emisor', 'ap_receptor'];

    public const ALLOWED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff', 'heic',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'odt', 'ods', 'odp', 'csv', 'txt',
        'zip', 'rar', '7z', 'kml', 'kmz', 'mp4', 'mov',
    ];

    /** archivos.nombre is varchar(100) (sql/base_de_datos.sql). */
    private const MAX_NAME_CHARS = 100;

    /** Extensions that a web server may execute; rejected anywhere after the first name segment. */
    private const SCRIPT_EXTENSION_PATTERN = '/^(php\d*|phtml|phar|pht|phps|cgi|pl|py|sh|htaccess)$/i';

    public static function isAllowedTable(string $tabla): bool
    {
        return in_array($tabla, self::ALLOWED_TABLES, true);
    }

    public static function isValidObjectId(string $objectId): bool
    {
        // \z (not $) so a trailing newline is not accepted.
        return preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $objectId) === 1;
    }

    /** Returns a safe base name, or null when the name cannot be made safe. */
    public static function sanitizeFileName(string $name): ?string
    {
        if (strlen($name) > self::MAX_NAME_CHARS * 8) {
            return null;
        }
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $name);
        if ($name === null) { // invalid UTF-8
            return null;
        }
        // Quotes, backslashes, ";" and "#" never survive (the name reaches interpolated SQL).
        $name = preg_replace('/[^\p{L}\p{N}._ ()&,+-]/u', '_', $name);
        if ($name === null) {
            return null;
        }
        $name = preg_replace('/\.{2,}/', '.', $name);
        $name = ltrim(trim($name), '.');
        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..' || mb_strlen($name, 'UTF-8') > self::MAX_NAME_CHARS) {
            return null;
        }
        return $name;
    }

    public static function isAllowedExtension(string $fileName): bool
    {
        $segments = explode('.', $fileName);
        if (count($segments) < 2) {
            return false;
        }
        $extension = strtolower((string) end($segments));
        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return false;
        }
        // Double-extension tricks such as "shell.php.jpg".
        foreach (array_slice($segments, 1) as $segment) {
            if (preg_match(self::SCRIPT_EXTENSION_PATTERN, trim($segment)) === 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array{ok:bool, message:string, name:?string, dir:?string}
     */
    public static function validate(string $tabla, string $objectId, string $name): array
    {
        if (!self::isAllowedTable($tabla)) {
            return self::reject('Tabla no permitida');
        }
        if (!self::isValidObjectId($objectId)) {
            return self::reject('Identificador inválido');
        }
        $clean = self::sanitizeFileName($name);
        if ($clean === null) {
            return self::reject('Nombre de archivo inválido');
        }
        if (!self::isAllowedExtension($clean)) {
            return self::reject('Tipo de archivo no permitido');
        }
        return ['ok' => true, 'message' => '', 'name' => $clean, 'dir' => "Uploads/{$tabla}/{$objectId}"];
    }

    private static function reject(string $message): array
    {
        return ['ok' => false, 'message' => $message, 'name' => null, 'dir' => null];
    }
}
