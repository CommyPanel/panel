<?php

namespace App\Tls;

use App\Host\Data\NginxAccess;
use App\Models\Setting;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The limits on the panel's own domain: allowed addresses and the login nginx
 * asks for. The panel's address by IP is never limited, so it is the way back in,
 * as is `commypanel access:reset` on the server.
 */
class PanelAccess
{
    public const MAX_ADDRESSES = 50;

    private const ADDRESSES = 'panel.access_addresses';

    private const USER = 'panel.access_user';

    private const HASH = 'panel.access_hash';

    /**
     * @return list<string>
     */
    public function addresses(): array
    {
        $decoded = json_decode((string) Setting::read(self::ADDRESSES), true);

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }

    public function username(): ?string
    {
        return $this->hash() === null ? null : (Setting::read(self::USER) ?: null);
    }

    private function hash(): ?string
    {
        return Setting::read(self::HASH) ?: null;
    }

    /**
     * @param  list<string>  $addresses  each one valid for {@see normalize()}
     */
    public function setAddresses(array $addresses): void
    {
        Setting::write(self::ADDRESSES, $addresses === [] ? null : (string) json_encode($addresses));
    }

    /**
     * Switch the login on, or change it. Without a password the current one is kept.
     */
    public function setLogin(string $user, #[\SensitiveParameter] ?string $password): void
    {
        Setting::write(self::USER, $user);

        if ($password !== null && $password !== '') {
            // SHA-512 crypt: nginx checks it on every request, so it must be cheap to
            // verify, and every supported system's crypt() understands it.
            Setting::write(self::HASH, crypt($password, '$6$'.Str::random(16).'$'));
        }
    }

    public function removeLogin(): void
    {
        Setting::write(self::USER, null);
        Setting::write(self::HASH, null);
    }

    /**
     * What is stored, to put back when nginx refuses a change.
     *
     * @return array<string, string|null>
     */
    public function snapshot(): array
    {
        return [
            self::ADDRESSES => Setting::read(self::ADDRESSES),
            self::USER => Setting::read(self::USER),
            self::HASH => Setting::read(self::HASH),
        ];
    }

    /**
     * @param  array<string, string|null>  $snapshot
     */
    public function restore(array $snapshot): void
    {
        foreach ($snapshot as $key => $value) {
            Setting::write($key, $value);
        }
    }

    public function forNginx(): ?NginxAccess
    {
        $addresses = $this->addresses();
        $user = $this->username();

        return $addresses === [] && $user === null
            ? null
            : new NginxAccess($addresses, $user, $user === null ? null : $this->hash());
    }

    /**
     * One address or network in its usual form, or null when it is not one. A
     * network of everything (/0) is refused: it says nothing.
     */
    public static function normalize(string $entry): ?string
    {
        [$address, $bits] = array_pad(explode('/', trim($entry), 2), 2, null);

        $packed = filter_var($address, FILTER_VALIDATE_IP) ? inet_pton($address) : false;

        if ($packed === false) {
            return null;
        }

        $address = (string) inet_ntop($packed);

        if ($bits === null) {
            return $address;
        }

        $most = strlen($packed) * 8;

        return ctype_digit($bits) && (int) $bits >= 1 && (int) $bits <= $most ? $address.'/'.(int) $bits : null;
    }

    /**
     * @param  list<string>  $addresses
     */
    public static function allows(array $addresses, string $address): bool
    {
        return $addresses === [] || IpUtils::checkIp($address, $addresses);
    }
}
