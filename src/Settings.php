<?php

declare(strict_types=1);

namespace Biabot;

/**
 * What biabot is set up with: the `telegram` part of Bia's own config,
 * `~/.bia/config.php` (or `$BIA_HOME/config.php`), beside the model keys.
 *
 *     'telegram' => [
 *         'token' => '123456:ABC…',        // from @BotFather
 *         'workspace' => '~/Assistant',     // where Bia works; ~/.bia/telegram/workspace when left out
 *         'bia' => 'bia',                   // the command that runs Bia
 *         'idle' => 600,                    // seconds a quiet conversation keeps its Bia
 *         'owner' => 123456789,             // your Telegram user id: no pairing needed
 *         'format' => 'classic',            // or 'rich', Telegram's rich messages: headings and tables
 *         'model' => 'openai/gpt-5',        // the bot's own model, and 'effort'; Bia's when left out
 *     ],
 */
final readonly class Settings
{
    /**
     * @param list<string> $bia
     */
    public function __construct(
        public string $token,
        public string $home,
        public string $workspace,
        public array $bia = ['bia'],
        public float $idle = 600.0,
        public ?int $owner = null,
        public bool $rich = false,
        public ?string $model = null,
        public ?string $effort = null,
    ) {}

    public static function home(): string
    {
        $home = getenv('BIA_HOME');
        return $home !== false && $home !== '' ? rtrim($home, '/') : self::user() . '/.bia';
    }

    public static function file(?string $home = null): string
    {
        return ($home ?? self::home()) . '/config.php';
    }

    public static function load(?string $home = null): self
    {
        $home ??= self::home();
        $file = self::file($home);
        $values = is_file($file) ? (static fn (string $file): mixed => require $file)($file) : [];
        $telegram = is_array($values) && is_array($values['telegram'] ?? null) ? $values['telegram'] : [];
        $token = trim((string) ($telegram['token'] ?? ''));
        if ($token === '') {
            throw new \RuntimeException("No bot token yet: run biabot init, or set telegram.token in {$file}.");
        }
        $bia = $telegram['bia'] ?? 'bia';
        return new self(
            $token,
            $home,
            self::expand((string) ($telegram['workspace'] ?? $home . '/telegram/workspace')),
            is_array($bia) ? array_values(array_map(strval(...), $bia)) : [self::expand((string) $bia)],
            max(10.0, (float) ($telegram['idle'] ?? 600)),
            is_numeric($telegram['owner'] ?? null) ? (int) $telegram['owner'] : null,
            ($telegram['format'] ?? 'classic') === 'rich',
            is_string($telegram['model'] ?? null) && $telegram['model'] !== '' ? $telegram['model'] : null,
            is_string($telegram['effort'] ?? null) && $telegram['effort'] !== '' ? $telegram['effort'] : null,
        );
    }

    /** Where biabot keeps its own few rows: the owner, the update offset, each chat's session, the reminders. */
    public function state(): string
    {
        return self::statePath($this->home);
    }

    public static function statePath(?string $home = null): string
    {
        return ($home ?? self::home()) . '/telegram/state.sqlite';
    }

    /**
     * The command that runs this biabot, as a service or as Bia starts its
     * MCP server: the binary, with PHP inside; or PHP and biabot.phar; or
     * PHP and bin/biabot, from source.
     *
     * @return list<string>
     */
    public static function self(): array
    {
        if (PHP_SAPI === 'micro') {
            // The binary is its own PHAR: PHP_BINARY says nothing there, the running file does.
            $self = \Phar::running(false);
            if ($self === '' && is_link('/proc/self/exe')) {
                $self = (string) readlink('/proc/self/exe');
            }
            if ($self === '') {
                throw new \RuntimeException('biabot cannot tell where its binary is.');
            }
            return [$self];
        }
        $phar = \Phar::running(false);
        return [PHP_BINARY, $phar !== '' ? $phar : (string) realpath(dirname(__DIR__) . '/bin/biabot')];
    }

    private static function expand(string $path): string
    {
        return $path === '~' || str_starts_with($path, '~/') ? self::user() . substr($path, 1) : $path;
    }

    private static function user(): string
    {
        $home = getenv('HOME');
        return $home !== false && $home !== '' ? rtrim($home, '/') : (string) (posix_getpwuid(posix_geteuid())['dir'] ?? '.');
    }
}
