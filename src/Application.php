<?php

declare(strict_types=1);

namespace Biabot;

use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\CancelledException;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;
use Crab\Engine\EventLoop\StreamSelectEventLoop;

/**
 * `biabot`: runs the gateway. `biabot init`: keeps the bot's token in Bia's
 * config.
 */
final class Application
{
    public const VERSION = '0.1.0';

    /**
     * @param list<string> $arguments
     */
    public static function run(array $arguments): int
    {
        self::localTime();
        try {
            return match ($arguments[0] ?? '') {
                '', 'run' => self::serve(),
                'init' => self::init($arguments[1] ?? null),
                'service' => self::service(),
                'mcp' => self::mcp($arguments),
                '--version', 'version' => self::print(self::VERSION),
                '--help', '-h', 'help' => self::print(self::help()),
                default => throw new \InvalidArgumentException("Unknown command {$arguments[0]}; biabot --help lists them."),
            };
        } catch (\Throwable $error) {
            fwrite(STDERR, 'biabot: ' . $error->getMessage() . PHP_EOL);
            return 1;
        }
    }

    private static function serve(): int
    {
        $settings = Settings::load();
        $state = new State($settings->state());
        $telegram = new Telegram($settings->token);
        $say = static fn (string $text) => fwrite(STDERR, $text . PHP_EOL);
        $gateway = new Gateway($settings, $telegram, $state, $say);
        return self::loop(static function (Cancellation $cancellation) use ($gateway, $say): int {
            try {
                $gateway->run($cancellation);
            } catch (CancelledException) {
                $say('Stopped.');
            }
            return 0;
        });
    }

    /**
     * `biabot mcp --chat <id>`: the reminders tool for the Bia biabot starts.
     *
     * @param list<string> $arguments
     */
    private static function mcp(array $arguments): int
    {
        $at = array_search('--chat', $arguments, true);
        $chat = $at === false ? '' : (string) ($arguments[$at + 1] ?? '');
        if (preg_match('/^-?\d+$/', $chat) !== 1) {
            throw new \InvalidArgumentException('Usage: biabot mcp --chat <chat id>');
        }
        (new Mcp(new Reminders(Settings::statePath()), (int) $chat))->serve(STDIN, STDOUT);
        return 0;
    }

    /**
     * Times are the machine's: its zone, which PHP's own setting may not be.
     */
    private static function localTime(): void
    {
        $zone = ltrim((string) getenv('TZ'), ':');
        if ($zone === '' && ($link = @readlink('/etc/localtime')) !== false && preg_match('#zoneinfo/(.+)$#', $link, $match) === 1) {
            $zone = $match[1];
        }
        if ($zone !== '') {
            @date_default_timezone_set($zone); // a zone PHP does not know leaves its own
        }
    }

    private static function init(?string $token): int
    {
        if ($token === null) {
            fwrite(STDOUT, 'Bot token from @BotFather: ');
            $token = trim((string) fgets(STDIN));
        }
        $token = trim($token);
        if (preg_match('/^\d+:[\w-]{30,}$/', $token) !== 1) {
            throw new \InvalidArgumentException('That does not look like a bot token: @BotFather gives one as 123456789:ABC…');
        }
        $name = self::loop(static fn (): string => (string) ((new Telegram($token))->call('getMe')['username'] ?? ''));
        $file = Settings::file();
        ConfigFile::keepToken($file, $token);
        fwrite(STDOUT, "Kept the token for @{$name} in {$file}.\nRun biabot, then pair your Telegram account with the code it shows.\n");
        return 0;
    }

    /**
     * Keeps biabot running: a systemd user service, started now and with the
     * machine, and again whenever it stops.
     */
    private static function service(): int
    {
        if (PHP_OS_FAMILY !== 'Linux' || !is_dir('/run/systemd/system')) {
            throw new \RuntimeException('biabot service sets up systemd, on Linux. Elsewhere, keep `biabot` running yourself, as with a launchd agent on macOS.');
        }
        Settings::load(); // a missing token is told now, not in the journal
        $home = (string) getenv('HOME');
        $unit = $home . '/.config/systemd/user/biabot.service';
        $script = (string) realpath(dirname(__DIR__) . '/bin/biabot');
        $php = PHP_BINARY;
        $environment = 'Environment=PATH=' . (string) getenv('PATH');
        if (($bia = getenv('BIA_HOME')) !== false && $bia !== '') {
            $environment .= "\nEnvironment=BIA_HOME={$bia}";
        }
        $directory = dirname($unit);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create {$directory}.");
        }
        file_put_contents($unit, <<<UNIT
            [Unit]
            Description=Biabot: Bia on Telegram
            Wants=network-online.target
            After=network-online.target

            [Service]
            Type=simple
            ExecStart={$php} {$script}
            WorkingDirectory={$home}
            {$environment}
            Restart=always
            RestartSec=5
            # Each Bia is told to stop, and given a moment.
            TimeoutStopSec=20

            [Install]
            WantedBy=default.target

            UNIT);
        foreach ([['daemon-reload'], ['enable', '--now', 'biabot.service'], ['restart', 'biabot.service']] as $arguments) {
            $command = 'systemctl --user ' . implode(' ', array_map(escapeshellarg(...), $arguments));
            passthru($command, $status);
            if ($status !== 0) {
                throw new \RuntimeException("{$command} failed.");
            }
        }
        $linger = trim((string) shell_exec('loginctl show-user ' . escapeshellarg((string) get_current_user()) . ' -p Linger --value 2>/dev/null'));
        fwrite(STDOUT, "biabot runs as a service now, and again whenever it stops: {$unit}\n"
            . "Its log: journalctl --user -u biabot -f\n"
            . ($linger === 'yes' ? '' : "To keep it running while you are logged out: loginctl enable-linger\n"));
        return 0;
    }

    /**
     * Runs work on Crab's event loop until it is done; Ctrl-C or a TERM
     * signal cancels it.
     *
     * @template T
     * @param \Closure(Cancellation): T $work
     * @return T
     */
    private static function loop(\Closure $work): mixed
    {
        $loop = EventLoop::install(new StreamSelectEventLoop());
        $cancellation = new Cancellation();
        $signals = [];
        if (function_exists('pcntl_signal')) {
            foreach ([SIGINT, SIGTERM] as $signal) {
                $signals[] = $loop->onSignal($signal, static function () use ($cancellation): void {
                    if ($cancellation->isCancelled()) {
                        exit(130);
                    }
                    $cancellation->cancel();
                });
            }
        }
        $task = Task::spawn($loop, static fn () => $work($cancellation));
        $task->onComplete(static fn () => $loop->stop());
        try {
            $loop->run();
            return $task->result();
        } finally {
            foreach ($signals as $signal) {
                $loop->cancel($signal);
            }
        }
    }

    private static function print(string $text): int
    {
        fwrite(STDOUT, $text . PHP_EOL);
        return 0;
    }

    private static function help(): string
    {
        return <<<'TEXT'
            biabot - Bia on Telegram

            Usage:
              biabot              Run the bot: Telegram in, Bia out
              biabot init [token] Keep a bot token from @BotFather in Bia's config
              biabot service      Keep it running: a systemd user service
              biabot --version

            Bia must be set up first (bia doctor). Settings live in Bia's config,
            ~/.bia/config.php, under 'telegram': token, workspace, bia, idle.
            TEXT;
    }
}
