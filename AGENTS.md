# CivilizationBot working guide

Read the relevant skill in [.agents/skills/CATALOG.md](.agents/skills/CATALOG.md) before changing its runtime boundary. Work from this repository, preserve intentional Composer path repositories, and use isolated worktrees for concurrent work.

Tests must use temporary storage and injected Discord, HTTP, file and process effects. Do not bootstrap `bot.php`, load `.env`, register commands, launch game servers or send Discord messages for offline verification. Separate local credentials and destinations from the official installation; a verification replica is never authority.

Feature branches have corresponding PRs. Check the exact head, actual tests and configuration migration before release. Developer documentation publication has a separate workflow from bot deployment; a merged PR or published API site does not activate the bot.

## Skills

Each skill is `.agents/skills/<name>/SKILL.md`; open it by path when it matches, since some clients only run a skill as `/name`. DeepSeek V4.1 Flash (for example in Freebuff) starts with [bot-deepseek-flash](.agents/skills/bot-deepseek-flash/SKILL.md). The full list is in [CATALOG.md](.agents/skills/CATALOG.md).
