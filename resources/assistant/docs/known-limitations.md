---
title: "Known limitations"
description: "What CommyPanel does not do yet or by design, so you can decide whether it fits."
---

# Known limitations

CommyPanel is pre-1.0 and under heavy development. What you should know before you rely on it:

## Scope

- **One server only.** There is no multi-server support, no Swarm and no Kubernetes, and none is planned.
- **Stateless apps first.** .NET, Go, Node and Python get automatic Dockerfiles. Laravel has its own [guide](apps/laravel.md); WordPress is not supported yet; a set of [ready-made apps](apps/ready-made-apps.md) installs from official images. An app with its **own Dockerfile** works regardless of language. [Persistent volumes](apps/volumes.md) exist for files that must survive deployments.
- **No Docker Compose** and **no preview deployments** per branch.
- **Debian 13 and Ubuntu 24.04 / 26.04 only**, on `amd64` and `arm64`. Debian 12 and RPM-based systems are not supported.

## Certificates and domains

- **Wildcard certificates** need a Cloudflare API token, or a TXT record you create by hand, and by hand **every renewal asks for a new record**. Only Cloudflare is connected automatically; other DNS providers use the manual way.
- Plain names on a certificate are validated over HTTP, so each must already point at the server.

## Access to the panel

- The [password and address list](operating/panel-access.md) apply to the panel's domain only. The panel's port by IP stays open unless your firewall closes it, and a domain pointed at the server still reaches the panel when the port is added to it.
- Behind a proxy such as Cloudflare, the address list sees the proxy's addresses.

## Databases and backups

- Backups copied to S3 storage can be listed and downloaded, but the panel does **not restore** from them. Download and load them by hand, as [Backups](operating/backups.md) shows. Restoring onto a **new server** is manual.
- **pgAdmin is large** (about 600 MB), so the first time you open a PostgreSQL database it takes a while to download.
- **Remote access** to a database opens a real port on the internet. It needs your firewall and hosting provider to allow the port, does not work through Cloudflare's proxy, and the address list and TLS are all that protects the login. If the server's address changes, open it again so the certificate matches.
- The database tools are served on their **own port** (2053). Browsers share cookies between ports, so a flaw inside a tool could still fill your browser's cookie storage for that host. A separate host name would remove this.

## Safe deployments

- Request statistics, the watch and gradual rollouts judge **errors and response times** only, and only for requests that pass nginx. Too little traffic means a watch ends without a verdict and a rollout asks you.
- A gradual rollout runs **two versions at once** against the same database and volumes, and keeps visitors on one version with a cookie. Clients that refuse cookies can switch between versions.
- The statistics are kept **in memory for one hour** and start empty after the agent restarts.

## Integrations and operations

- **GitHub Enterprise Server** is not supported. GitLab, Gitea and Bitbucket work with deploy keys or tokens, without one-click connection.
- **Alerts have no email**: they go to Slack, Discord, Teams, ntfy, Telegram or a JSON webhook (up to 10 targets). You can mute one app, but not choose different targets per app.
- The [assistant](operating/assistant.md) needs an AI provider reached over `https`; a model that runs on the same server is not supported. It hides the secrets it recognises, which is not every secret.
- You cannot upgrade from the UI; you run `sudo commypanel upgrade`.
- Settings such as the app port, health path and resource limits apply from the **next full deployment**. Environment variables, volumes and links can be [applied without one](apps/lifecycle.md#applying-changes-without-a-deployment).
- The panel has **not been run on a wide range of real servers** yet. Please report what you find.
