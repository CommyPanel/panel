# Running apps

How a deployed app behaves and what you can do with it from its page.

## Private repositories

CommyPanel needs read access to a private repository. Use one of these:

- **Deploy key.** CommyPanel creates an SSH key; add the public half to the repository as a read-only deploy key. Deployments then clone over SSH.
- **Access token.** Create a read-only token on your Git host and paste it under Settings > Access token (or in step 2 of the setup). CommyPanel tests it against the repository before saving it. Deployments then clone over HTTPS.
    - GitHub: a fine-grained personal access token limited to the repository, with Contents set to Read-only.
    - GitLab: a project access token with the Reporter role and the `read_repository` scope.
    - Bitbucket: a repository access token with Repositories: Read.
    - Other Git servers: any token that can read the repository, together with the username it belongs to.

If both are set, the token is used. Tokens are stored encrypted and never shown again. CommyPanel never puts a token in a URL or on a command line; it is handed to Git through its environment, and Git is told not to follow redirects so the token is never sent to another host. This needs Git 2.31 or newer, which every supported system has.

## Deployment script

Laravel, Node.js, Python, .NET and Dockerfile apps have a **Deployment script** entry under **Configuration**: the steps a release runs before it goes live, one command per line, for example `npx prisma migrate deploy` or `python manage.py migrate`. It runs by `sh -ec` in a fresh container made from the new image, with the app's environment variables, volumes and links, so any shell syntax works (`&&`, `|`, `$VARIABLES`) and the first line that fails stops the release: the old version keeps serving and the output is in the deployment log. Lines starting with `#` are comments. It needs a shell in the image, which the images CommyPanel builds have; with your own Dockerfile, make sure yours does.

- Changes apply from the next deployment, and rollbacks do not run it again. The old version keeps serving while it runs, so what it changes must still work for the old version.
- An app that had a single release command (below) starts with it as the first line. Saving moves it into the script, so the two never both run.
- It is also on the Settings step of the setup wizard (the Review step for Laravel). Changing it needs `apps.update` and is recorded in the audit log with the number of lines before and after, never the text.
- Go apps and quick installs have no script: a Go image has no shell, so they keep the release command.

## Release command

An optional command that runs once per deployment, for example database migrations (`npm run migrate`). It runs in a fresh container made from the new image, with the app's environment variables, after the build and before the new version starts.

- If it fails or runs longer than 10 minutes (`DEPLOY_RELEASE_TIMEOUT`), the new version is not started and the old one keeps serving. Its output is in the deployment log.
- The old version keeps serving while it runs, so the changes it makes must still work for the old version.
- It runs without a shell: quotes work, but `&&`, `|`, `;`, `>` and `$VARIABLES` do not. To chain commands, run them through the shell in your image: `sh -c 'npm run migrate && npm run seed'`.
- Rollbacks do not run it again.

## Locking

An app, or one of its volumes, can be **locked**. A locked app cannot be deleted, and neither can its volumes' files with it; a locked volume cannot be removed from its app, and deleting the app is refused while one of its volumes is locked. The delete button stays visible but is disabled, with a note saying why, and a lock icon shows next to the name in the lists and beside the title.

The app page groups its sections under five entries: **Deployments**, **Runtime** (Usage, Logs, Terminal), **Networking** (Domains & SSL, Nginx, Links), **Configuration** (Environment, Volumes, Deployment script, Safe deploys, Settings) and **Advanced**. Where this page says "tab", it means one of these sections.

Locking is a safety catch against a slip, such as deleting the wrong app. It does not stop deployments, restarts or any other change, and anyone who may change the app (`apps.update`) can unlock it. Locking and unlocking are recorded in the audit log. Lock an app on its **Advanced** tab, and a volume on the **Volumes** tab.

## Start, stop and restart

The **Container** menu on the app page restarts or stops the live version. A stopped app keeps its release and domains; visitors get an error page until you press **Start**, which brings it back at once without a deployment. Pushes do not deploy a stopped app.

This differs from **Deactivate** (Advanced tab), which removes the container and takes the domains offline until you activate the app again.

## Safe deployments

After a release goes live, the previous container stays for the **watch time** (5 minutes by default, per app) and CommyPanel compares the real requests of the two. If the new one is clearly worse (more errors, or much slower, twice in a row, over enough requests) traffic moves back at once and the release is marked **Rolled back** with the reason. **Go live again** puts it live without a watch. A quiet app is never rolled back on a guess. An optional **gradual rollout** (off by default, per app) sends a share of the visitors to the new release in steps, with a hold time, automatic or manual, and a cookie that keeps each visitor on one version. Both are set on the app's **Safe deploys** tab, and the **Usage** tab shows the traffic. During a rollout two versions run against the same database and volumes, so a migration must work with both. The full guide is in the documentation site under _Safe deployments_.

## Persistent volumes

Everything an app writes inside its container is gone when the next deployment replaces the container. To keep files (uploads, a SQLite database), add a **persistent volume** on the app's **Volumes** tab with **Add volume**: the path inside the container, such as `/app/uploads`. The files are stored on the server under `/var/lib/commypanel/volumes/<app>/<folder>`. The **How volumes work** button on the tab explains this in the panel.

Two names are involved, and only one has to match your app:

- The **path** (`/app/uploads`) is where the app sees the folder. It must be the path your app reads and writes, and it is case-sensitive. In the images CommyPanel builds for .NET and Node apps the app lives in `/app`, so that is its root folder, and a relative path in your code (`uploads/`) starts there. If you bring your own Dockerfile, use the folder its `WORKDIR` names. A Go app is built into a single file called `/app`, so give it another folder such as `/data`.
- The **folder** on the server (`app-uploads`) is made up from the path and is only a label. It does not have to match anything.

Also worth knowing:

- A change reaches the app when you **apply the changes** (or deploy), to the app and to its release command.
- The old and the new container **share** a volume while a deployment switches over, so both can read and write it. Make sure two versions can run against the same files for a moment.
- A **rollback does not roll back volume data.** The files stay as the running version left them.
- Whatever the image has at that path is **hidden** by the volume, which starts empty.
- **Remove** (on the tab; you type the path to confirm) stops mounting a path but leaves its files on the server, as a volume that is **not attached**. **Deleting the app deletes them.**
- A volume can be **locked**, which stops it being removed; see Locking.
- Up to 8 volumes per app. `/proc`, `/sys` and `/dev` cannot be used.

The folder is writable for whichever user the app runs as, since that differs from image to image. It cannot be reached from anywhere else on the server, because the folders above it belong to root and are closed to everybody else.

### Looking at volumes

The **Volumes** tab lists the app's volumes with a search box, how much space each uses (with a bar to compare them), where it is mounted and whether it is locked. **Browse** opens the volume on a page of its own, read only: the totals (files in the current folder, files in the whole volume, disk space used), the folder as a table with an icon per file type, a `..` row to go up, a preview of text files (the first 256 KB) and a download for anything up to 25 MB. Each folder has its own address, so the back button and links work. Links and special files inside a volume are listed but never opened, because the app that wrote them is not trusted and could point them at the server's own files.

**Uploaded projects.** The project of an app made from a `.zip` or `.tar.gz` exists only on this server, so it is copied after each upload to `/var/lib/commypanel/backups/sources/<app>/` (newest 3 kept, `BACKUPS_KEEP_SOURCES`). **Settings > Earlier uploads** on the app lists them; download one (your password, recorded) and upload it again to go back to it.

**Backing up a volume.** Below the volumes, the **Backups** card has a **Back up** button for each volume. It makes one compressed archive (a gzipped tar) of the volume's folders and files in `/var/lib/commypanel/backups/volumes/<app>/`, in the background, since a large volume takes a while; the newest 3 of each are kept (`BACKUPS_KEEP_VOLUMES`). A volume is archived when you press the button, or **every night at 03:30** when you switch on **Archive <volume> every night** (off by default, per volume, because volumes can be large; the newest 3 are kept and a failure raises the backup alert). Links, pipes, sockets and devices are left out, owners are kept as numbers so files go back to the same users, and a volume over 50 GB is refused. Downloading or deleting an archive needs your password and is recorded. The archives stay on this server unless you switch on the copy to S3 storage (Settings > Backups), which copies each new archive there too, so copy them somewhere else now and then.

**Restoring an archive.** Press **Restore** next to it: you type the volume's name and confirm your password. In the background CommyPanel makes a **safety archive** of what the volume holds now (it stays in the list), stops the app, unpacks the archive over the volume's folder, and starts the app again, also when the restore failed (the card says so). It refuses while a deployment is running, and when the app or the volume is locked. The result shows on the card. **Archives made before CommyPanel 0.8.0 cannot be restored from here**, because the agent did not record them then; make a new backup, or unpack the old one by hand as root with the app stopped: `tar -xzpf FILE -C /var/lib/commypanel/volumes/<app>/<folder>`. Archives are deleted with the app.

Volume files are private data (databases, uploads), so browsing needs its own permission, `apps.volumes`. **Roles you made yourself do not have it** until you grant it; the built-in admin role and the super user do. Every download is recorded in the audit log.

A volume you removed shows as **Not attached**, with its files. **Delete data** removes them (it asks for your password first, and is recorded). The agent refuses while any container still has that volume mounted, so deploy the app again first.

## Domains and the server's address

To connect a domain, CommyPanel shows the DNS records to create (an **A** record, and an **AAAA** record if the server has an IPv6 address) and checks that they point at this server. For that it has to know the server's public address, and it **finds it by itself**, in the background, the first time a page needs it. You do not press anything.

- **First it reads the server's own network connection.** Most servers (Hetzner, DigitalOcean, bare metal) carry their public address on their network interface, so nothing leaves the machine. Private ranges (10.x, 172.16-31.x, 192.168.x), Docker's and VPN addresses, and carrier-grade NAT addresses are ignored.
- **Only if there is no public address there** (a server behind a NAT, as on some clouds such as AWS or Oracle, where the provider's router owns the public address) it asks `api.ipify.org` once which address it connects from. This is the one place besides update checks and the S3 copy where the panel contacts the outside by itself. Set `COMMYPANEL_ADDRESS_LOOKUP=false` in `/etc/commypanel/env` to never do that and enter the address by hand.
- **If nothing can be found**, the page says so and shows the two fields to fill in. It does not try again for ten minutes.
- **Wrong address?** Everywhere the address is used (Domains > Server address, an app's Domains tab, the first-run page, a domain's page) there is a **Wrong IPs detected?** button that opens the two fields. What you enter is kept as yours and is never replaced by a detection; **Detect again** in the same form looks it up anew. Changing it is recorded in the audit log, with the address it replaced.

## Containers and networks

The **Usage** tab lists the app's containers: the live release and, for a moment during a deployment, the previous one. For each it shows the state, the release, the network and address it has, the ports it publishes (only on the server's loopback address; nginx is what reaches them) and the volumes mounted into it. Below that are the networks those containers are on and everything attached to them. **Server > Docker** shows the same for every container, plus all networks CommyPanel created.

### Each app has its own network

Every app's containers join a Docker network of their own, `commypanel-<app>`, created with its first container and removed when the app is deleted. Containers of different apps are on different networks, so one app cannot reach another's containers. The old and the new release of the same app share their network, so a deployment switch needs no change. nginx reaches the app through a port published on the server's loopback address, which does not depend on the network.

Apps deployed before this existed stay on the old shared network, called `commypanel`, until their next deployment. The Usage tab says so, and both pages warn when a network holds more than one app. Deploy those apps again to move them. The old network stays as an empty entry afterwards.

What this does not do: a container can still reach the internet, and the host's own services that listen on all addresses (such as the panel's port or SSH) through the network's gateway address. Services that listen only on `127.0.0.1`, including the ports the apps are published on, cannot be reached from a container.

## Logs

The **Logs** tab shows what the running container printed, newest at the bottom. Choose how many lines to load (200 to 5,000). **Follow** refreshes every 3 seconds and keeps the view at the end; switch it off to read in peace. Search the log with the box above it, or press Cmd/Ctrl+F while the log is focused: matches are highlighted, and Enter and Shift+Enter move between them. **Download** saves the last 5,000 lines as a text file.

Apps often print secrets into their logs, so reading them needs its own permission, `apps.logs`. The built-in admin role and the super user have it; **roles you made yourself do not** until you grant it. Every download is recorded in the audit log. Only the live container's output is shown, not that of earlier releases.

## Deploy on push

Under Settings > Deploy on push, turn on the webhook and add its URL and secret to your repository (GitHub, GitLab, Bitbucket Cloud, Gitea and Forgejo are supported). Every push to the app's branch then starts a deployment.

- Every call must be signed with the secret (HMAC-SHA256, or GitLab's secret token). Anything else is refused.
- Pushes to other branches, tags and other events are ignored, and so are pushes while the app is stopped or a deployment is already waiting.
- The URL contains a random id, not the app's name. **New secret** replaces the secret at once; turning the webhook off and on gives it a new URL.
- Your Git host must be able to reach the panel. Give the panel its own domain (on the `/welcome` page) so the URL is a stable HTTPS address.

## Custom nginx directives

The **Nginx** tab (permission "Edit nginx directives") lets you add your own nginx directives to an app's site: upload limits, timeouts, headers, redirects and extra locations. They are added to the site CommyPanel generates, so they stay when you deploy, change domains or renew the certificate.

- **Save and reload nginx** checks the text, lets nginx test the whole configuration and reloads it. If anything is refused, nothing is saved and the previous configuration keeps running. **Cancel** throws your edits away. Saving needs a recent password confirmation and is recorded in the audit log with the old and new text.
- If the app has no domain or no live release yet, there is no site to apply it to. Your text is saved and applied as soon as there is one.
- The tab shows the generated configuration, read only, so you can see exactly where your directives end up.

nginx runs as root, so the text is never written as typed. It is parsed, every directive and value is checked against a list, and the site is rendered from the result. Anything not on the list, such as `root`, `alias`, `include`, `access_log`, `ssl_*` or a `proxy_pass` to anywhere but this app, is refused with the line it is on.

Supported:

- Limits and timeouts: `client_max_body_size`, `client_body_buffer_size`, `client_header_buffer_size`, `large_client_header_buffers`, `client_body_timeout`, `client_header_timeout`, `send_timeout`, `keepalive_timeout`, `proxy_connect_timeout`, `proxy_read_timeout`, `proxy_send_timeout`, `proxy_buffering`, `proxy_request_buffering`, `proxy_buffer_size`, `proxy_buffers`, `proxy_busy_buffers_size`, `proxy_max_temp_file_size`, `proxy_intercept_errors`.
- Compression: `gzip`, `gzip_vary`, `gzip_min_length`, `gzip_comp_level`, `gzip_types`, `gzip_proxied`.
- Headers and errors: `add_header`, `expires`, `error_page`, `proxy_hide_header`, `charset`.
- Access: `allow`, `deny`, `set_real_ip_from`, `real_ip_header`, `real_ip_recursive`.
- Server behaviour: `server_tokens`, `merge_slashes`, `underscores_in_headers`, `ignore_invalid_headers`, `set`.
- `location` blocks. Inside them you can also use `return`, `rewrite`, `if`, `proxy_set_header`, `proxy_redirect` and `proxy_pass $commypanel_upstream`, which is the address of this app.

`return`, `rewrite` and `if` work only inside a location: at the top level they would run before nginx picks a location and would also catch the Let's Encrypt validation requests. The main `location /` is generated and cannot be redefined, and the Let's Encrypt location always wins over your own. A `proxy_set_header` inside a location replaces the generated ones (`Host`, `X-Real-IP`, `X-Forwarded-For`, `X-Forwarded-Proto`) for that location, so repeat the ones you need.

```nginx
# Allow uploads up to 50 MB
client_max_body_size 50m;
proxy_read_timeout 120s;
add_header X-Frame-Options "DENY" always;

# A path with its own timeout that still goes to the app
location /api/ {
    proxy_read_timeout 300s;
    proxy_pass $commypanel_upstream;
}

# Redirect an old page
location = /old-page {
    return 301 /new-page;
}
```

## When Docker is down

The panel runs outside Docker, so it keeps working when Docker does not. Every page then shows a warning, and Server > Docker shows the state of the Docker service and its latest log lines. People with the "Manage Docker and nginx" permission can restart Docker from there after confirming their password. Restarting Docker stops every container for a moment; they come back on their own.

## Applying changes without a deployment

Environment variables, volumes and links are given to a container when it is **made**; a running container cannot gain them, and a plain restart would not either. After you change any of them, the app page shows **Variables, volumes or links changed** with an **Apply changes** button (for people who may deploy). It makes a new container from the version that is **already running**, with the new settings, and swaps traffic exactly like a deployment: the new container starts next to the old one, must pass its health check, takes the traffic, and only then the old one stops. There is **no downtime**, nothing is fetched or built (your code is not updated), and if the new container is not healthy nothing changes. For a short while both containers run at once, so the app must be fine with that. It shows in the Deployments tab as "applied changes". Make as many changes as you like first and apply once.

**Looking at and changing variables.** The Environment tab lists the names. The pen next to a name opens that one variable after you confirm your password (if you confirmed it recently it asks nothing), so you can change its value; opening a value is written to the audit log and values are never part of the page itself. **Download as .env file** gives you every variable in one file named after the app (for an app called `dotnet`: `.env.dotnet`), so two apps' files cannot be mixed up. It needs a recent password and is audited as dangerous, because the file holds secrets such as API keys. **Delete all** removes every variable of the app after a confirmation. Changes still need **Apply changes** (or a deployment) to reach the running app.

**Laravel apps: the .env text.** A Laravel app's Environment tab shows its variables as one `.env` file in an editor, with comments, blank lines and order kept (names, quoted values and `${...}` references are coloured). **Show variables** asks for your password first (if you confirmed it recently it asks nothing) and is written to the audit log; the text is never part of the page itself. Edit it and press **Save** (or Cmd/Ctrl+S): the panel reads the whole text, names the line of anything that is not a comment, a blank or `KEY=value` (a name used twice, `PORT`, a quote that never closes), and saves nothing until the text is right. The variables the containers get are worked out from the text each time it is saved, and the audit log records which names were added, changed or removed, never their values. Changes still need **Apply changes** (or a deployment). Variables a link provides, such as `DB_HOST` from the database link, are listed under the editor and are not part of the text; a line of your own with the same name wins, and the editor says so. **Download as .env file** gives the text as saved. Adding, changing or removing one variable through the API or the older single-variable forms edits that line in the text and leaves the rest as it was.

## Deploying without the cache

A normal deployment reuses the layers of earlier builds, so only what changed is built again. The arrow next to **Deploy** on an app's page offers **Deploy without cache**: it builds every step again and fetches the base images anew. It is slower. Use it to pick up updates of the base image (security fixes are not fetched on their own), or when a cached step has kept something stale. It works for every app, including ready-made apps. The log says when a build ran without the cache. Rolling back and applying changes build nothing, so they are not affected.

## Deploy mode

By default a deployment starts the new version next to the old one, health-checks it and then moves the traffic, so there is no downtime. Some software cannot do that because it must never run twice on the same data (Redis, Elasticsearch, Garage, many databases). For these, set **Deploy mode** on the app's Settings tab (and in the new-app wizard) to **Stop the old version first**:

- the image is built and the release command runs while the old version still serves;
- then the old version is stopped, the new one starts and must answer its health check;
- if it does not, the new container is removed and the **old version is started again**, so a failed deploy still ends with the app running (the deployment is marked failed and says so);
- rollbacks and Apply changes use the same mode.

The app is unavailable between the stop and the moment the new version answers, so use it only where you must. The mode of each deployment is shown on its page. Because the old version is stopped, a stop-first app has no gradual rollouts and no watch with an instant way back; those settings do not apply. Ready-made Redis, Garage and Elasticsearch apps use this mode from the start.
