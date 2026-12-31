---
title: "Assistant"
description: "An AI chat in the panel that explains problems, reads logs and code after you allow it, and shows you where to click. With your own provider key."
---

# Assistant

:::note
The assistant is part of CommyPanel 0.12.0.
:::

The assistant is a chat beside the page. It answers questions about your server and about CommyPanel, finds the cause of a failed deployment, and takes you to the place where something is done. It **only reads**: it never deploys, changes or deletes anything, and it never presses a button for you.

It is off until you connect an AI provider with a key of your own. Until then nothing is sent anywhere.

## Switching it on

You need the **Manage the assistant** permission (`ai.manage`).

1. Make an API key at your provider. Use a key made only for this panel, and set a spending limit there.
2. Open **Settings → Assistant** and press **Connect a provider**. The key is tested before it is saved, stored encrypted, and never shown again.
3. Press **Choose models** and tick the models people may use.
4. Under **Use and limits**, switch on **Assistant switched on** and save.
5. Give the **Use the assistant** permission (`ai.use`) to the [roles](users-and-roles.md) that should have it. The admin role has it already.

| Provider | Notes |
|---|---|
| Anthropic (Claude), OpenAI (GPT), Google Gemini, Mistral, OpenRouter | The address is fixed; only the key is needed. |
| OpenAI-compatible address | Any service that speaks OpenAI's API over `https`. It cannot be this server itself. |

### Limits

A month's use can be limited for everyone together (5 million tokens to begin with) and for each person (1 million). The limits count tokens, not money, so the spending limit at the provider is what protects your bill. Three answers are written at the same time at most, and one for each person.

## Asking

Press **Ask** in the top bar. The chat stays open while you move between pages, and you can drag its edge to make it wider. Choose the model below the text, find earlier chats in the history, and stop an answer at any time.

On a failed deployment, **Explain this failure** opens the chat with the log of that deployment.

## What it can see

The assistant has exactly the permissions of the person who asks. What you may not open, it cannot read for you.

| What | Permission | Asks you first |
|---|---|---|
| The CommyPanel documentation | none | no |
| Apps, their settings, deployments and health | `apps.view` | no |
| The names of an app's variables | `env.manage` | no |
| Domains and certificates | `domains.view` | no |
| Database servers and databases, not what is in them | `databases.view` | no |
| The server: load, disk, Docker, nginx, updates | `server.view` | no |
| Backups: when, how big, failures | `backups.view` | no |
| The build log of a deployment | `apps.view` | **yes** |
| The log of a running app | `apps.logs` | **yes** |
| The code of an app | `apps.source` | **yes** |
| Files in an app's volumes | `apps.volumes` | **yes** |

It never gets the values of variables, passwords, keys, tokens, users, the audit log or the rows of a database. It cannot see either whether you use two-factor authentication, where alerts go or how GitHub is connected, but it can take you there.

### When it asks

Before it reads a log, code or files in a volume, a question appears in the chat: **Allow once**, **Allow in this chat** or **No**. A yes counts for one app and one kind of data. **Allow once** and **No** hold until your question is answered, also when the assistant has to ask for something else in between; your next question starts anew. Pressing **Explain this failure** is a yes to that one log. Every read is in the audit log as `ai.read`.

What it reads is sent to the provider of the chosen model. Before that:

- Values the panel knows (the app's variables, database passwords, Git tokens) and text that looks like a password or key are replaced.
- Files made to hold secrets are not read at all: `.env` files (except `.env.example`), private keys, `auth.json`, `.npmrc` and similar ones, and session files in volumes.

:::warning
This catches much, not everything. A secret in an unusual form can stay in the text, and logs and files can hold other private data, such as names or addresses of visitors. Error messages and commit messages are cleaned in the same way, but are read without asking. Say no when that must not leave your server.
:::

### Code

For an app from a Git repository the panel fetches the commit of the deployment when it is needed and deletes the copy about 15 minutes after the last look. An uploaded project is read where it is. Ready-made apps have no code of their own.

## Showing you where

Ask "Where do I add a domain?" or "Show me how to deploy my shop". The assistant opens the page and puts a ring around the button or field, one step at a time. If you have typed something that is not saved, it asks before it leaves the page. The ring goes away when you click or press Escape.

## Conversations

Everyone sees only their own conversations. They are stored encrypted, apart from the panel's [backups](backups.md), and deleted after 30 days (you can change that). **Delete all conversations** in the settings deletes everyone's.

## Good to know

- Answers can be wrong. Check a command or a change before you use it.
- Text in logs and code is written by others and can try to mislead a model. The assistant can only read, only with your permissions, and its answers cannot load pictures or link to other sites than the panel and this documentation.
