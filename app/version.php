<?php
declare(strict_types=1);

// Use the same files on the desktop and the session-free polling endpoint.
function desktop_version(): array
{
    $root = dirname(__DIR__);
    $hash = hash_init('sha256');
    $latest = 0;
    foreach (['app/*.php', 'public/*.php', 'public/partials/*.php', 'public/assets/app.js', 'public/assets/app.css'] as $pattern) {
        $files = glob($root . '/' . $pattern);
        if (!$files) throw new RuntimeException('Missing application files.');
        foreach ($files as $file) {
            $modified = filemtime($file);
            $digest = hash_file('sha256', $file);
            if ($modified === false || $digest === false) throw new RuntimeException('Unreadable application file.');
            $latest = max($latest, $modified);
            hash_update($hash, basename($file) . ':' . $digest);
        }
    }
    $id = substr(hash_final($hash), 0, 16);
    return ['id'=>$id, 'label'=>'v' . gmdate('Y.m.d', $latest) . '-' . substr($id, 0, 8)];
}
