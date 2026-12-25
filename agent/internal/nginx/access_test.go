package nginx

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

var testHash = "$6$abcdefgh$" + strings.Repeat("a", 86)

func panelSite(access *Access) Site {
	return Site{Name: "panel", Domains: []string{"panel.example.com"}, UpstreamPort: 8081, Certificate: "panel", Access: access}
}

func TestAccessIsForThePanelSiteOnly(t *testing.T) {
	s := panelSite(&Access{Allow: []string{"203.0.113.7"}})
	s.Name = "shop"
	if err := s.Validate(); err == nil {
		t.Fatal("an app site accepted access limits")
	}
}

func TestAccessRefusesBadInput(t *testing.T) {
	bad := []Access{
		{Allow: []string{"all"}},
		{Allow: []string{"203.0.113.7; }"}},
		{Allow: []string{"0.0.0.0/0"}},
		{Allow: []string{"::/0"}},
		{Allow: []string{"fe80::1%eth0"}},
		{Allow: []string{"example.com"}},
		{Allow: make([]string, maxAllowed+1)},
		{Auth: &BasicAuth{User: "a:b", Hash: testHash}},
		{Auth: &BasicAuth{User: "admin", Hash: "plain"}},
		{Auth: &BasicAuth{User: "admin", Hash: testHash + "\nroot:x"}},
	}
	for _, a := range bad {
		if err := panelSite(&a).Validate(); err == nil {
			t.Errorf("accepted %+v", a)
		}
	}
}

func TestPanelSiteWithAccess(t *testing.T) {
	m := NewManager(Config{SitesDir: "/sites", DataDir: "/data", StateDir: "/state", DryRun: true, ToolsSocket: "/t.sock", ToolsPort: 2053, TerminalSocket: "/term.sock"}, nil)
	conf, err := m.Render(panelSite(&Access{Allow: []string{"203.0.113.9/24", "2001:DB8::1"}, Auth: &BasicAuth{User: "admin", Hash: testHash}}))
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		"allow 203.0.113.0/24;", "allow 2001:db8::1;", "deny all;",
		"auth_basic_user_file /sites/panel.htpasswd;", "location ^~ /webhooks/", "location ^~ /api/",
		"proxy_set_header Authorization $cp_panel_authorization;",
	} {
		if !strings.Contains(conf, want) {
			t.Errorf("missing %q in:\n%s", want, conf)
		}
	}
	if strings.Contains(conf, testHash) {
		t.Error("the hash is in the site config")
	}
	// The tools' port on the panel's domain is limited to the same addresses.
	if strings.Count(conf, "deny all;") != 2 {
		t.Error("the tools server is not limited")
	}

	plain, err := m.Render(panelSite(nil))
	if err != nil {
		t.Fatal(err)
	}
	for _, unwanted := range []string{"deny all", "auth_basic", "/webhooks/", "Authorization"} {
		if strings.Contains(plain, unwanted) {
			t.Errorf("unexpected %q without access limits", unwanted)
		}
	}
}

func TestPasswordFileFollowsTheSite(t *testing.T) {
	dir := t.TempDir()
	m := NewManager(Config{SitesDir: dir, DataDir: dir, StateDir: dir, DryRun: true}, nil)
	ctx := context.Background()
	file := filepath.Join(dir, "panel.htpasswd")

	if err := m.Apply(ctx, panelSite(&Access{Auth: &BasicAuth{User: "admin", Hash: testHash}})); err != nil {
		t.Fatal(err)
	}
	raw, err := os.ReadFile(file)
	if err != nil || string(raw) != "admin:"+testHash+"\n" {
		t.Fatalf("password file = %q, %v", raw, err)
	}
	if info, _ := os.Stat(file); info.Mode().Perm() != 0o640 {
		t.Errorf("mode = %v", info.Mode())
	}
	if err := m.Apply(ctx, panelSite(nil)); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(file); !os.IsNotExist(err) {
		t.Error("the password file was left behind")
	}
}

type versionRunner struct {
	version string
	reject  func() error
}

func (r versionRunner) Run(_ context.Context, name string, args ...string) ([]byte, error) {
	if len(args) == 1 && args[0] == "-v" {
		return []byte("nginx version: nginx/" + r.version), nil
	}
	if len(args) == 1 && args[0] == "-t" {
		return nil, r.reject()
	}
	return nil, nil
}

func TestDefaultSiteRefusesUnknownHTTPSNames(t *testing.T) {
	for _, tc := range []struct {
		name, version string
		tests         int
		want          bool
	}{
		{"supported", "1.24.0", 0, true},
		{"too old", "1.18.0", 0, false},
		{"another default server on 443", "1.26.0", 1, false},
	} {
		dir := t.TempDir()
		failures := tc.tests
		m := NewManager(Config{SitesDir: dir, DataDir: dir, StateDir: dir}, versionRunner{tc.version, func() error {
			if failures > 0 {
				failures--
				return errors.New("duplicate default server")
			}
			return nil
		}})
		if err := m.EnsureDefaultSite(context.Background()); err != nil {
			t.Fatal(tc.name, err)
		}
		raw, _ := os.ReadFile(filepath.Join(dir, "00-commypanel-default.conf"))
		if got := strings.Contains(string(raw), "ssl_reject_handshake on;"); got != tc.want {
			t.Errorf("%s: rejects = %v, want %v", tc.name, got, tc.want)
		}
		if !strings.Contains(string(raw), "listen 80 default_server;") {
			t.Errorf("%s: lost the port-80 site", tc.name)
		}
	}
}
