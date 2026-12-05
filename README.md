# Biabot

Bia on Telegram. You talk to Bia itself, with its config, models, memory
and sessions, from a Telegram chat. Biabot only carries messages between a
Telegram bot and `bia --stdio`.

## Setup

1. Set up Bia: `bia doctor` says Ready.
2. Make a bot with [@BotFather](https://t.me/BotFather) and copy its token.
3. `biabot init <token>` keeps it in `~/.bia/config.php`, under `telegram`.
4. Run `biabot`. It prints a pairing link: open it, or send the bot the
   code. Your account becomes the bot's owner; nobody else gets through.

`biabot service` keeps it running on Linux: a systemd user service,
started now, with the machine, and again whenever it stops (with
`loginctl enable-linger`, also while you are logged out). Its log:
`journalctl --user -u biabot -f`. On macOS, run it under a launchd agent.

## Use

Write to the bot. The reply streams in; while Bia works you can write more,
and it takes it in. Send a photo (a screenshot, a page) and Bia sees it; send
a file and it is saved in the workspace's `inbox`, for Bia to read. Reply to
a message, and Bia is told which one. Bia searches the web when your
model's provider can (`web_search` in Bia's config). Ask it to remind you
of something, or to do something at a time, once or every day: biabot keeps
the reminder, and hands it to Bia then, whose answer comes to you by itself.
`/reminders` lists them, with buttons to pause, resume or cancel each. When Bia asks a question, the choices are buttons.
`/stop` stops what Bia is doing, `/new` starts a new conversation,
`/format` switches replies between classic and rich messages, and
`/status` shows the model, session, workspace, Bia's process, the reminders
and the last error. `/model` picks the chat's model and how hard it thinks
(default, low, high…), with buttons; `/model opus` finds models by name.

A chat is a Bia session like any other: `bia sessions` lists it, and
`bia resume <id>` continues it at your desk. One Bia at a time works on a
session, so close one before continuing it in the other.

## Settings

In `~/.bia/config.php` (or `$BIA_HOME/config.php`):

```php
'telegram' => [
    'token' => '123456:ABC…',
    'workspace' => '~/.bia/telegram/workspace', // where Bia works; its AGENTS.md sets the tone
    'bia' => 'bia',                              // the command that runs Bia
    'idle' => 600,                               // seconds a quiet chat keeps its Bia
    'owner' => 123456789,                        // your Telegram user id: no pairing needed
    'format' => 'classic',                       // or 'rich': Telegram's rich messages, with headings and tables
],
```

The workspace's `AGENTS.md` is written the first time, with Telegram
manners (short replies, light Markdown); change it as you like.

## Development

`composer test`. The design is in [DESIGN.md](DESIGN.md).
