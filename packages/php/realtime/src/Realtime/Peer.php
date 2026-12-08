<?php
namespace ZoltaGaska\Realtime;

interface Peer
{
    public function send(array $message): void;
    public function close(int $code, string $reason): void;
}
