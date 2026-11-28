<?php

namespace App\Host\Data;

/**
 * Which updates of nginx, PHP and Docker are waiting on the server, and which services still run
 * a program that an update replaced. Only looked at, never changed: the panel installs nothing.
 */
final readonly class SecurityUpdates
{
    /**
     * @param  bool  $supported  false where there is no apt (another distribution, a Mac in development)
     * @param  int|null  $listsRefreshedAt  when apt last refreshed its package lists; the answer is only as current as this
     * @param  list<array{name: string, installed: string, candidate: string, component: string, kind: string}>  $packages  kind is security, vendor or update
     * @param  list<string>  $restarts  systemd units to restart
     */
    public function __construct(
        public bool $supported = true,
        public ?int $listsRefreshedAt = null,
        public array $packages = [],
        public array $restarts = [],
        public ?string $error = null,
    ) {}
}
