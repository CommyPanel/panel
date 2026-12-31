---
title: "Security model"
description: "How CommyPanel limits what a compromise can do: unprivileged panel, a small validated agent, constrained containers, encrypted secrets and an audit log."
---

# Security model

A server panel effectively holds the keys to the machine, so the design assumes that parts of it can be attacked and limits what that gets an attacker.

## The panel is not root

The web application runs as an unprivileged user, its code is owned by root and read-only to it, and it never touches the Docker socket. Compromising the web app must not give a shell on the host. What it can still do is ask the agent for things the agent allows (deploy containers, open a shell inside managed containers), which is why the agent's checks matter.

## The agent accepts typed actions only

- A **fixed list of actions**, each with a validator and tests. There is no "run this command".
- Every input (names, images, ports, paths, domains) is checked against allow-lists **inside the agent**, independent of the panel.
- Commands run as **argument lists**, never through a shell.
- **nginx** configuration is rendered from templates and validated fields, never accepted as text from the panel, and applied only if `nginx -t` passes. The one user-written part, [custom directives](../apps/custom-nginx.md), is parsed against an allow-list and never pasted into a file.
- It listens on local **Unix sockets** and checks the caller's identity. The one exception is [remote access to a database](../databases/remote-access.md): only while a person has opened it, the agent holds a public port for that one database, a fixed-purpose proxy that accepts only the listed addresses, requires TLS from the client, and closes itself at the end time. Nothing else is ever offered on the network.
- It can tell the panel which updates of nginx, PHP and Docker are waiting (a simulation, nothing is installed) and which services still run a replaced program, for the [Updates tab](../operating/server-updates.md). No action installs a package or restarts a service for the panel.
- Its own state (TLS keys, the certificate authorities of database servers, the ACME account key, scratch files, the record of dumps it made) lives in a folder only root can change, outside what the panel can write.

## Containers are constrained

Every container the agent starts gets: not privileged, `no-new-privileges`, a network of its own (never `host`, `bridge` or another container's), localhost-only published ports, a PID limit, memory and CPU limits, and bind mounts only under the volumes folder. Only `commypanel/` images (built on the server) or an official `mariadb`, `mysql` or `postgres` image with a plain version tag can start. Apps cannot reach each other unless you [link them](../databases/servers-and-links.md#links).

## Secrets

Environment variables, database passwords, tokens and keys are **encrypted at rest** and **never shown again**. They are never logged and never written to the audit log. They are never put in a URL or on a command line.

## Who can do what

[Roles and permissions](../operating/users-and-roles.md) are enforced on every route. Dangerous actions need your password again, and everything privileged is written to the **audit log**. Optional two-factor authentication, login rate limiting, and rules that stop anyone from granting more access than they hold.

## What answers on the network

nginx serves your apps, the panel on its domain and on its own port, and the database tools. A name that no site serves is refused over HTTPS and gets a 404 over HTTP. The panel's domain can additionally be [limited to listed addresses and put behind a password](../operating/panel-access.md).

## The assistant only reads

The optional [assistant](../operating/assistant.md) has the permissions of the person who asks, checked again on every look. It has no way to change anything. Logs, code and files in volumes are read only after that person allows it, with recognised secrets replaced first, and each read is in the audit log. Its answers are shown without HTML, pictures or links to other sites, so text planted in a log cannot carry data out that way.

## Outbound calls are few and guarded

The panel contacts the outside by itself in only a few cases, all switchable or user-started: update checks (GitHub), the server's public address (only behind a NAT), S3 copies, notification webhooks, GitHub when you use the GitHub connection, and the AI provider you connect for the [assistant](../operating/assistant.md), only when someone asks it something or its connection is tested. These use https, never follow redirects, and refuse this server and reserved addresses.

## Releases

Releases are published with a SHA-256 checksum, and the installer refuses a file that does not match.

## Reporting a problem

Please report vulnerabilities privately; see the [security policy](https://github.com/CommyPanel/panel/blob/main/SECURITY.md).
