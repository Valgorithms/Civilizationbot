---
name: bot-commands
description: Maintain CivilizationBot message and slash commands using offline routing and interaction checks without live command registration.
---

Trace message commands through `src/Civ13/MessageHandler.php`, `MessageServiceManager.php` and `MessageCommand/Commands/`. Trace slash desired command schema and listeners separately in `src/Civ13/Slash.php`: a listener alone does not prove a registered command or permission scope.

## Components V2 `/civ` and `/civstaff` hub

- `src/Civ13/Command/CommandService.php`, `Registry.php`, and `Hub.php` define commands once as `Action` implementations reached via `/civ` or `/civstaff`, prefix commands (`!civ`, `!civstaff`, `!menu`), and the Components V2 hub. `Registry::root()` routes `Tier::Everyone` / `Tier::Verified` actions to `/civ` and staff tiers to `/civstaff`; `CommandService::reconcile()` updates Discord schemas only when normalized content changes.
- Keep the `/civ` schema size under `Registry::SCHEMA_BUDGET` (`6000` characters, well under Discord's `8000`-character limit per command); `Registry::schema()` checks Discord's `MAX_OPTIONS` (`25`), `MAX_DESCRIPTION` (`100`), and `SCHEMA_BUDGET`.
- PS13 Fortress Mode actions live in `src/Civ13/Command/Actions/FortressListAction.php` (`/civ fortress list`), `FortressStatus.php` (`/civ fortress status`), `FortressOrders.php` (`/civ fortress orders`), and `FortressLook.php` (`/civ fortress look`), auto-registered when `CommandService::hasFortressServer()` finds a `ps13` server or a readable `alternate_group` file whose game is `ps13`. `list`/`status` are `Tier::Everyone` and public (`ephemeral(): false`); `orders`/`look` are `Tier::Verified`, inherit private replies from `BaseAction`, and require a Discord-linked ckey. Legacy `!fortresses` stays unchanged.

Inspect the installed DiscordPHP interaction and Promise signatures before changing replies. Await asynchronous lifecycle outcomes; distinguish accepted work, process observation, readiness and durable game completion. Rejections and pending results must not produce success messages.

Use injected interaction/transport doubles and temporary state. Include forbidden destination, permission denial, unavailable adapter, concurrent operation and failed transport controls relevant to the change. Do not execute the normal bootstrap, register desired schemas or send test messages. Preserve unrelated existing commands and nullable optional channels.
