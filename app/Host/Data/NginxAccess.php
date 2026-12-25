<?php

namespace App\Host\Data;

/**
 * Who may reach the panel on its own domain: a list of addresses, a login nginx
 * asks for, or both. The agent accepts it for the panel's site only.
 */
final readonly class NginxAccess
{
    /**
     * @param  list<string>  $allow  addresses and networks; empty allows everyone
     * @param  string|null  $hash  SHA-512 crypt of the password
     */
    public function __construct(
        public array $allow = [],
        public ?string $user = null,
        #[\SensitiveParameter] public ?string $hash = null,
    ) {}
}
