<?php

declare(strict_types=1);

namespace Biabot;

use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\CancelledException;
use Crab\Engine\EventLoop;

/**
 * Reads the bot's updates by long polling, lets the owner alone through,
 * and hands each chat's messages to its conversation with Bia. Until there
 * is an owner, the first person to send the pairing code becomes it.
 */
final class Gateway
{
    public const AGENTS = <<<'MD'
        # Talking on Telegram

        The user writes to you from Telegram, often on their phone.

        - Keep replies short and conversational. Lead with the answer.
        - Use light Markdown: bold, lists, links, short code blocks. No wide tables.
        - When something is long, give the gist and offer the rest.
        - Answer in the user's language.
        - This folder is yours for this chat: keep notes and files here unless the user names another place.
        MD;

    /** @var array<int, Conversation> By chat. */
    private array $conversations = [];
    private float $started;
    private string $username = '';

    /**
     * @param \Closure(string): void $say Tells the person who runs biabot.
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Telegram $telegram,
        private readonly State $state,
        private readonly \Closure $say,
    ) {}

    public function run(Cancellation $cancellation): void
    {
        $this->started = microtime(true);
        $this->username = $this->connect($cancellation);
        $this->workspace();
        try {
            $this->telegram->call('setMyCommands', ['commands' => [
                ['command' => 'new', 'description' => 'Start a new conversation'],
                ['command' => 'stop', 'description' => 'Stop what Bia is doing'],
                ['command' => 'format', 'description' => 'Switch replies between classic and rich'],
                ['command' => 'status', 'description' => 'Model, conversation and what Bia is doing'],
            ]]);
        } catch (TelegramError) {
            // Only the command menu: chatting works without it.
        }
        if ($this->owner() === null) {
            $code = $this->state->get('pairing') ?? self::code();
            $this->state->set('pairing', $code);
            ($this->say)("Pair your Telegram account: open https://t.me/{$this->username}?start={$code}\nor send @{$this->username} this code: {$code}");
        } else {
            ($this->say)("@{$this->username} is running · workspace {$this->settings->workspace}");
        }
        foreach ($this->state->interrupted() as $chat) {
            $this->notify($chat, 'I was restarted in the middle of a reply. Send your message again if you still need it.');
        }
        // What Bia planned is not lost with a restart: each chat's next task wakes it, as before.
        $owner = $this->owner();
        foreach ($this->state->wakes() as $chat => $at) {
            if ($owner === null || $chat === $owner) {
                $this->conversation($chat)->wakeAt($at);
            }
        }
        $offset = (int) ($this->state->get('offset') ?? 0);
        try {
            while (true) {
                try {
                    $updates = $this->telegram->call('getUpdates', [
                        'offset' => $offset,
                        'timeout' => 50,
                        'allowed_updates' => ['message', 'callback_query', 'stopped_message_generation'],
                    ], $cancellation);
                } catch (TelegramError $error) {
                    if (in_array($error->getCode(), [401, 404], true)) {
                        throw new \RuntimeException('Telegram does not know this bot token: check telegram.token.');
                    }
                    if ($error->getCode() === 409) {
                        throw new \RuntimeException('Another program reads this bot\'s updates (another biabot, or a webhook): ' . $error->getMessage());
                    }
                    ($this->say)("Telegram: {$error->getMessage()} · trying again");
                    Async::sleep(EventLoop::current(), 3.0, $cancellation);
                    continue;
                }
                if (!is_array($updates) || $updates === []) {
                    continue;
                }
                $offset = max(array_column($updates, 'update_id')) + 1;
                // Kept before they are handled: after a crash an update is lost, never done twice.
                $this->state->set('offset', (string) $offset);
                $this->handle($updates);
            }
        } finally {
            $this->close();
        }
    }

    /**
     * The bot's name, once Telegram answers: a network that drops the first
     * calls is waited out; a token Telegram does not know is not.
     */
    private function connect(Cancellation $cancellation): string
    {
        for ($try = 1; ; $try++) {
            try {
                return (string) ($this->telegram->call('getMe', cancellation: $cancellation)['username'] ?? '');
            } catch (TelegramError $error) {
                if (in_array($error->getCode(), [401, 404], true)) {
                    throw new \RuntimeException('Telegram does not know this bot token: check telegram.token.');
                }
                ($this->say)("Telegram: {$error->getMessage()} · trying again");
                Async::sleep(EventLoop::current(), min(30.0, 2.0 * $try), $cancellation);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $updates
     */
    private function handle(array $updates): void
    {
        // What one batch brings a chat goes to Bia as one message: a long
        // text Telegram cut in parts, or an album of photos.
        $parts = [];
        $flush = function () use (&$parts): void {
            foreach ($parts as $chat => $part) {
                $this->conversation($chat)->say(implode("\n\n", array_filter($part['texts'], static fn (string $text): bool => $text !== '')), $part['images']);
            }
            $parts = [];
        };
        foreach ($updates as $update) {
            if (is_array($update['message'] ?? null)) {
                $message = $update['message'];
                $chat = (int) ($message['chat']['id'] ?? 0);
                $from = (int) ($message['from']['id'] ?? 0);
                if (($message['chat']['type'] ?? '') !== 'private' || $chat === 0) {
                    ($this->say)('Ignored a message from a ' . ($message['chat']['type'] ?? 'unknown') . ' chat: only private chats are served.');
                    continue;
                }
                $owner = $this->owner();
                if ($owner === null) {
                    $this->pair($chat, $from, (string) ($message['text'] ?? ''), (string) ($message['from']['first_name'] ?? ''));
                    continue;
                }
                if ($from !== $owner) {
                    ($this->say)("Ignored a message from {$from}: not the owner.");
                    continue;
                }
                $text = (string) ($message['text'] ?? $message['caption'] ?? '');
                if (preg_match('/^\/(start|new|stop|format|status)(?:@\w+)?(?:\s|$)/i', $text, $command) === 1) {
                    $flush();
                    $this->command($chat, strtolower($command[1]));
                    continue;
                }
                $read = $this->read($chat, $message);
                if ($read === null) {
                    continue;
                }
                $parts[$chat] ??= ['texts' => [], 'images' => []];
                $parts[$chat]['texts'][] = $read['text'];
                array_push($parts[$chat]['images'], ...$read['images']);
            } elseif (is_array($update['callback_query'] ?? null)) {
                $flush();
                $this->pressed($update['callback_query']);
            } elseif (is_array($update['stopped_message_generation'] ?? null)) {
                $chat = (int) ($update['stopped_message_generation']['chat']['id'] ?? 0);
                ($this->conversations[$chat] ?? null)?->stop();
            }
        }
        $flush();
    }

    /**
     * What a message says to Bia: its words, after the message it replies
     * to; a photo as an image; a file saved in the workspace, its path told.
     * Null for what Bia cannot take yet, which the owner is told.
     *
     * @param array<string, mixed> $message
     * @return array{text: string, images: list<string>}|null
     */
    private function read(int $chat, array $message): ?array
    {
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        $images = [];
        $file = null;
        if (is_array($message['photo'] ?? null) && $message['photo'] !== []) {
            $largest = $message['photo'][array_key_last($message['photo'])];
            $file = ['id' => (string) $largest['file_id'], 'name' => 'photo.jpg', 'size' => (int) ($largest['file_size'] ?? 0), 'image' => true];
        } elseif (is_array($message['document'] ?? null)) {
            $document = $message['document'];
            $mime = (string) ($document['mime_type'] ?? '');
            $file = [
                'id' => (string) $document['file_id'],
                'name' => (string) ($document['file_name'] ?? 'file'),
                'size' => (int) ($document['file_size'] ?? 0),
                'image' => in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true),
            ];
        } elseif ($text === '') {
            $this->notify($chat, 'I can read text, photos and files for now.');
            return null;
        }
        if ($file !== null) {
            if ($file['size'] > 20 << 20) {
                $this->notify($chat, 'That file is over 20 MB: Telegram does not let a bot download it.');
                return null;
            }
            $path = $this->inbox($file['name']);
            try {
                $this->telegram->download($file['id'], $path);
            } catch (TelegramError $error) {
                $this->notify($chat, "I could not download that: {$error->getMessage()}");
                return null;
            }
            $relative = substr($path, strlen($this->settings->workspace) + 1);
            if ($file['image']) {
                $images[] = $path;
                $text = trim($text . "\n\n[Photo saved at {$relative}]");
            } else {
                $text = trim($text . "\n\n[File saved at {$relative}]");
            }
        }
        $reply = $message['reply_to_message'] ?? null;
        if (is_array($reply)) {
            $quoted = trim((string) ($message['quote']['text'] ?? $reply['text'] ?? $reply['caption'] ?? ''));
            if ($quoted !== '') {
                $whose = ($reply['from']['is_bot'] ?? false) === true ? 'your' : 'my';
                $text = "Replying to {$whose} message:\n> " . str_replace("\n", "\n> ", mb_strimwidth($quoted, 0, 1500, '…')) . "\n\n" . $text;
            }
        }
        return ['text' => $text, 'images' => $images];
    }

    /** Where a file sent to the bot is kept: the workspace's inbox, by day, under its own name. */
    private function inbox(string $name): string
    {
        $name = trim((string) preg_replace('/[^\w.\- ]+/u', '_', basename($name)), ' .') ?: 'file';
        $directory = $this->settings->workspace . '/inbox/' . date('Y-m-d');
        $path = $directory . '/' . $name;
        $dot = strrpos($name, '.');
        [$stem, $extension] = $dot === false || $dot === 0 ? [$name, ''] : [substr($name, 0, $dot), substr($name, $dot)];
        for ($n = 2; file_exists($path); $n++) {
            $path = "{$directory}/{$stem}-{$n}{$extension}";
        }
        return $path;
    }

    private function command(int $chat, string $command): void
    {
        if ($command === 'status') {
            $this->notify($chat, $this->status($this->conversation($chat)->status()));
            return;
        }
        if ($command === 'format') {
            $rich = $this->conversation($chat)->toggleFormat();
            $this->notify($chat, $rich
                ? 'Replies are rich messages now: real headings, tables and lists. /format switches back.'
                : 'Replies are classic messages now. /format switches back.');
            return;
        }
        if ($command === 'stop') {
            ($this->conversations[$chat] ?? null)?->stop();
            return;
        }
        if ($command === 'new') {
            ($this->conversations[$chat] ?? null)?->close(forget: true);
            $this->state->keepSession($chat, null);
            $this->notify($chat, 'Started a new conversation.');
            return;
        }
        $this->notify($chat, "Hi, I'm Bia. Just write to me.");
    }

    /**
     * @param array<string, mixed> $query
     */
    private function pressed(array $query): void
    {
        $owner = $this->owner();
        $chat = (int) ($query['message']['chat']['id'] ?? 0);
        $answer = null;
        if ($owner !== null && (int) ($query['from']['id'] ?? 0) === $owner
            && preg_match('/^q:(\d+):(\d+)$/', (string) ($query['data'] ?? ''), $match) === 1) {
            $answer = ($this->conversations[$chat] ?? null)?->choose((int) $match[1], (int) $match[2]);
        }
        try {
            $this->telegram->call('answerCallbackQuery', array_filter([
                'callback_query_id' => (string) ($query['id'] ?? ''),
                'text' => $answer === null ? 'That question is no longer waiting.' : null,
            ]));
        } catch (TelegramError) {
            // The button's spinner stops by itself.
        }
    }

    private function pair(int $chat, int $from, string $text, string $name): void
    {
        $code = $this->state->get('pairing');
        $given = trim((string) preg_replace('/^\/start(?:@\w+)?\s*/i', '', trim($text)));
        if ($code === null || $from === 0 || !hash_equals($code, $given)) {
            ($this->say)("Not paired yet: {$name} ({$from}) wrote something other than the pairing code.");
            return;
        }
        $this->state->set('owner', (string) $from);
        $this->state->set('pairing', null);
        ($this->say)("Paired with {$name} ({$from}).");
        $this->notify($chat, "Hi {$name}, I'm Bia. Just write to me.");
    }

    /**
     * Where the chat stands, for the owner and for whoever debugs it.
     *
     * @param array{working: bool, pid: ?int, session: ?string, model: ?string, effort: ?string, version: ?string, tokens: ?int, rich: bool, failure: ?string, failedAt: ?float} $status
     */
    private function status(array $status): string
    {
        $model = $status['model'] ?? $this->settings->model ?? "Bia's own (not started yet)";
        $effort = $status['effort'] ?? $this->settings->effort;
        $bia = match (true) {
            $status['working'] => "working on a reply (pid {$status['pid']})",
            $status['pid'] !== null => "idle, ready (pid {$status['pid']}); let go after " . self::duration($this->settings->idle) . ' quiet',
            default => 'not running; starts with your next message',
        };
        $lines = [
            "Bia: {$bia}" . ($status['version'] !== null ? " · v{$status['version']}" : ''),
            "Model: {$model}" . ($effort !== null ? " · effort {$effort}" : ''),
            $status['session'] === null
                ? 'Session: new, starts with your next message'
                : "Session: {$status['session']}" . ($status['tokens'] !== null ? ' · ' . self::thousands($status['tokens']) . ' tokens' : ''),
            'Workspace: ' . self::home($this->settings->workspace),
            'Replies: ' . ($status['rich'] ? 'rich' : 'classic') . ' (/format)',
            'Biabot: v' . Application::VERSION . ' · up ' . self::duration(microtime(true) - $this->started) . ' · runs ' . implode(' ', array_map(self::home(...), $this->settings->bia)),
        ];
        if ($status['failure'] !== null) {
            $lines[] = 'Last error, ' . self::duration(microtime(true) - (float) $status['failedAt']) . ' ago: ' . mb_strimwidth($status['failure'], 0, 300, '…');
        }
        if ($status['session'] !== null) {
            $lines[] = '';
            $lines[] = "At your desk: bia resume {$status['session']}";
        }
        return implode("\n", $lines);
    }

    private static function duration(float $seconds): string
    {
        $seconds = (int) round($seconds);
        return match (true) {
            $seconds < 60 => "{$seconds}s",
            $seconds < 3600 => intdiv($seconds, 60) . ' min',
            $seconds < 86_400 => intdiv($seconds, 3600) . 'h ' . intdiv($seconds % 3600, 60) . 'm',
            default => intdiv($seconds, 86_400) . 'd ' . intdiv($seconds % 86_400, 3600) . 'h',
        };
    }

    private static function home(string $path): string
    {
        $home = (string) getenv('HOME');
        return $home !== '' && str_starts_with($path, $home . '/') ? '~' . substr($path, strlen($home)) : $path;
    }

    private static function thousands(int $tokens): string
    {
        return $tokens >= 1000 ? round($tokens / 1000, $tokens < 10_000 ? 1 : 0) . 'k' : (string) $tokens;
    }

    /** The one person the bot serves: set in the config, or paired. */
    private function owner(): ?int
    {
        return $this->settings->owner ?? $this->state->owner();
    }

    private function conversation(int $chat): Conversation
    {
        return $this->conversations[$chat] ??= new Conversation($chat, $this->telegram, $this->state, $this->settings);
    }

    private function notify(int $chat, string $text): void
    {
        try {
            $this->telegram->deliver('sendMessage', ['chat_id' => $chat, 'text' => $text]);
        } catch (TelegramError $error) {
            ($this->say)("Telegram: {$error->getMessage()}");
        }
    }

    /** The workspace Bia starts in, with its Telegram manners the first time. */
    private function workspace(): void
    {
        $workspace = $this->settings->workspace;
        if (!is_dir($workspace) && !mkdir($workspace, 0700, true) && !is_dir($workspace)) {
            throw new \RuntimeException("Cannot create the workspace {$workspace}.");
        }
        if (!is_file($workspace . '/AGENTS.md')) {
            file_put_contents($workspace . '/AGENTS.md', self::AGENTS . "\n");
        }
    }

    /**
     * Ends every conversation: what runs is stopped, and each Bia is given a
     * moment to end on its own.
     */
    private function close(): void
    {
        $ending = array_filter(array_map(static fn (Conversation $conversation) => $conversation->close(), $this->conversations));
        for ($waited = 0.0; $waited < 3.0 && array_filter($ending, static fn ($process): bool => $process->running()) !== []; $waited += 0.1) {
            try {
                Async::sleep(EventLoop::current(), 0.1);
            } catch (CancelledException) {
                break;
            }
        }
    }

    private static function code(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $code;
    }
}
