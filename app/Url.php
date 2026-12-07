<?php
declare(strict_types=1);

namespace App;

final class Url
{
    private static ?string $basePath = null;

    /**
     * Returns the application mount path without a trailing slash.
     * Examples: "" at the domain root or "/booking" in a subdirectory.
     */
    public static function basePath(): string
    {
        if (self::$basePath !== null) return self::$basePath;

        $configured = trim((string)(getenv('APP_BASE_PATH') ?: ''));
        if ($configured !== '') {
            return self::$basePath = self::normalizeBasePath($configured);
        }

        if (PHP_SAPI === 'cli') return self::$basePath = '';

        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $scriptFile = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: '';
        $root = realpath(defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__)) ?: dirname(__DIR__);
        $relative = '';
        if ($scriptFile !== '' && str_starts_with($scriptFile, $root . DIRECTORY_SEPARATOR)) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($scriptFile, strlen($root) + 1));
        }
        if ($relative !== '' && str_ends_with($scriptName, '/' . $relative)) {
            return self::$basePath = self::normalizeBasePath(substr($scriptName, 0, -strlen('/' . $relative)));
        }
        if ($relative === 'index.php' && str_ends_with($scriptName, '/index.php')) {
            return self::$basePath = self::normalizeBasePath(substr($scriptName, 0, -10));
        }
        return self::$basePath = '';
    }

    public static function to(string $path = '/'): string
    {
        if ($path === '') $path = '/';
        if ($path[0] === '#') return $path;
        if (!str_starts_with($path, '/')) $path = '/' . $path;
        // Rewrite /admin/ to /zpanel/ for public-facing URLs
        if (str_starts_with($path, '/admin/') || $path === '/admin') {
            $path = '/zpanel' . substr($path, 6);
        }
        $base = self::basePath();
        return $path === '/' ? ($base . '/') : ($base . $path);
    }

    /** Returns the current request path relative to the application mount point. */
    public static function requestPath(): string
    {
        $path = rawurldecode((string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'));
        $base = self::basePath();
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base)) ?: '/';
        }
        // Normalize /zpanel/ to /admin/ for internal path checks
        if (str_starts_with($path, '/zpanel/') || $path === '/zpanel') {
            $path = '/admin' . substr($path, 7);
        }
        return str_starts_with($path, '/') ? $path : '/' . $path;
    }

    /**
     * Accepts only local admin paths and returns a mount-aware URL.
     * Scheme-relative, absolute, encoded traversal and backslash payloads are rejected.
     */
    public static function safeAdminReturn(?string $candidate, string $fallback = '/admin/index.php'): string
    {
        $candidate = trim((string)$candidate);
        if ($candidate === '' || str_starts_with($candidate, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $candidate)) {
            return self::to($fallback);
        }
        $decoded = rawurldecode($candidate);
        if (preg_match('/[\x00-\x1F\x7F]/', $candidate . $decoded) || str_contains($decoded, '\\') || str_contains($decoded, '..')) {
            return self::to($fallback);
        }
        $parts = parse_url($candidate);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user'])) return self::to($fallback);
        $path = (string)($parts['path'] ?? '');
        $base = self::basePath();
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base)) ?: '/';
        }
        if (!preg_match('#^/(?:admin|zpanel)/(?:[a-zA-Z0-9_.-]+/)*[a-zA-Z0-9_.-]+$#', $path)) return self::to($fallback);
        // Normalize zpanel back to admin for internal routing
        if (str_starts_with($path, '/zpanel/')) $path = '/admin' . substr($path, 7);
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        return self::to($path) . $query;
    }

    private static function normalizeBasePath(string $path): string
    {
        $path = '/' . trim(str_replace('\\', '/', $path), '/');
        if ($path === '/') return '';
        if (str_contains(rawurldecode($path), '..') || !preg_match('#^/[A-Za-z0-9._~%@/-]+$#', $path)) return '';
        return rtrim($path, '/');
    }
}
