<?php

/**
 * ClassLoader
 * -----------
 * Unified autoloader and route helper.
 *
 * - Scans configured source folders for PHP files.
 * - Extracts class/interface/trait/enum names via token parsing.
 * - Builds /autoload/autoload_map.php (only if it does not exist):
 *     [
 *       'classes' => [ FQCN => relative file path ],
 *       'routes'  => [ shortClassName => relative file path ]
 *     ]
 * - Registers an autoloader based on the map. The map is never
 *   updated at runtime. Delete autoload_map.php on deployment.
 *
 * Project root: the highest ancestor directory of the start directory
 * that directly contains the folder 'autoload'.
 *
 * Usage:
 *   ClassLoader::load(['src', 'lib']);
 *   ClassLoader::load(['classes' => ['src', 'lib'], 'routes' => ['/GUI/', '/Api/']]);
 */
class ClassLoader {

    private static array $mapCache = [];
    private static string $basePath = '';
    private static array $paths = [];
    private static string $mapFile = '';
    private static bool $registered = false;

    public static function load(array $paths): void {
        if (self::$registered) {
            return;
        }
        $start = $_SERVER['SCRIPT_FILENAME'] ?? getcwd();
        $startDir = is_file($start) ? dirname($start) : $start;
        $startDir = realpath($startDir) ?: $startDir;
        $basePath = self::findProjectFolder($startDir, 'autoload');
        $autoloadDir = $basePath . '/autoload';
        if (!is_dir($autoloadDir)) {
            mkdir($autoloadDir, 0775, true);
        }
        self::$basePath = $basePath;
        self::$paths = $paths;
        self::$mapFile = $autoloadDir . '/autoload_map.php';
        self::$mapCache = is_file(self::$mapFile) ? require self::$mapFile : self::buildAutoloadMap();
        self::$registered = true;
        spl_autoload_register([self::class, 'autoload']);
    }

    public static function autoload(string $class): void {
        $entry = self::$mapCache['classes'][$class] ?? null;
        if ($entry === null) {
            return;
        }
        $full = self::$basePath . '/' . $entry;
        if (!is_file($full)) {
            return;
        }
        require_once $full;
    }

    private static function buildAutoloadMap(): array {
        $basePath = self::$basePath;
        $paths = self::$paths;
        $cpaths = $paths;
        $guiRoutes = [];
        if (isset($paths['classes']) && is_array($paths['classes'])) {
            $cpaths = $paths['classes'];
            $guiRoutes = $paths['routes'] ?? [];
        }
        $classes = [];
        $routes = [];
        $seenFiles = [];
        $shortIndex = [];
        $normalizedBase = rtrim(str_replace('\\', '/', realpath($basePath)), '/');
        foreach ($cpaths as $path) {
            $fullPath = realpath("$basePath/$path");
            if (!$fullPath || !is_dir($fullPath)) {
                throw new Exception("Invalid path: {$path}");
            }
            $rii = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($fullPath, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($rii as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $realPath = $file->getRealPath();
                if (isset($seenFiles[$realPath])) {
                    continue;
                }
                $seenFiles[$realPath] = true;
                $normalizedFile = str_replace('\\', '/', $realPath);
                $filePath = ltrim(substr($normalizedFile, strlen($normalizedBase)), '/');
                $isRoute = self::matchesRoute($filePath, $guiRoutes);
                $defs = self::extractDefinitions($realPath);
                foreach ($defs as $def) {
                    if (isset($classes[$def])) {
                        throw new Exception(
                                        "Duplicate class '{$def}' found in:\n" .
                                        "- {$classes[$def]}\n" .
                                        "- {$filePath}"
                                );
                    }
                    $classes[$def] = $filePath;
                    $short = basename(str_replace('\\', '/', $def));
                    if (isset($shortIndex[$short])) {
                        $shortIndex[$short] = false;
                        unset($routes[$short]);
                        continue;
                    }
                    $shortIndex[$short] = $def;
                    if ($isRoute) {
                        $routes[$short] = $filePath;
                    }
                }
            }
        }
        if (empty($classes)) {
            throw new Exception("Autoload map is empty — no classes found.");
        }
        ksort($classes);
        ksort($routes);
        $data = [
            'classes' => $classes,
            'routes' => $routes,
        ];
        self::writeMapFile(self::$mapFile, $data);
        return $data;
    }

    private static function matchesRoute(string $filePath, array $guiRoutes): bool {
        foreach ($guiRoutes as $p) {
            if (strpos($filePath, $p) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Extracts PHP class/interface/trait/enum names from a file.
     */
    private static function extractDefinitions(string $file): array {
        $contents = file_get_contents($file);
        if ($contents === false) {
            return [];
        }
        $tokens = token_get_all($contents);
        $defs = [];
        $namespace = '';
        $count = count($tokens);
        $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i])) {
                continue;
            }
            $type = $tokens[$i][0];
            if ($type === T_NAMESPACE) {
                $namespace = '';
                $i++;
                while ($i < $count) {
                    $token = $tokens[$i];
                    if (is_string($token) && ($token === ';' || $token === '{')) {
                        break;
                    }
                    if (is_array($token) && in_array($token[0], [T_STRING, T_NS_SEPARATOR, T_NAME_QUALIFIED], true)) {
                        $namespace .= $token[1];
                    }
                    $i++;
                }
                $namespace = trim($namespace, "\\ \t\n\r");
                continue;
            }
            if (!in_array($type, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                continue;
            }
            $previous = $i - 1;
            while ($previous >= 0 && is_array($tokens[$previous]) && in_array($tokens[$previous][0], $skip, true)) {
                $previous--;
            }
            if ($previous >= 0 && is_array($tokens[$previous]) && in_array($tokens[$previous][0], [T_NEW, T_DOUBLE_COLON], true)) {
                continue;
            }
            $i++;
            while ($i < $count && is_array($tokens[$i]) && in_array($tokens[$i][0], $skip, true)) {
                $i++;
            }
            if ($i < $count && is_array($tokens[$i]) && $tokens[$i][0] === T_STRING) {
                $name = $tokens[$i][1];
                $defs[] = $namespace === '' ? $name : $namespace . '\\' . $name;
            }
        }
        return array_values(array_unique($defs));
    }

    /**
     * Writes the unified autoload map file.
     */
    private static function writeMapFile(string $file, array $data): void {
        $tmpFile = $file . '.' . getmypid() . '.tmp';
        $content = "<?php\n\n" .
                "// Auto-generated combined autoload map. Do not edit manually.\n" .
                "// Generated on: " . date('Y-m-d H:i:s') . "\n\n" .
                "return " . var_export($data, true) . ";\n";
        file_put_contents($tmpFile, $content, LOCK_EX);
        rename($tmpFile, $file);
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    }

    /*
     * $anchor must be a file or directory just one
     * below project directory
     */
    private static function findProjectFolder(string $startDir, string $anchor): string {
        $dir = $startDir;
        $found = null;
        while ($dir !== dirname($dir)) {
            if (file_exists($dir . DIRECTORY_SEPARATOR . $anchor)) {
                $found = $dir;
            }
            $dir = dirname($dir);
        }
        if ($found === null) {
            throw new Exception("Project root containing '{$anchor}' not found.");
        }
        return $found;
    }

    public static function getMap(): array {
        return self::$mapCache;
    }

    public static function getRoutes(): array {
        return self::$mapCache['routes'] ?? [];
    }

    /**
     * Dynamically load a controller by short name
     * Example: ClassLoader::createRoute('DashboardController');
     */
    public static function createRoute(string $shortName): bool {
        $entry = self::$mapCache['routes'][$shortName] ?? null;
        if ($entry === null) {
            return false;
        }
        $file = self::$basePath . '/' . $entry;
        if (!is_file($file)) {
            return false;
        }
        require_once $file;
        return true;
    }
}