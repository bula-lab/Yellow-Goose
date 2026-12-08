<?php
return static function (PDO $db): void {
    $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $options = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $db->exec("CREATE TABLE IF NOT EXISTS yg_game_rooms (
        room_id CHAR(32) PRIMARY KEY, match_id CHAR(32) NOT NULL UNIQUE, owner_id VARCHAR(128) NOT NULL,
        capacity INTEGER NOT NULL, epoch BIGINT NOT NULL DEFAULT 0, lease_owner CHAR(32), lease_until BIGINT NOT NULL DEFAULT 0,
        status VARCHAR(16) NOT NULL, checkpoint $text
    )$options");
    $db->exec("CREATE TABLE IF NOT EXISTS yg_game_members (
        room_id CHAR(32) NOT NULL, actor_id VARCHAR(128) NOT NULL, active INTEGER NOT NULL,
        PRIMARY KEY(room_id,actor_id), FOREIGN KEY(room_id) REFERENCES yg_game_rooms(room_id)
    )$options");
    $db->exec("CREATE TABLE IF NOT EXISTS yg_game_results (
        match_id CHAR(32) PRIMARY KEY, room_id CHAR(32) NOT NULL UNIQUE, epoch BIGINT NOT NULL, result $text NOT NULL,
        FOREIGN KEY(room_id) REFERENCES yg_game_rooms(room_id)
    )$options");
};
