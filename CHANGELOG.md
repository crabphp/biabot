# Changelog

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
