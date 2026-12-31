---
title: 'Deployment script and release command'
description: 'Run commands before a release goes live, such as database migrations: a script for most stacks, a single command for the rest.'
---

# Deployment script and release command

Some steps have to run once per deployment, before the new version starts: database migrations, warming a cache. They run in a fresh container made from the new image, with the app's environment variables, volumes and links, after the build and before the new version starts.

- If a step fails or runs longer than 10 minutes (`DEPLOY_RELEASE_TIMEOUT`), the new version is not started and the old one keeps serving. The output is in the deployment log.
- The old version keeps serving while it runs, so the changes it makes must still work for the old version.
- Rollbacks do not run it again.

## Deployment script

Laravel, Node.js, Python, .NET and Dockerfile apps have a **Deployment script** entry under **Configuration**: the steps a release runs before it goes live, one command per line, for example `npx prisma migrate deploy` or `python manage.py migrate` (a new Laravel app starts with `php artisan migrate --force`). It is run by `sh -ec`, so any shell syntax works (`&&`, `|`, `$VARIABLES`), the first line that fails stops the release, and lines starting with `#` are comments. The editor has line numbers and highlighting, **Tab** indents, **Esc** then **Tab** leaves it, and **Cmd/Ctrl+S** saves.

- **It runs in the finished image, after the build.** Build tools such as pnpm or vite are not in it, and development packages are removed from a Node.js image. Change the build itself in `package.json` or your Dockerfile; the script is for steps that belong to running the app.
- **It needs a shell in the image.** The images CommyPanel builds for these stacks have one. With your own Dockerfile, make sure yours does.
- Changes apply from the next deployment. It is also a field on the **Settings** step when you create the app (the **Review** step for Laravel).
- An app that had a single release command (below) starts with it as the first line. Saving moves it into the script, so the two never both run.
- Changing it needs the permission to update apps and is recorded in the audit log with the number of lines before and after, never the script, because people paste credentials into scripts.

## Release command

Go apps and ready-made apps have no script, because a Go image has no shell. They keep a single **release command** in the app's **Settings**, for example `./migrate`.

- It runs without a shell: quotes work, but `&&`, `|`, `;`, `>` and `$VARIABLES` do not. To chain commands, run them through the shell in your image: `sh -c 'npm run migrate && npm run seed'`.
