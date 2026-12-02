<?php
// Reads config from environment variables (Render) with an optional local .env file fallback.
if (!function_exists('env')) {
    (function () {
        $file = __DIR__ . '/../.env';
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\"'");
                if (getenv($k) === false) putenv("$k=$v");
            }
        }
    })();
    function env(string $key, $default = '') {
        $v = getenv($key);
        return ($v === false || $v === '') ? $default : $v;
    }
}
