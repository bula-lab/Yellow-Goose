<?php
$local = __DIR__ . '/vendor/autoload.php';
$autoload = require (is_file($local) ? $local : dirname(__DIR__, 2) . '/vendor/autoload.php');
$autoload->addPsr4('Arena\\', __DIR__ . '/src/Arena');
$data = realpath(getenv('LIVE_DATA_DIR') ?: __DIR__ . '/var');
$public = realpath(__DIR__ . '/public');
if (!$data || $data === $public || ($public && str_starts_with($data, $public . DIRECTORY_SEPARATOR))) {
    throw new RuntimeException('Initialize LIVE_DATA_DIR outside the public directory.');
}
$origins = array_values(array_filter(array_map('trim', explode(',', getenv('LIVE_ORIGINS') ?: 'http://127.0.0.1:8084'))));
return ['origins' => $origins, 'factory' => Arena\Site::roomRuntimeFactory($data, $origins)];
