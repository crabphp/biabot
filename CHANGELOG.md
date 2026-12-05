# Changelog

## 0.2.0 (2026-12-05)

- biabot's settings are a file of its own, `~/.bia/biabot.php`, made by
  setup from a template that shows each one, the Telegram ones under
  `telegram`; Bia's config keeps the model and its keys. What 0.1 kept in
  Bia's config is read, and moved by the next `biabot setup`.
- The bot works in `~/biabot`, a folder of yours, not inside `~/.bia`:
  what you send it lands in its `inbox`.
- The service writes its log to `~/.bia/telegram/biabot.log` on Linux
  too, as on macOS: Ubuntu keeps no journal of a user's own services.
- Setup does not show the bot's token as it is pasted.
- `install.sh` with no terminal to ask on (a script, ssh without -t) ends
  saying to run `biabot setup`, rather than failing.

## 0.1.1 (2026-12-05)

- The binary finds itself: its service and the reminders tool Bia starts
  ran an empty command, as PHP names no binary inside one. Run
  `biabot setup` again to write the service anew.
- Setup keeps the service running after you log out of a server
  (`loginctl enable-linger`).

## 0.1.0 (2026-12-05)

The first release: Bia on Telegram.

- One command installs it, Bia with it, and sets it all up:
  `curl -fsSL https://raw.githubusercontent.com/crabphp/biabot/main/install.sh | sh`.
  `biabot setup` asks for the AI model (`bia setup`), the bot's token from
  @BotFather, and your Telegram account, paired by a link or a QR code,
  then runs it as a service: systemd on Linux, launchd on macOS.
- Chat with Bia: replies stream in, as a message edited as Bia writes;
  write more while it works, and it takes it in. Photos go to Bia as
  images, files into its workspace; a reply carries the message it answers.
- Reminders and routines, once or again and again, kept by biabot and
  handed to Bia when due; `/reminders` pauses, resumes or cancels them.
- `/new`, `/stop`, `/model` (the model and how hard it thinks), `/format`
  (classic or rich messages), `/status`.
