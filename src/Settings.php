<?php

declare(strict_types=1);

namespace Biabot;

/**
 * What biabot is set up with: its own file, `~/.bia/biabot.php` (or
 * `$BIA_HOME/biabot.php`), beside Bia's config, which keeps the model and
 * its keys. `biabot setup` writes it from a template that shows each
 * setting; the `telegram` part of Bia's config.php, where 0.1 kept them,
 * is still read until setup moves it.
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
        return ($home ?? self::home()) . '/biabot.php';
    }

    public static function load(?string $home = null): self
    {
        $home ??= self::home();
        $values = self::values($home);
        $telegram = $values['telegram'];
        $token = trim((string) ($telegram['token'] ?? ''));
        if ($token === '') {
            throw new \RuntimeException('No bot token yet: run biabot setup, or set telegram.token in ' . self::file($home) . '.');
        }
        $bia = $values['bia'] ?? 'bia';
        return new self(
            $token,
            $home,
            self::expand((string) ($values['workspace'] ?? '~/biabot')),
            is_array($bia) ? array_values(array_map(strval(...), $bia)) : [self::expand((string) $bia)],
            max(10.0, (float) ($values['idle'] ?? 600)),
            is_numeric($telegram['owner'] ?? null) ? (int) $telegram['owner'] : null,
            ($telegram['format'] ?? 'classic') === 'rich',
            is_string($values['model'] ?? null) && $values['model'] !== '' ? $values['model'] : null,
            is_string($values['effort'] ?? null) && $values['effort'] !== '' ? $values['effort'] : null,
        );
    }

    /**
     * The settings as written: biabot's own file over the `telegram` part of
     * Bia's config.php, where 0.1 kept them, all in it then.
     *
     * @return array{telegram: array<string, mixed>}&array<string, mixed>
     */
    public static function values(?string $home = null): array
    {
        $home ??= self::home();
        $own = self::read(self::file($home));
        $legacy = self::read($home . '/config.php')['telegram'] ?? [];
        $legacy = is_array($legacy) ? $legacy : [];
        $telegram = is_array($own['telegram'] ?? null) ? $own['telegram'] : [];
        foreach (['token', 'owner', 'format'] as $key) {
            if (!array_key_exists($key, $telegram) && array_key_exists($key, $legacy)) {
                $telegram[$key] = $legacy[$key];
            }
        }
        foreach (['model', 'effort', 'workspace', 'idle', 'bia'] as $key) {
            if (!array_key_exists($key, $own) && array_key_exists($key, $legacy)) {
                $own[$key] = $legacy[$key];
            }
        }
        return ['telegram' => $telegram] + $own;
    }

    /**
     * Writes biabot's own file when there is none, with what Bia's config
     * kept for it before: from then on, that file is the one read.
     */
    public static function migrate(?string $home = null): void
    {
        $home ??= self::home();
        $file = self::file($home);
        if (is_file($file)) {
            return;
        }
        $values = self::values($home);
        ConfigFile::ensure($file);
        foreach ($values['telegram'] as $key => $value) {
            if (is_scalar($value)) {
                ConfigFile::set($file, ['telegram', (string) $key], $value);
            }
        }
        foreach (['model', 'effort', 'workspace', 'idle', 'bia'] as $key) {
            if (is_scalar($values[$key] ?? null)) {
                ConfigFile::set($file, [$key], $values[$key]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function read(string $file): array
    {
        $values = is_file($file) ? (static fn (string $file): mixed => require $file)($file) : [];
        return is_array($values) ? $values : [];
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
