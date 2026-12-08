<?php
return static function (PDO $db): void {
    $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $index = $mysql ? ', INDEX yg_rt_expiry(expires_at)' : '';
    $options = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    $db->exec("CREATE TABLE IF NOT EXISTS yg_realtime_tickets (
        digest CHAR(64) PRIMARY KEY, actor_id VARCHAR(128) NOT NULL, room_id CHAR(32) NOT NULL,
        origin VARCHAR(255) NOT NULL, expires_at BIGINT NOT NULL $index
    )$options");
    if (!$mysql) $db->exec('CREATE INDEX IF NOT EXISTS yg_rt_expiry ON yg_realtime_tickets(expires_at)');
};
