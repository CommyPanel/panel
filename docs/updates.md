# Server updates

The **Updates** tab under **Server** shows which updates of **nginx, PHP and Docker** are waiting on the
server, and which of those services still run a program that an update replaced. **CommyPanel only looks.**
It never installs an update and never restarts a service; you decide when to do that, on the server. This
needs Debian or Ubuntu (apt); on another system only the restart check works.

## What it shows

- **Waiting updates**, one row per package: the installed version, the available one, and where it comes
  from. **Security** is the distribution's security archive. **Other repository** is an upgrade from a
  repository that does not label security fixes (Docker's, nginx.org's): every upgrade of it counts. **Update**
  is an ordinary distribution update.
- **Restart needed.** After an update the old program can keep running: `nginx -s reload` and a PHP-FPM
  reload do not replace it. The panel finds services whose program on disk was replaced while they kept
  running and shows the command to restart them. Restarting Docker stops the containers unless Docker has
  `live-restore` on, and the page says so.
- **When the package lists were last refreshed.** The check is only as current as apt's own lists, which
  the system refreshes about once a day. If they are several days old the page says so.

To update, run `sudo apt-get update && sudo apt-get upgrade` on the server (and the restart commands the page
shows). The panel's own updates are separate: see [Installing, upgrading and backups](installing.md).

## How it works

An hourly job (`commypanel:check-host-updates`, started by the scheduler) asks the agent, which runs a
simulation of `apt-get dist-upgrade` (nothing changes) and reads `/proc` for replaced programs. Only the
packages of nginx, PHP and Docker (and their libraries and modules) are looked at; the answer holds package
names, versions and the kind of source, nothing else. The answer is kept in the cache and the page only reads
it. **Check again** (for people who may manage the server) asks for a new one. The panel makes no call to
the internet for this: apt does the looking up.

## Alerts

Two events go to the [notification channels](notifications.md): `server.updates_available` (security updates
or upgrades from another repository) and `server.restart_needed`. A message is sent when the set changes, and
once a week as a reminder while it stays the same, never on every check. Ordinary distribution updates are
shown on the page but do not send a message. Both events are on for a new channel.

## At install and upgrade

The installer checks nginx against `installer/nginx-security.conf`, a list of critical flaws with the fixed
upstream versions and the fixed package build of each supported distribution (Debian and Ubuntu fix flaws
without changing the version number, so `nginx -v` cannot tell). An nginx without the fix only **warns**, on
an install and an upgrade alike: nginx has to stay up for the panel to be reachable. PHP has the same list in
`installer/php-security.conf`, where a fresh install is refused. At the end of a run the installer lists the
security updates that are waiting. It never updates anything itself.
