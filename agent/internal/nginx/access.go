package nginx

import (
	"errors"
	"fmt"
	"io/fs"
	"net/netip"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"

	"commypanel/agent/internal/validate"
)

// Access limits who reaches the panel on its own domain: a list of addresses, a user name
// and password asked for by nginx, or both. Only the panel's own site takes it. The
// panel's address by IP (its own port) is not affected, so it stays the way back in.
type Access struct {
	Allow []string   `json:"allow,omitempty"`
	Auth  *BasicAuth `json:"auth,omitempty"`
}

// BasicAuth is the one login nginx asks for. Only the hash ever reaches the agent.
type BasicAuth struct {
	User string `json:"user"`
	Hash string `json:"hash"`
}

const maxAllowed = 50

var (
	authUserRe = regexp.MustCompile(`^[A-Za-z0-9._-]{1,32}$`)
	// SHA-512 crypt, which every supported system's crypt() understands.
	authHashRe = regexp.MustCompile(`^\$6\$[./A-Za-z0-9]{8,16}\$[./A-Za-z0-9]{86}$`)
)

func (a Access) validate() error {
	if len(a.Allow) > maxAllowed {
		return &validate.InputError{Msg: "too many allowed addresses"}
	}
	for _, entry := range a.Allow {
		if _, err := allowEntry(entry); err != nil {
			return err
		}
	}
	if a.Auth != nil {
		if !authUserRe.MatchString(a.Auth.User) {
			return &validate.InputError{Msg: "invalid user name"}
		}
		if !authHashRe.MatchString(a.Auth.Hash) {
			return &validate.InputError{Msg: "invalid password hash"}
		}
	}
	return nil
}

// allowEntry parses one address or network and returns it as nginx takes it, rebuilt from
// the parsed value so that nothing typed reaches the config.
func allowEntry(entry string) (string, error) {
	invalid := &validate.InputError{Msg: fmt.Sprintf("invalid address or network %q", entry)}
	if strings.Contains(entry, "/") {
		prefix, err := netip.ParsePrefix(entry)
		// A /0 allows everybody, which is what having no list already does.
		if err != nil || prefix.Bits() == 0 {
			return "", invalid
		}
		return prefix.Masked().String(), nil
	}
	addr, err := netip.ParseAddr(entry)
	if err != nil || addr.Zone() != "" {
		return "", invalid
	}
	return addr.String(), nil
}

func (m *Manager) htpasswdPath() string {
	return filepath.Join(m.cfg.SitesDir, panelSiteName+".htpasswd")
}

// writePassword stores the login nginx checks against, readable by the web server's group
// and by nobody else. It returns how to put back what was there before.
func (m *Manager) writePassword(auth BasicAuth) (restore func(), err error) {
	path := m.htpasswdPath()
	previous, readErr := os.ReadFile(path)
	if readErr != nil && !errors.Is(readErr, fs.ErrNotExist) {
		return nil, readErr
	}
	restore = func() {
		if readErr != nil {
			_ = os.Remove(path)
			return
		}
		_ = m.putPassword(path, previous)
	}
	if err := m.putPassword(path, []byte(auth.User+":"+auth.Hash+"\n")); err != nil {
		return nil, fmt.Errorf("write password file: %w", err)
	}
	return restore, nil
}

func (m *Manager) putPassword(path string, data []byte) error {
	if err := writeAtomic(path, data); err != nil {
		return err
	}
	if err := os.Chmod(path, 0o640); err != nil {
		return err
	}
	if m.cfg.DryRun {
		return nil
	}
	group, err := user.LookupGroup(m.cfg.WebGroup)
	if err != nil {
		return err
	}
	gid, err := strconv.Atoi(group.Gid)
	if err != nil {
		return err
	}
	return os.Chown(path, -1, gid)
}
