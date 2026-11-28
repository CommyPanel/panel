<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * The installer warns about an nginx without the fix for nginx2root (CVE-2026-123007 and
 * CVE-2026-123633) and says which updates of nginx, PHP and Docker are waiting. Debian and Ubuntu
 * fix such flaws without changing the upstream version, so the check reads the package build for
 * the right distribution and the package changelog. The tests run the real shell functions, also
 * with the macOS bash 3.2 where there is one.
 */
beforeEach(function () {
    $this->dir = storage_path('framework/testing/nginxsec-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($this->dir.'/bin');

    File::put($this->dir.'/bin/dpkg-query', "#!/bin/sh\nawk -v p=\"\$3\" '\$1 == p { print \$2; found = 1 } END { exit !found }' \"\${FAKE_PACKAGES:-/dev/null}\"\n");
    File::put($this->dir.'/bin/dpkg', "#!/bin/sh\n[ \"\$1\" = --compare-versions ] && [ \"\$3\" = ge ] && [ \"\$(printf '%s\\n%s\\n' \"\$2\" \"\$4\" | sort -V | head -n 1)\" = \"\$4\" ]\n");
    chmod($this->dir.'/bin/dpkg-query', 0755);
    chmod($this->dir.'/bin/dpkg', 0755);

    $this->env = fn (array $packages = []): array => (function () use ($packages) {
        File::put($this->dir.'/packages', collect($packages)->map(fn ($version, $name) => "{$name} {$version}")->implode("\n"));

        return ['PATH' => $this->dir.'/bin:'.getenv('PATH'), 'FAKE_PACKAGES' => $this->dir.'/packages', 'OS_RELEASE_FILE' => $this->dir.'/os-release'];
    })();

    $this->distro = fn (string $id, string $version) => File::put($this->dir.'/os-release', "NAME=\"Test\"\nID={$id}\nVERSION_ID=\"{$version}\"\n");

    /** @return list<string> */
    $this->gaps = function (string $version, array $packages = [], ?string $changelog = null, ?string $key = null, string $bash = 'bash'): array {
        $result = Process::env(($this->env)($packages))->run([
            $bash, '-c', '. "$1"; nginx_security_gaps "$2" "$3" "$4" "$5"', 'nginx-security',
            base_path('installer/php-security.sh'),
            base_path('installer/nginx-security.conf'),
            $version,
            $changelog ?? $this->dir.'/no-such-changelog',
            $key ?? 'debian-13',
        ]);

        expect($result->successful())->toBeTrue($result->errorOutput());

        return array_values(array_filter(explode("\n", trim($result->output()))));
    };

    $this->both = ['CVE-2026-123007', 'CVE-2026-123633'];
});

afterEach(fn () => File::deleteDirectory($this->dir));

describe('nginx', function () {
    it('reports Debian 13\'s nginx before the fixed build, and not from it', function () {
        expect(($this->gaps)('1.26.3', ['nginx' => '1.26.3-3+deb13u10']))->toBe($this->both)
            ->and(($this->gaps)('1.26.3', ['nginx' => '1.26.3-3+deb13u11']))->toBe([])
            ->and(($this->gaps)('1.26.3', ['nginx' => '1.26.3-3+deb13u12']))->toBe([])
            ->and(($this->gaps)('1.26.3'))->toBe($this->both); // no package, no changelog: not known to be fixed
    });

    it('judges each distribution by its own build, never by another one\'s', function () {
        // 1.26.3-3+deb13u10 is "newer" than Ubuntu 24.04's fixed 1.24.0-2ubuntu7.20 as text, and still unfixed on Debian.
        expect(($this->gaps)('1.26.3', ['nginx' => '1.26.3-3+deb13u10'], null, 'debian-13'))->toBe($this->both)
            ->and(($this->gaps)('1.24.0', ['nginx' => '1.24.0-2ubuntu7.19'], null, 'ubuntu-24.04'))->toBe($this->both)
            ->and(($this->gaps)('1.24.0', ['nginx' => '1.24.0-2ubuntu7.20'], null, 'ubuntu-24.04'))->toBe([])
            ->and(($this->gaps)('1.28.3', ['nginx' => '1.28.3-2ubuntu1.12'], null, 'ubuntu-26.04'))->toBe($this->both)
            ->and(($this->gaps)('1.28.3', ['nginx' => '1.28.3-2ubuntu1.13'], null, 'ubuntu-26.04'))->toBe([])
            ->and(($this->gaps)('1.24.0', ['nginx' => '1.24.0-2ubuntu7.20'], null, 'debian-13'))->toBe($this->both);
    });

    it('accepts the upstream releases that have the fix, for their branch', function () {
        expect(($this->gaps)('1.30.7'))->toBe([])
            ->and(($this->gaps)('1.30.8'))->toBe([])
            ->and(($this->gaps)('1.31.9'))->toBe([])
            ->and(($this->gaps)('1.31.10'))->toBe([])
            ->and(($this->gaps)('1.30.6'))->toBe($this->both)
            ->and(($this->gaps)('1.31.8'))->toBe($this->both);
    });

    it('counts a backport named in the package changelog', function () {
        File::put($this->dir.'/changelog', "nginx (1.26.3-3+deb13u11) trixie-security; urgency=high\n\n  * Fix CVE-2026-123007 and CVE-2026-123633 (HTTP/2)\n");
        expect(($this->gaps)('1.26.3', [], $this->dir.'/changelog'))->toBe([]);

        File::put($this->dir.'/changelog', "  * Fix CVE-2026-123007\n");
        expect(($this->gaps)('1.26.3', [], $this->dir.'/changelog'))->toBe(['CVE-2026-123633']);

        File::put($this->dir.'/changelog.Debian.gz', gzencode("  * CVE-2026-123007\n  * CVE-2026-123633\n"));
        expect(($this->gaps)('1.26.3', [], $this->dir.'/changelog.Debian.gz'))->toBe([]);
    });

    it('is not fooled by an id that only looks similar', function () {
        File::put($this->dir.'/changelog', "CVE-2026-1230070 CVE-2025-123007 cve-2026-123633 XCVE-2026-123633\n");

        expect(($this->gaps)('1.26.3', [], $this->dir.'/changelog'))->toBe($this->both);
    });

    it('works with the bash 3.2 that macOS ships', function () {
        if (! is_executable('/bin/bash') || ! str_contains((string) shell_exec('/bin/bash --version 2>&1'), 'version 3.')) {
            $this->markTestSkipped('This machine has no bash 3.');
        }

        expect(($this->gaps)('1.26.3', ['nginx' => '1.26.3-3+deb13u10'], null, 'debian-13', '/bin/bash'))->toBe($this->both)
            ->and(($this->gaps)('1.26.3', ['nginx' => '1.26.3-3+deb13u11'], null, 'debian-13', '/bin/bash'))->toBe([]);
    });

    it('lists every flaw for the supported distributions and both upstream branches', function () {
        $lines = collect(file(base_path('installer/nginx-security.conf'), FILE_IGNORE_NEW_LINES))->filter(fn (string $line) => str_starts_with($line, 'CVE-'));

        expect($lines)->not->toBeEmpty();

        foreach ($lines as $line) {
            foreach (['1.30=', '1.31=', 'debian-13:nginx=', 'ubuntu-24.04:nginx=', 'ubuntu-26.04:nginx='] as $needle) {
                expect($line)->toContain($needle);
            }
        }
    });
});

describe('the distribution name', function () {
    it('is the id and the version', function (string $id, string $version, string $expected) {
        ($this->distro)($id, $version);
        $result = Process::env(($this->env)())->run(['bash', '-c', '. "$1"; host_os_key', 'x', base_path('installer/php-security.sh')]);

        expect(trim($result->output()))->toBe($expected);
    })->with([['debian', '13', 'debian-13'], ['ubuntu', '24.04', 'ubuntu-24.04'], ['ubuntu', '26.04', 'ubuntu-26.04']]);
});

describe('pending updates', function () {
    $simulation = <<<'APT'
        NOTE: This is only a simulation!
        Inst libssl3 [3.0.1] (3.0.2 Debian-Security:13/stable-security [amd64])
        Inst nginx [1.26.3-3+deb13u10] (1.26.3-3+deb13u11 Debian-Security:13/stable-security [amd64])
        Inst nginx-common [1.26.3-3+deb13u10] (1.26.3-3+deb13u11 Debian-Security:13/stable-security [all]) []
        Inst php8.4-fpm [8.4.26-1] (8.4.27-1 Debian:13.1/stable [amd64])
        Inst docker-ce [5:28.0.0-1~debian.13~trixie] (5:28.1.0-1~debian.13~trixie Docker:trixie/stable [amd64])
        Inst libnginx-mod-http-geoip [1.24.0-2ubuntu7.19] (1.24.0-2ubuntu7.20 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])
        Inst nginx-extras (1.26.3-3 Debian:13/stable [amd64])
        Remv nginx-old [1.0]
        APT;

    it('lists only upgrades of nginx, PHP and Docker, with where they come from', function () use ($simulation) {
        $result = Process::input($simulation)->run(['bash', '-c', '. "$1"; pending_host_updates', 'x', base_path('installer/php-security.sh')]);

        expect($result->successful())->toBeTrue($result->errorOutput())
            ->and(array_values(array_filter(explode("\n", trim($result->output())))))->toBe([
                'security nginx 1.26.3-3+deb13u10 1.26.3-3+deb13u11',
                'security nginx-common 1.26.3-3+deb13u10 1.26.3-3+deb13u11',
                'update php8.4-fpm 8.4.26-1 8.4.27-1',
                'vendor docker-ce 5:28.0.0-1~debian.13~trixie 5:28.1.0-1~debian.13~trixie',
                'security libnginx-mod-http-geoip 1.24.0-2ubuntu7.19 1.24.0-2ubuntu7.20',
            ]);
    });

    it('says nothing when nothing is waiting', function () {
        $result = Process::input("Reading package lists...\n0 upgraded, 0 newly installed.\n")->run(['bash', '-c', '. "$1"; pending_host_updates', 'x', base_path('installer/php-security.sh')]);

        expect($result->successful())->toBeTrue()->and(trim($result->output()))->toBe('');
    });

    it('works with the bash 3.2 that macOS ships', function () use ($simulation) {
        if (! is_executable('/bin/bash') || ! str_contains((string) shell_exec('/bin/bash --version 2>&1'), 'version 3.')) {
            $this->markTestSkipped('This machine has no bash 3.');
        }

        $result = Process::input($simulation)->run(['/bin/bash', '-c', '. "$1"; pending_host_updates', 'x', base_path('installer/php-security.sh')]);

        expect($result->successful())->toBeTrue()->and($result->output())->toContain('security nginx 1.26.3-3+deb13u10 1.26.3-3+deb13u11');
    });
});

describe('the installer', function () {
    /** Runs the installer's own function with the messaging helpers replaced by echoes. */
    beforeEach(fn () => $this->run = fn (string $function, array $env, string $prelude = '') => Process::env([...($this->env)($env['packages'] ?? []), ...($env['vars'] ?? [])])->run([
        'bash', '-c',
        'set -e; die() { echo "DIE: $*"; exit 1; }; warn() { echo "WARN: $*"; }; log() { echo "LOG: $*"; };'
        .' . "$1"; SYSTEM=1; RELEASE_DIR="$2"; '.$prelude
        .' eval "$(awk -v f="$3" \'$0 ~ "^" f "\\\\(\\\\) \\\\{" {p=1} p{print} p&&/^\\}/{exit}\' "$4")"; '.$function,
        'run', base_path('installer/php-security.sh'), base_path(), $function, base_path('installer/setup.sh'),
    ]));

    it('only warns about an nginx without the fix, on an install and an upgrade alike', function (string $upgrade) {
        File::put($this->dir.'/bin/nginx', "#!/bin/sh\necho 'nginx version: nginx/1.26.3' >&2\n");
        chmod($this->dir.'/bin/nginx', 0755);
        ($this->distro)('debian', '13');

        $result = ($this->run)('check_nginx_security', ['packages' => ['nginx' => '1.26.3-3+deb13u10'], 'vars' => ['NGINX_CHANGELOG' => $this->dir.'/none']], 'UPGRADE='.$upgrade.';');

        expect($result->successful())->toBeTrue($result->output())
            ->and($result->output())->toContain('WARN: nginx 1.26.3 has no fix for CVE-2026-123007 CVE-2026-123633')
            ->and($result->output())->toContain('does not update packages for you')
            ->not->toContain('DIE');
    })->with(['a fresh install' => '0', 'an upgrade' => '1']);

    it('says so when nginx has the fix', function () {
        File::put($this->dir.'/bin/nginx', "#!/bin/sh\necho 'nginx version: nginx/1.26.3' >&2\n");
        chmod($this->dir.'/bin/nginx', 0755);
        ($this->distro)('debian', '13');

        $result = ($this->run)('check_nginx_security', ['packages' => ['nginx' => '1.26.3-3+deb13u11'], 'vars' => ['NGINX_CHANGELOG' => $this->dir.'/none']]);

        expect($result->output())->toContain('LOG: nginx 1.26.3 has the security fixes this release checks for.')->not->toContain('WARN');
    });

    it('lists the pending updates at the end, and never fails', function () {
        File::put($this->dir.'/bin/apt-get', "#!/bin/sh\ncat <<'EOT'\nInst nginx [1.26.3-3+deb13u10] (1.26.3-3+deb13u11 Debian-Security:13/stable-security [amd64])\nInst php8.4-fpm [8.4.26-1] (8.4.27-1 Debian:13.1/stable [amd64])\nInst docker-ce [1] (2 Docker:trixie/stable [amd64])\nEOT\n");
        chmod($this->dir.'/bin/apt-get', 0755);

        $result = ($this->run)('report_pending_updates', [], '. "$2/installer/php-security.sh";');

        expect($result->successful())->toBeTrue($result->output())
            ->and($result->output())->toContain('WARN: Updates are waiting for: nginx docker-ce.')
            ->and($result->output())->toContain('CommyPanel never does it for you')
            ->not->toContain('php8.4-fpm'); // an ordinary update is shown in the panel, not in the install output

        File::put($this->dir.'/bin/apt-get', "#!/bin/sh\necho 'Reading package lists...'\n");
        $quiet = ($this->run)('report_pending_updates', []);
        expect($quiet->output())->toContain('LOG: No security updates are waiting for nginx, PHP or Docker.');
    });

    it('is wired into the installer after the PHP check and at the end of a run, and installs nothing', function () {
        $setup = (string) file_get_contents(base_path('installer/setup.sh'));

        expect($setup)->toMatch('/prune_releases\s+report_pending_updates \|\| true/');

        foreach (['check_nginx_security', 'report_pending_updates'] as $function) {
            expect(preg_match('/^'.$function.'\\(\\) \\{.*?^\\}/ms', $setup, $m))->toBe(1);

            // Advice may mention commands inside warn and log messages; everything else may only look.
            foreach (explode("\n", $m[0]) as $line) {
                if (preg_match('/^\\s*(warn|log|#)/', $line) || str_contains($line, 'command -v')) {
                    continue;
                }

                if (str_contains($line, 'apt-get')) {
                    expect($line)->toContain('apt-get -s ');
                }

                expect($line)->not->toContain('systemctl');
            }
        }
    });
});
