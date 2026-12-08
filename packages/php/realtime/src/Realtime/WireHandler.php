<?php
namespace ZoltaGaska\Realtime;

interface WireHandler
{
    public function open(Peer $peer, string $origin): void;
    public function frame(Peer $peer, array $message): void;
    public function detach(Peer $peer): void;
    public function tick(): void;
}
