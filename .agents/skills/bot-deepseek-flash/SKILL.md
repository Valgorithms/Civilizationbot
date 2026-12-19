---
name: bot-deepseek-flash
description: Start here when you are DeepSeek V4.1 Flash (for example in Freebuff) working on CivilizationBot - which jobs to take or hand back, a separate worktree, how to load the other skills, offline checks and the PR handoff. Use at the start of every bot task run on that model.
---

# Working on CivilizationBot as DeepSeek V4.1 Flash

The maintainer uses DeepSeek V4.1 Flash for small jobs; Claude reviews and
merges its pull requests. [AGENTS.md](../../../AGENTS.md) still applies in
full. The bot talks to a real Discord server and real game servers, so stay
offline and small.

## Take it or hand it back

Take: questions about the code, typo and message wording fixes, a small bug
fix in one class with a known cause, a test with injected doubles for
existing behavior, running the offline checks.

Hand back, changing nothing, when the job needs: bootstrap or service wiring,
command registration or permissions, verification or role logic, game server
control, Composer dependency changes, credentials or `.env`, a release, or
anything that would talk to Discord or a server. Say in two or three
sentences what was asked, what you found and why you stopped.

## Work in your own worktree

Never edit, switch branches or pull in the maintainer's checkouts
(`D:\GitHub\Civilizationbot` and the running bot in `D:\Civilizationbot-local`).
From Git Bash:

```bash
cd /d/GitHub/Civilizationbot
git fetch origin main
git worktree add -b deepseek/<short-topic> ../.worktrees/bot-<short-topic> origin/main
```

Open that worktree as the project so `AGENTS.md` and `.agents/skills` load.

## Load the other skills

Your client may run a skill only as `/name`. Open
[CATALOG.md](../CATALOG.md) and read in full the skill that matches the code
you touch (commands, architecture, server compatibility or release).

## Checks

- `php tests/local/run.php` for dependency-free contracts, plus the
  `tests/local/*.php <vendor/autoload.php>` file the matching skill names.
  These use temporary storage and injected effects.
- Do not run `composer unit`: PHPUnit is not in the locked dependencies, and
  its bootstrap (`tests/bootstrap.php`) loads `.env` when one is present.
- Never start `bot.php` or `local-bot.php` yourself, load `.env`, register
  commands or send a Discord message to test something. The only allowed
  `local-bot.php` runs are the ones `tests/local/run.php` makes against its
  own temporary, disabled profile.

Never claim a check passed that you did not run; paste the last lines of its
output into the PR.

## Hand off

Commit with a plain message ending in `Assisted-by: DeepSeek V4.1 Flash`,
push your `deepseek/<short-topic>` branch and open a PR whose body starts with
`Written with DeepSeek V4.1 Flash; needs review before merge.` Never merge,
approve or close a PR. Remove the worktree when done:
`git -C /d/GitHub/Civilizationbot worktree remove ../.worktrees/bot-<short-topic>`.
