<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../src/PhotoStore.php';

// Sends one item photo to the browser. The photos are kept outside this web folder, so this page is the
// only way to them, and it only accepts the random file names that PhotoStore gives out.
$name = $_GET['f'] ?? '';
$path = is_string($name) ? (new PhotoStore(photo_dir()))->path($name) : null;
if ($path === null) {
    http_response_code(404);
    exit('Photo not found.');
}

header('Content-Type: ' . PhotoStore::contentType($name));
header('Content-Length: ' . filesize($path));
// The browser must show the file as the picture type above and nothing else.
header('X-Content-Type-Options: nosniff');
// A photo never changes under its name (a replaced photo gets a new name), so the browser may keep it.
header('Cache-Control: public, max-age=604800, immutable');
readfile($path);
