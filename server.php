<?php

// Let PHP's local development server serve only public static assets directly.
$root = realpath(__DIR__.'/public');
$urlPath = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
$file = realpath($root.$urlPath);
if ($file !== false && str_starts_with($file, $root.DIRECTORY_SEPARATOR) && is_file($file)) {
    return false;
}

require $root.'/index.php';
