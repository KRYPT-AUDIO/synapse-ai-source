<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$root = __DIR__;
$extensions = ['php', 'css', 'js', 'html', 'svg'];
$ignored = '/(^|\/)(\.git|node_modules|vendor|cache|logs|backups?)(\/|$)/i';

$files = [];

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
    if (!$file->isFile()) {
        continue;
    }

    $path = substr($file->getPathname(), strlen($root) + 1);
    $name = basename($path);
    $extension = strtolower($file->getExtension());

    if (
        $name === 'dev-watch.php' ||
        preg_match($ignored, $path) ||
        preg_match('/\.backup|\.pre-|~$/i', $name) ||
        !in_array($extension, $extensions, true)
    ) {
        continue;
    }

    $hash = hash_file('sha256', $file->getPathname());

    if ($hash !== false) {
        $files[] = $path . ':' . $hash;
    }
}

sort($files);

echo json_encode([
    'version' => hash('sha256', implode("\n", $files))
]);
