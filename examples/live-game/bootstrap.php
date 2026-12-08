<?php
$local = __DIR__ . '/vendor/autoload.php';
$autoload = require (is_file($local) ? $local : dirname(__DIR__, 2) . '/vendor/autoload.php');
$autoload->addPsr4('Arena\\', __DIR__ . '/src/Arena');
$data = getenv('LIVE_DATA_DIR') ?: __DIR__ . '/var';
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'migrate' && !is_dir($data) && !mkdir($data, 0700, true) && !is_dir($data)) {
    throw new RuntimeException('Cannot initialize arena data directory.');
}
return new Arena\Site(__DIR__, $data, array_values(array_filter(array_map('trim', explode(',', getenv('LIVE_ORIGINS') ?: 'http://127.0.0.1:8084')))),
    getenv('LIVE_WS_URL') ?: 'ws://127.0.0.1:8091/ws');
