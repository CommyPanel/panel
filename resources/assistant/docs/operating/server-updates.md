---
title: "Server updates"
description: "See which updates of nginx, PHP and Docker are waiting on the server, and which services need a restart. CommyPanel only looks and never installs anything."
---

# Server updates

The **Updates** tab under **Server** shows which updates of **nginx, PHP and Docker** are waiting on the server, and which of those services still run a program that an update replaced. **CommyPanel only looks.** It never installs an update and never restarts a service: you decide when to do that, on the server.

This needs Debian or Ubuntu (`apt`). On another system only the restart check works. Seeing the tab needs the **View the server** permission, and **Check again** needs **Manage Docker and nginx**.

## What it shows

- **Waiting updates**, one row per package, with the installed version, the available one and where it comes from:
    - **Security**: the distribution's security archive.
    - **Other repository**: an upgrade from a repository that does not label security fixes, such as Docker's or nginx.org's. Every upgrade of such a package counts.
    - **Update**: an ordinary update from the distribution.
- **Restart needed.** After an update the old program can keep running: reloading nginx or PHP-FPM does not replace it. CommyPanel finds services whose program on disk was replaced while they kept running and shows the command that restarts them. Restarting Docker stops the containers unless Docker has `live-restore` switched on, and the page says so.
- **When the package lists were last refreshed.** The check is only as current as `apt`'s own lists, which the system refreshes about once a day. If they are several days old the page says so.

The **Server** overview shows a short notice with a link when something is waiting.

## Updating

Run this on the server when it suits you, and then the restart commands the page shows:

```bash
sudo apt-get update && sudo apt-get upgrade
```

The panel's own updates are separate: see [Upgrading](../getting-started/upgrading.md).

## How it works

An hourly job asks the host agent, which runs a **simulation** of `apt-get dist-upgrade` (nothing changes) and looks for services whose program was replaced. Only the packages of nginx, PHP and Docker (with their modules and libraries) are looked at, and the answer holds package names, versions and the kind of source, nothing else. The answer is kept and the page only reads it. **Check again** asks for a new one. The panel makes no call to the internet for this: `apt` does the looking up.

## Alerts

Two events go to your [notification channels](notifications.md): `server.updates_available` (security updates, or upgrades from another repository) and `server.restart_needed`. A message is sent when the set changes, and once a week as a reminder while it stays the same, never on every check. Ordinary distribution updates are shown on the page but do not send a message. Both events are on for a new channel; a channel made before 0.11.0 keeps the events it had, so switch them on under **Settings > Notifications**.

## At install and upgrade

The installer checks nginx against a list of critical flaws (`installer/nginx-security.conf` in the panel repository), by the upstream version, by the CVE in the package changelog, or by the fixed package build of your distribution. Debian and Ubuntu fix flaws without changing the version number, so `nginx -v` alone cannot tell. An nginx without the fix only **warns**, on an install and an upgrade alike: nginx has to stay up for the panel to be reachable. PHP has the same list, where a fresh install is refused; see [Maintenance](maintenance.md#php-security-updates). At the end of a run the installer lists the security updates that are waiting. It never updates anything itself.
