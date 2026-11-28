package system

import (
	"context"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

const simulation = `NOTE: This is only a simulation!
Inst libssl3 [3.0.1] (3.0.2 Debian-Security:13/stable-security [amd64])
Inst nginx [1.26.3-3+deb13u10] (1.26.3-3+deb13u11 Debian-Security:13/stable-security [amd64])
Inst nginx-common [1.26.3-3+deb13u10] (1.26.3-3+deb13u11 Debian-Security:13/stable-security [all]) []
Inst php8.4-fpm [8.4.26-1] (8.4.27-1 Debian:13.1/stable [amd64])
Inst docker-ce [5:28.0.0-1~debian.13~trixie] (5:28.1.0-1~debian.13~trixie Docker:trixie/stable [amd64])
Inst containerd.io [1.7.1] (1.7.2 Docker:trixie/stable [amd64])
Inst nginx-extras (1.26.3-3 Debian:13/stable [amd64])
Inst libnginx-mod-http-geoip [1.24.0-2ubuntu7.19] (1.24.0-2ubuntu7.20 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])
Remv nginx-old [1.0]
Conf nginx (1.26.3-3+deb13u11 Debian-Security:13/stable-security [amd64])
`

func TestParseSimulationKeepsOnlyUpgradesOfTheAllowList(t *testing.T) {
	got := ParseSimulation([]byte(simulation))

	names := make([]string, 0, len(got))
	for _, p := range got {
		names = append(names, p.Name+":"+p.Kind)
	}
	want := "libnginx-mod-http-geoip:security nginx:security nginx-common:security containerd.io:vendor docker-ce:vendor php8.4-fpm:update"
	if strings.Join(names, " ") != want {
		t.Fatalf("got  %s\nwant %s", strings.Join(names, " "), want)
	}

	for _, p := range got {
		if p.Name == "nginx" && (p.Installed != "1.26.3-3+deb13u10" || p.Candidate != "1.26.3-3+deb13u11" || p.Component != "nginx") {
			t.Errorf("nginx = %+v", p)
		}
		if p.Name == "libssl3" || p.Name == "nginx-extras" || p.Name == "nginx-old" {
			t.Errorf("%s must not be reported", p.Name)
		}
	}
}

func TestParseSimulationOfNothingIsAnEmptyList(t *testing.T) {
	got := ParseSimulation([]byte("Reading package lists...\n0 upgraded, 0 newly installed.\n"))
	if got == nil || len(got) != 0 {
		t.Errorf("got %#v, want an empty, non-nil list (it becomes [] in JSON)", got)
	}
}

func TestParseSimulationIsLimited(t *testing.T) {
	var b strings.Builder
	for i := 0; i < 200; i++ {
		b.WriteString("Inst php8.4-mod" + strings.Repeat("a", 0) + " [1] (2 Debian:13/stable [amd64])\n")
	}
	// The package name above is a single allowed name repeated: the limit is what is tested.
	if got := ParseSimulation([]byte(b.String())); len(got) != maxPending {
		t.Errorf("len = %d, want %d", len(got), maxPending)
	}
}

func TestComponentOfIsAStrictAllowList(t *testing.T) {
	for name, want := range map[string]string{
		"nginx": "nginx", "nginx-common": "nginx", "libnginx-mod-stream": "nginx",
		"php8.4-fpm": "php", "php-common": "php", "php8.4": "php",
		"docker-ce": "docker", "docker.io": "docker", "containerd.io": "docker", "runc": "docker",
		"openssl": "", "libssl3": "", "nginxfoo": "", "phpmyadmin": "", "docker-compose": "", "bash": "",
	} {
		if got := componentOf(name); got != want {
			t.Errorf("componentOf(%q) = %q, want %q", name, got, want)
		}
	}
}

func TestKindOf(t *testing.T) {
	for origins, want := range map[string]string{
		"Debian-Security:13/stable-security":                      KindSecurity,
		"Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security": KindSecurity,
		"Debian:13.1/stable":                                      KindUpdate,
		"Ubuntu:24.04/noble-updates":                              KindUpdate,
		"Docker:trixie/stable":                                    KindVendor,
		"nginx:trixie/nginx":                                      KindVendor,
		"":                                                        KindUpdate,
	} {
		if got := kindOf(origins); got != want {
			t.Errorf("kindOf(%q) = %q, want %q", origins, got, want)
		}
	}
}

func updateFixture(t *testing.T, run Runner) (*UpdateReader, string) {
	t.Helper()
	dir := t.TempDir()
	proc := filepath.Join(dir, "proc")
	process := func(pid, comm, exe string) {
		if err := os.MkdirAll(filepath.Join(proc, pid), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(proc, pid, "comm"), []byte(comm+"\n"), 0o644); err != nil {
			t.Fatal(err)
		}
		if err := os.Symlink(exe, filepath.Join(proc, pid, "exe")); err != nil {
			t.Fatal(err)
		}
	}
	process("100", "nginx", "/usr/sbin/nginx (deleted)")
	process("101", "nginx", "/usr/sbin/nginx (deleted)") // a worker: reported once
	process("200", "php-fpm8.4", "/usr/sbin/php-fpm8.4") // current
	process("300", "dockerd", "/usr/bin/dockerd (deleted)")
	process("400", "bash", "/usr/bin/bash (deleted)") // not one of ours
	if err := os.MkdirAll(filepath.Join(proc, "self"), 0o755); err != nil {
		t.Fatal(err)
	}

	stamp := filepath.Join(dir, "stamp")
	if err := os.WriteFile(stamp, nil, 0o644); err != nil {
		t.Fatal(err)
	}
	when := time.Date(2026, 11, 27, 6, 0, 0, 0, time.UTC)
	if err := os.Chtimes(stamp, when, when); err != nil {
		t.Fatal(err)
	}

	return &UpdateReader{ProcDir: proc, ListStamps: []string{filepath.Join(dir, "missing"), stamp}, Run: run}, dir
}

func TestUpdatesReportsPackagesRestartsAndFreshness(t *testing.T) {
	var asked []string
	r, _ := updateFixture(t, func(_ context.Context, name string, args ...string) ([]byte, error) {
		asked = append([]string{name}, args...)

		return []byte(simulation), nil
	})

	got := r.Updates(context.Background())

	// Only a simulation, with no locking, in a fixed language, and no shell.
	if strings.Join(asked, " ") != "env LC_ALL=C apt-get -s -q -o Debug::NoLocking=true dist-upgrade" {
		t.Errorf("ran %q", strings.Join(asked, " "))
	}
	if !got.Supported || got.Error != "" || len(got.Packages) != 6 {
		t.Errorf("got %+v", got)
	}
	if got.ListsRefreshedAt != time.Date(2026, 11, 27, 6, 0, 0, 0, time.UTC).Unix() {
		t.Errorf("lists refreshed at %d", got.ListsRefreshedAt)
	}
	if len(got.Restarts) != 2 || got.Restarts[0].Service != "docker" || got.Restarts[1].Service != "nginx" {
		t.Errorf("restarts = %+v", got.Restarts)
	}
}

func TestUpdatesWithoutAptIsNotSupportedButStillFindsRestarts(t *testing.T) {
	r, _ := updateFixture(t, func(context.Context, string, ...string) ([]byte, error) {
		return nil, &exec.Error{Name: "env", Err: exec.ErrNotFound}
	})

	got := r.Updates(context.Background())
	if got.Supported || got.Error != "" || len(got.Packages) != 0 || len(got.Restarts) != 2 {
		t.Errorf("got %+v", got)
	}
}

func TestUpdatesWhenAptFailsSaysSoWithoutRawOutput(t *testing.T) {
	r, _ := updateFixture(t, func(context.Context, string, ...string) ([]byte, error) {
		return nil, &exec.ExitError{Stderr: []byte("E: secret detail from the host")}
	})

	got := r.Updates(context.Background())
	if !got.Supported || got.Error == "" || strings.Contains(got.Error, "secret") {
		t.Errorf("got %+v", got)
	}

	r.Run = func(context.Context, string, ...string) ([]byte, error) { return nil, errors.New("boom") }
	if got := r.Updates(context.Background()); got.Error == "" || strings.Contains(got.Error, "boom") {
		t.Errorf("got %+v", got)
	}
}
