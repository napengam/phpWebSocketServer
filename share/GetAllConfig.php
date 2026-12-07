<?php

/**
 * Central configuration loader.
 *
 * Loads config/config.ini, .env files and replaces:
 *   ${DATABASE_HOST}, ${APP_ENV:-production}, __PROJECT_ROOT__, __DOCUMENT_ROOT__, __URL__
 *
 * Environment file priority:
 *   .env, .env.local, .env-{directory}, .env.{APP_ENV}
 *
 * Existing environment variables are never overwritten.
 * Env values are always strings; INI is parsed with INI_SCANNER_NORMAL.
 *
 * Usage:
 *   $config = GetAllConfig::load();
 *   $host = GetAllConfig::get('database.host', 'localhost');
 *   $config = GetAllConfig::load(false, ['database.host']);
 *   $config = GetAllConfig::load(true);   // reload INI and .env files
 *   GetAllConfig::clearCache();
 */
final class GetAllConfig {

    private static array $cache = [];
    private static array $env = [];
    private static array $envLoaded = [];
    private static ?string $projectRoot = null;
    private static ?array $current = null;

    public static function load(bool $reload = false, array $requiredKeys = []): array {
        if (!$reload && self::$current !== null) {
            if ($requiredKeys) {
                self::validate(self::$current, $requiredKeys);
            }
            return self::$current;
        }

        if ($reload || self::$projectRoot === null) {
            self::$projectRoot = self::findProjectRoot(self::getBaseDir(), 'config');
        }
        $projectRoot = self::$projectRoot;

        if ($reload) {
            unset(self::$envLoaded[$projectRoot]);
        }
        self::loadEnvFiles($projectRoot);

        $configFile = $projectRoot . '/config/config.ini';

        if (!$reload && isset(self::$cache[$configFile])) {
            self::$current = self::$cache[$configFile];
            if ($requiredKeys) {
                self::validate(self::$current, $requiredKeys);
            }
            return self::$current;
        }

        $raw = self::readFile($configFile);

        // order matters
        $raw = self::applyEnv($raw);                        // ${VAR}
        $raw = self::applyPlaceholders($raw, $projectRoot); // __XYZ__

        $config = parse_ini_string($raw, true, INI_SCANNER_NORMAL);
        if ($config === false) {
            throw new RuntimeException("Invalid INI syntax in: {$configFile}");
        }

        if ($requiredKeys) {
            self::validate($config, $requiredKeys);
        }

        self::$cache[$configFile] = $config;
        self::$current = $config;
        return $config;
    }

    /**
     * handles multiple env files (never above project root)
     */
    private static function loadEnvFiles(string $startDir): void {
        if (isset(self::$envLoaded[$startDir])) {
            return;
        }
        self::$envLoaded[$startDir] = true;

        // base files first, so APP_ENV can come from them
        self::loadEnv($startDir . '/.env');
        self::loadEnv($startDir . '/.env.local');

        // directory-specific file
        self::loadEnv($startDir . '/.env-' . basename($startDir));

        // optional environment-specific file
        $appEnv = self::envValue('APP_ENV');
        if ($appEnv !== null && preg_match('/^[A-Za-z0-9_-]+$/', $appEnv)) {
            self::loadEnv($startDir . '/.env.' . $appEnv);
        }
    }

    private static function envValue(string $key): ?string {
        if (array_key_exists($key, self::$env)) {
            return self::$env[$key];
        }
        if (isset($_ENV[$key]) && is_scalar($_ENV[$key])) {
            return (string) $_ENV[$key];
        }
        if (isset($_SERVER[$key]) && is_scalar($_SERVER[$key])) {
            return (string) $_SERVER[$key];
        }
        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }
        return null;
    }

    private static function loadEnv(string $file): void {
        if (!is_file($file)) {
            return;
        }
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException("Cannot read .env file: {$file}");
        }

        foreach ($lines as $i => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $lineNumber = $i + 1;
            if (!str_contains($line, '=')) {
                throw new RuntimeException(".env syntax error on line {$lineNumber}: missing '='");
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if (!preg_match('/^[A-Z0-9_]+$/', $key)) {
                throw new RuntimeException(".env invalid key '{$key}' on line {$lineNumber}");
            }
            $value = self::parseEnvValue(trim($value), $lineNumber);

            // do not overwrite existing env (real env first, then earlier files)
            if (self::envValue($key) !== null) {
                continue;
            }
            self::$env[$key] = $value;
        }
    }

    private static function parseEnvValue(string $value, int $lineNumber): string {
        if ($value === '') {
            return '';
        }
        $quote = $value[0];
        // quoted value: everything up to the closing quote, rest (comment) ignored
        if ($quote === '"' || $quote === "'") {
            $end = strpos($value, $quote, 1);
            if ($end === false) {
                throw new RuntimeException(".env unclosed quote on line {$lineNumber}");
            }
            return substr($value, 1, $end - 1);
        }
        // unquoted value: cut inline comment
        return rtrim(preg_replace('/\s+#.*$/', '', $value));
    }

    private static function applyEnv(string $raw): string {
        return preg_replace_callback('/\$\{([A-Z0-9_]+)(:-([^}]*))?\}/', [self::class, 'replaceEnv'], $raw);
    }

    private static function replaceEnv(array $m): string {
        $value = self::envValue($m[1]);
        if ($value === null) {
            $value = $m[3] ?? null;
        }
        // keep original if not found
        if ($value === null) {
            return $m[0];
        }
        // escape for INI double quotes
        return addcslashes($value, '"\\');
    }

    private static function getBaseDir(): string {
        $path = $_SERVER['SCRIPT_FILENAME'] ?? getcwd();
        $real = realpath($path);

        if ($real === false) {
            throw new RuntimeException("Cannot resolve base path");
        }

        return is_file($real) ? dirname($real) : $real;
    }

    private static function findProjectRoot(string $startDir, string $anchor): string {
        $dir = $startDir;

        while ($dir !== dirname($dir)) {
            if (is_dir($dir . DIRECTORY_SEPARATOR . $anchor)) {
                return $dir;
            }
            $dir = dirname($dir);
        }

        throw new RuntimeException("Project root with '{$anchor}' not found");
    }

    private static function readFile(string $file): string {
        if (!is_file($file)) {
            throw new RuntimeException("Config not found: {$file}");
        }

        $content = file_get_contents($file);
        if ($content === false) {
            throw new RuntimeException("Cannot read config: {$file}");
        }

        return $content;
    }

    private static function applyPlaceholders(string $raw, string $projectRoot): string {
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? $projectRoot;
        $url = self::detectUrl($projectRoot);

        return str_replace(
                ['__DOCUMENT_ROOT__', '__PROJECT_ROOT__', '__URL__'],
                [$documentRoot, $projectRoot, $url],
                $raw
        );
    }

    private static function detectUrl(string $projectRoot): string {
        if (PHP_SAPI === 'cli') {
            return 'file://' . $projectRoot . '/';
        }
        $https = (
                (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
                ($_SERVER['SERVER_PORT'] ?? 80) == 443 ||
                ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        );
        $scheme = $https ? 'https://' : 'http://';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        // only allow valid host[:port] characters
        if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) {
            $host = 'localhost';
        }
        $basePath = self::detectBasePath($projectRoot);
        return $scheme . $host . $basePath . '/';
    }

    private static function detectBasePath(string $projectRoot): string {
        $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        $realRoot = realpath($projectRoot);
        if ($documentRoot === false || $realRoot === false) {
            return self::detectBasePathFromScript();
        }
        $documentRoot = rtrim(str_replace('\\', '/', $documentRoot), '/');
        $realRoot = str_replace('\\', '/', $realRoot);
        if ($realRoot === $documentRoot) {
            return '';
        }
        if (!str_starts_with($realRoot, $documentRoot . '/')) {
            return self::detectBasePathFromScript();
        }
        return substr($realRoot, strlen($documentRoot));
    }

    private static function detectBasePathFromScript(): string {
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        return rtrim(dirname($scriptName), '/\\');
    }

    private static function validate(array $config, array $required): void {
        foreach ($required as $key) {
            $value = self::config_get($config, $key);

            if ($value === null || $value === '') {
                throw new RuntimeException("Missing config: $key");
            }
        }
    }

    private static function config_get(array $config, string $key): mixed {
        foreach (explode('.', $key) as $part) {
            if (!is_array($config) || !array_key_exists($part, $config)) {
                return null;
            }
            $config = $config[$part];
        }

        return $config;
    }

    public static function clearCache(): void {
        self::$cache = [];
        self::$env = [];
        self::$envLoaded = [];
        self::$projectRoot = null;
        self::$current = null;
    }

    public static function get(string $path, mixed $default = null): mixed {
        $value = self::config_get(self::load(), $path);

        return $value ?? $default;
    }
}