<?php
try {
    $command = $argv[1] ?? 'help';
    if ($command === 'serve:ws') {
        $runtime = require __DIR__ . '/runtime.php';
        $port = filter_var(getenv('LIVE_WS_PORT') ?: '8091', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) throw new InvalidArgumentException('Invalid LIVE_WS_PORT.');
        (new ZoltaGaska\Realtime\OpenSwoole\WebSocketHost(getenv('LIVE_WS_HOST') ?: '127.0.0.1', $port,
            $runtime['origins'], $runtime['factory']))->run();
        exit(0);
    }
    $site = require __DIR__ . '/bootstrap.php';
    if ($command === 'migrate') {
        foreach ($site->migrate() as $name) echo $name . PHP_EOL;
    } elseif ($command === 'seed') {
        $site->seed(getenv('LIVE_PLAYER_PASSWORD') ?: '');
        echo "Demo arena accounts initialized.\n";
    } elseif ($command === 'help') {
        echo "migrate\nseed\nserve:ws\n";
    } else throw new InvalidArgumentException('Unknown command.');
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
