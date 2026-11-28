package system

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

// Updates is what the panel shows about pending package updates for the software it
// depends on, and about services still running a program that was replaced. It is
// read-only: nothing is installed, changed or restarted, and no text from the host is
// passed on beyond package names, versions and the kind of source.
type Updates struct {
	// Supported is false where there is no apt (a Mac in development, another distribution).
	Supported bool `json:"supported"`
	// ListsRefreshedAt is when apt last refreshed its package lists (Unix seconds, 0 when unknown).
	// The check is only as current as this.
	ListsRefreshedAt int64 `json:"lists_refreshed_at"`
	// Packages are the pending upgrades of the packages in the allow-list.
	Packages []PendingPackage `json:"packages"`
	// Restarts are services whose running program was replaced by an update.
	Restarts []RestartNeeded `json:"restarts"`
	// Error is a short reason when the packages could not be listed.
	Error string `json:"error,omitempty"`
}

// PendingPackage is one package with an upgrade waiting.
type PendingPackage struct {
	Name      string `json:"name"`
	Installed string `json:"installed"`
	Candidate string `json:"candidate"`
	// Component is the software it belongs to: nginx, php or docker.
	Component string `json:"component"`
	// Kind says where the upgrade comes from: security (the distribution's security archive),
	// vendor (another repository, such as Docker's, whose upgrades are not labelled) or update
	// (the distribution's ordinary updates).
	Kind string `json:"kind"`
}

// RestartNeeded is a service that still runs a program that has since been replaced on disk.
type RestartNeeded struct {
	// Service is the systemd unit to restart: nginx, php8.4-fpm, docker or containerd.
	Service string `json:"service"`
}

const (
	KindSecurity = "security"
	KindVendor   = "vendor"
	KindUpdate   = "update"

	// maxPending keeps a server that is months behind from producing a huge answer.
	maxPending = 60
)

// UpdateReader finds pending updates and services that need a restart. The paths and the
// command runner are fields so tests can use fixtures instead of the real host.
type UpdateReader struct {
	ProcDir string
	// ListStamps are looked at in order for the time apt last refreshed its lists.
	ListStamps []string
	Run        Runner
}

// NewUpdateReader reads the real host.
func NewUpdateReader() *UpdateReader {
	return &UpdateReader{
		ProcDir:    "/proc",
		ListStamps: []string{"/var/lib/apt/periodic/update-success-stamp", "/var/lib/apt/lists"},
		Run: func(ctx context.Context, name string, args ...string) ([]byte, error) {
			return exec.CommandContext(ctx, name, args...).Output()
		},
	}
}

// Updates collects the answer. A problem with apt is reported in Error, never as a failure
// of the request: the page shows it instead of an error.
func (r *UpdateReader) Updates(ctx context.Context) Updates {
	ctx, cancel := context.WithTimeout(ctx, 45*time.Second)
	defer cancel()

	out := Updates{Packages: []PendingPackage{}, Restarts: r.restarts()}
	out.ListsRefreshedAt = r.listsRefreshed()

	if r.Run == nil {
		return out
	}

	// A simulation (-s) never changes anything. dist-upgrade shows upgrades that need a new
	// dependency too, which a plain upgrade would hold back. NoLocking keeps it from failing,
	// or waiting, while apt is busy with a real upgrade. LC_ALL=C fixes the wording we parse.
	b, err := r.Run(ctx, "env", "LC_ALL=C", "apt-get", "-s", "-q", "-o", "Debug::NoLocking=true", "dist-upgrade")
	if err != nil {
		var exit *exec.ExitError
		switch {
		case errors.Is(err, exec.ErrNotFound):
			return out // no apt: nothing to say about packages
		case errors.As(err, &exit):
			out.Supported = true
			out.Error = "apt could not list the updates (is another upgrade running?)"
		default:
			out.Supported = true
			out.Error = "apt could not be run"
		}

		return out
	}

	out.Supported = true
	out.Packages = ParseSimulation(b)

	return out
}

var instRe = regexp.MustCompile(`^Inst (\S+) \[([^\]]+)\] \((\S+) ([^)]*)\)`)
var archTail = regexp.MustCompile(`\s*\[[^\]]*\]\s*$`)

// ParseSimulation reads the output of `apt-get -s dist-upgrade` and returns the pending
// upgrades of the packages we care about, security ones first. Lines for new installs and
// removals are ignored: only upgrades of what is already installed matter here.
func ParseSimulation(b []byte) []PendingPackage {
	var found []PendingPackage

	sc := bufio.NewScanner(bytes.NewReader(b))
	sc.Buffer(make([]byte, 0, 64*1024), 1024*1024)
	for sc.Scan() {
		m := instRe.FindStringSubmatch(sc.Text())
		if m == nil {
			continue
		}
		component := componentOf(m[1])
		if component == "" {
			continue
		}
		found = append(found, PendingPackage{
			Name:      m[1],
			Installed: m[2],
			Candidate: m[3],
			Component: component,
			Kind:      kindOf(archTail.ReplaceAllString(m[4], "")),
		})
	}

	rank := map[string]int{KindSecurity: 0, KindVendor: 1, KindUpdate: 2}
	sort.SliceStable(found, func(i, j int) bool {
		if rank[found[i].Kind] != rank[found[j].Kind] {
			return rank[found[i].Kind] < rank[found[j].Kind]
		}

		return found[i].Name < found[j].Name
	})
	if len(found) > maxPending {
		found = found[:maxPending]
	}
	if found == nil {
		found = []PendingPackage{}
	}

	return found
}

var (
	nginxRe  = regexp.MustCompile(`^(nginx(-[a-z0-9.+-]+)?|libnginx-mod-[a-z0-9.+-]+)$`)
	phpRe    = regexp.MustCompile(`^php([0-9]+\.[0-9]+)?(-[a-z0-9.+-]+)?$`)
	dockerRe = regexp.MustCompile(`^(docker-ce|docker-ce-cli|docker-ce-rootless-extras|docker\.io|containerd|containerd\.io|runc)$`)
)

// componentOf is the allow-list: only these packages are looked at, so the panel never reports
// (or is asked about) the rest of the system.
func componentOf(pkg string) string {
	switch {
	case nginxRe.MatchString(pkg):
		return "nginx"
	case phpRe.MatchString(pkg):
		return "php"
	case dockerRe.MatchString(pkg):
		return "docker"
	}

	return ""
}

// kindOf classifies where a candidate version comes from by the origins apt lists for it
// (`Debian-Security:13/stable-security`, `Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security`).
func kindOf(origins string) string {
	distribution := true
	listed := false
	for _, origin := range strings.Split(origins, ",") {
		origin = strings.TrimSpace(origin)
		if origin == "" {
			continue
		}
		listed = true
		if strings.Contains(strings.ToLower(origin), "security") {
			return KindSecurity
		}
		if !strings.HasPrefix(origin, "Debian:") && !strings.HasPrefix(origin, "Ubuntu:") {
			distribution = false
		}
	}
	if listed && !distribution {
		return KindVendor
	}

	return KindUpdate
}

// serviceOf maps the name a process reports (`comm`) to the unit to restart. php-fpm
// reports its version (php-fpm8.4).
var fpmComm = regexp.MustCompile(`^php-fpm([0-9]+\.[0-9]+)$`)

func serviceOf(comm string) string {
	switch comm {
	case "nginx":
		return "nginx"
	case "dockerd":
		return "docker"
	case "containerd":
		return "containerd"
	}
	if m := fpmComm.FindStringSubmatch(comm); m != nil {
		return "php" + m[1] + "-fpm"
	}

	return ""
}

// restarts finds services whose program on disk was replaced while they kept running: the
// kernel shows the old file as "<path> (deleted)". A reload does not fix that; a restart does.
func (r *UpdateReader) restarts() []RestartNeeded {
	out := []RestartNeeded{}
	entries, err := os.ReadDir(r.ProcDir)
	if err != nil {
		return out
	}

	seen := map[string]bool{}
	for _, e := range entries {
		if _, err := strconv.Atoi(e.Name()); err != nil {
			continue
		}
		comm := strings.TrimSpace(readFile(filepath.Join(r.ProcDir, e.Name(), "comm")))
		service := serviceOf(comm)
		if service == "" || seen[service] {
			continue
		}
		exe, err := os.Readlink(filepath.Join(r.ProcDir, e.Name(), "exe"))
		if err != nil || !strings.HasSuffix(exe, " (deleted)") {
			continue
		}
		seen[service] = true
		out = append(out, RestartNeeded{Service: service})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Service < out[j].Service })

	return out
}

func (r *UpdateReader) listsRefreshed() int64 {
	for _, path := range r.ListStamps {
		if st, err := os.Stat(path); err == nil {
			return st.ModTime().Unix()
		}
	}

	return 0
}
