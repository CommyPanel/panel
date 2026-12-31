<?php

namespace App\Http\Controllers;

use App\Audit\AuditLogger;
use App\Dns\Cloudflare;
use App\Host\Exceptions\HostOperationFailed;
use App\Tls\PanelAccess;
use App\Tls\PanelRouting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Server > nginx: who may reach the panel on its own domain. */
class PanelAccessController extends Controller
{
    public function __construct(private readonly PanelAccess $access, private readonly PanelRouting $routing) {}

    public function login(Request $request, AuditLogger $audit): Response
    {
        $enabled = $request->boolean('enabled');
        $data = $request->validate($enabled ? [
            'username' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,32}$/D'],
            'password' => [$this->access->username() === null ? 'required' : 'nullable', 'string', 'min:12', 'max:128', 'confirmed'],
        ] : [], [
            'username.regex' => __('Use up to 32 letters, digits, dots, dashes and underscores.'),
        ]);

        $error = $this->apply(fn () => $enabled
            ? $this->access->setLogin($data['username'], $data['password'] ?? null)
            : $this->access->removeLogin());

        if ($error !== null) {
            return back()->withErrors(['access' => $error]);
        }

        $audit->record('panel.login_protection_changed', metadata: ['enabled' => $enabled, 'username' => $enabled ? $data['username'] : null]);

        return $this->done($enabled
            ? __('The panel\'s domain now asks for this user name and password.')
            : __('The panel\'s domain no longer asks for a user name and password.'));
    }

    public function addresses(Request $request, AuditLogger $audit): Response
    {
        $text = (string) ($request->validate(['addresses' => ['nullable', 'string', 'max:5000']])['addresses'] ?? '');
        $addresses = [];

        foreach (preg_split('/[\s,]+/', $text, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            $addresses[] = PanelAccess::normalize($entry)
                ?? throw ValidationException::withMessages(['addresses' => __(':entry is not an IP address or network.', ['entry' => $entry])]);
        }

        $addresses = array_values(array_unique($addresses));

        if (count($addresses) > PanelAccess::MAX_ADDRESSES) {
            throw ValidationException::withMessages(['addresses' => __('At most :max addresses.', ['max' => PanelAccess::MAX_ADDRESSES])]);
        }

        // One of Cloudflare's servers stands for everyone who comes through it, and changes between visits.
        // Its whole ranges are fine: they say "only through Cloudflare".
        foreach ($addresses as $address) {
            if (! str_contains($address, '/') && Cloudflare::owns($address)) {
                throw ValidationException::withMessages(['addresses' => __(':address belongs to Cloudflare, not to a visitor. Allowing it would let in others who come through Cloudflare, and the address you come from can change at any time.', ['address' => $address])]);
            }
        }

        // Whoever saves this must still be allowed afterwards.
        if (! PanelAccess::allows($addresses, (string) $request->ip())) {
            if (Cloudflare::owns((string) $request->ip())) {
                throw ValidationException::withMessages(['addresses' => __('You reach the panel through Cloudflare, so this list would check Cloudflare\'s addresses instead of yours and lock you out. Switch the panel\'s DNS record to "DNS only" (grey cloud) first.')]);
            }

            throw ValidationException::withMessages(['addresses' => __('Your own address, :address, is not on the list, so you would be locked out. Add it first.', ['address' => (string) $request->ip()])]);
        }

        $before = $this->access->addresses();
        $error = $this->apply(fn () => $this->access->setAddresses($addresses));

        if ($error !== null) {
            return back()->withErrors(['access' => $error]);
        }

        $audit->record('panel.address_limit_changed', metadata: ['before' => $before, 'after' => $addresses]);

        return $this->done($addresses === []
            ? __('The panel\'s domain can be reached from any address.')
            : __('The panel\'s domain can now be reached from the listed addresses only.'));
    }

    /**
     * Store a change and give it to nginx; when nginx does not take it, the old
     * settings stay. Returns the reason in that case.
     */
    private function apply(Closure $change): ?string
    {
        $before = $this->access->snapshot();
        $change();

        try {
            $this->routing->sync();
        } catch (HostOperationFailed $e) {
            $this->access->restore($before);

            return $e->getMessage();
        }

        return null;
    }

    /** A full page load, so the browser asks for a new login right away. */
    private function done(string $status): Response
    {
        session()->flash('status', $status);

        return Inertia::location(route('server.nginx'));
    }
}
