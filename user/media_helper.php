<?php
function resolveRestaurantMedia(?string $path, string $fallback = '../assets/images/pizza.jpg'): string {
    $clean = trim((string)$path);
    if ($clean === '') {
        return $fallback;
    }
    if (preg_match('#^https?://#i', $clean)) {
        return $clean;
    }

    $fileOnly = basename(str_replace('\\', '/', $clean));

    $candidateDirs = [
        ['dir' => realpath(__DIR__ . '/../assets/images'), 'webPrefix' => '../assets/images/'],
        ['dir' => realpath(__DIR__ . '/../images'),         'webPrefix' => '../images/'],
        ['dir' => realpath(__DIR__ . '/images'),            'webPrefix' => 'images/'],
        ['dir' => realpath(__DIR__ . '/assets/images'),     'webPrefix' => 'assets/images/'],
    ];

    $foundFiles = [];
    foreach ($candidateDirs as $info) {
        if (!$info['dir'] || !is_dir($info['dir'])) {
            continue;
        }
        foreach (scandir($info['dir']) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $info['dir'] . DIRECTORY_SEPARATOR . $entry;
            if (is_file($full) && preg_match('/\.(jpe?g|png|webp|gif)$/i', $entry)) {
                $foundFiles[] = [
                    'name' => $entry,
                    'url'  => $info['webPrefix'] . rawurlencode($entry)
                ];
            }
        }
    }

    // 1. Exact case-insensitive match
    foreach ($foundFiles as $f) {
        if (strcasecmp($f['name'], $fileOnly) === 0) {
            return $f['url'];
        }
    }

    // 2. Match filename ignoring extension (.jpg / .jpeg / .webp / .png)
    $targetBase = strtolower(pathinfo($fileOnly, PATHINFO_FILENAME));
    if ($targetBase !== '') {
        foreach ($foundFiles as $f) {
            if (strtolower(pathinfo($f['name'], PATHINFO_FILENAME)) === $targetBase) {
                return $f['url'];
            }
        }
    }

    // 3. Match by food keyword
    $keywords = ['biryani', 'pizza', 'burger', 'dosa', 'idly', 'shawarma', 'salad', 'tandoori', 'paratha', 'parotta', 'cake', 'pancake', 'ice'];
    $hay = strtolower($fileOnly);
    foreach ($keywords as $kw) {
        if (strpos($hay, $kw) !== false) {
            foreach ($foundFiles as $f) {
                if (stripos($f['name'], $kw) !== false) {
                    return $f['url'];
                }
            }
        }
    }

    // 4. First real image available in any matched folder
    if (!empty($foundFiles)) {
        return $foundFiles[0]['url'];
    }

    return $fallback;
}