<?php

$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if ($uri === '/absen/') {
    header('Location: /', true, 302);

    return;
}
$file = realpath(__DIR__.$uri);
if ($uri !== '/' && $file && str_starts_with($file, __DIR__.DIRECTORY_SEPARATOR) && is_file($file)) {
    return false;
}
require __DIR__.'/index.php';
