---
title: "Limiting access to the panel"
description: "Put a password in front of the panel's domain, allow only listed IP addresses, and get back in with one command."
---

# Limiting access to the panel

Once the panel has [a domain of its own](../domains/domains-and-https.md#the-panels-own-domain), two settings under **Server → nginx** decide who gets as far as its sign-in page. Changing them needs the **Manage Docker and nginx** permission (`server.manage`) and your password, and is recorded in the audit log.

## A password in front of the panel

nginx asks for a user name and password before anything of the panel's domain is shown, on top of the panel's own sign-in. Scanners and bots then never reach the application. The password has at least 12 characters and only its hash is stored. There is one user name and password for the domain.

## Allowed addresses

List the IP addresses and networks (for example `198.51.100.0/24`), one per line, that may open the panel on its domain and the [database tools](../databases/tools.md) there. Everyone else gets a 403. An empty list allows every address. A list that does not include your own address is refused, so saving it cannot lock you out; the page shows the address the server sees for you.

## What is let through

- **Webhooks** (`/webhooks/...`) pass both limits, so [deploy on push](../apps/deploy-on-push.md) keeps working. The panel still checks their signature.
- **The API** (`/api/...`) is not asked for the password, because it authenticates with its own [token](api-and-ci.md). The address list does apply to it, so add the addresses your CI runs from.

## The way back in

Neither limit applies to the panel's address by IP (`https://<server address>:8443` by default). If you do not want that open, close the port in your firewall.

If you are locked out of the domain, for example because your address changed or you left the VPN you listed, connect to the server over SSH and run:

```bash
sudo commypanel access:reset             # both
sudo commypanel access:reset password    # only the nginx password
sudo commypanel access:reset addresses   # only the address list
```

Then set them again in the panel.

## Behind a proxy

If the panel's domain goes through a proxy such as Cloudflare's, nginx sees the proxy's addresses and not the visitor's, so the address list cannot tell visitors apart. When you come through Cloudflare the page says so, does not offer to add the address it sees, and refuses a list that would lock you out or that holds a single Cloudflare address. Cloudflare's whole ranges are accepted, for a list that lets in only traffic from Cloudflare. Switch the record to **DNS only**, or restrict access at the proxy instead.
