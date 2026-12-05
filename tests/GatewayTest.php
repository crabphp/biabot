<?php

declare(strict_types=1);

namespace Biabot\Tests;

use Biabot\Gateway;
use Biabot\Settings;
use Biabot\State;
use Crab\Engine\Async\Cancellation;
use PHPUnit\Framework\TestCase;

final class GatewayTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/biabot-' . bin2hex(random_bytes(4));
        mkdir($this->home, 0700, true);
    }

    public function testThePairingCodeMakesItsSenderTheOwnerAndNoOneElseGetsThrough(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('pairing', 'abcdefghjk');
        $fake->batches = [
            [FakeTelegram::message(7, 'hello?')],                   // a stranger, before pairing
            [FakeTelegram::message(5, '/start abcdefghjk')],        // the owner, with the code
            [FakeTelegram::message(7, '/start abcdefghjk')],        // too late: the code is used
            [FakeTelegram::message(7, 'let me in')],
            [FakeTelegram::message(5, 'first'), FakeTelegram::message(5, 'second')],
        ];
        $said = [];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state, &$said): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (string $text) use (&$said): void {
                $said[] = $text;
            });
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        self::assertSame(5, $state->owner());
        self::assertNull($state->get('pairing'));
        self::assertSame(["Hi Ada, I'm Bia. Just write to me.", "Echo: first\n\nsecond"], $fake->said(), 'Two messages in one batch are one to Bia; strangers get nothing.');
        self::assertSame(['5'], array_values(array_unique(array_map(static fn (array $sent): string => (string) $sent['chat_id'], $fake->sent('sendMessage')))));
        self::assertStringContainsString('Paired with Ada (5)', implode("\n", $said));
        self::assertFileExists($this->home . '/workspace/AGENTS.md', 'The workspace is made, with its Telegram manners.');
    }

    public function testNewStartsAFreshSession(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $state->keepSession(5, 'old-session');
        $fake->batches = [[FakeTelegram::message(5, '/new')], [FakeTelegram::message(5, 'hi')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        self::assertSame(['Started a new conversation.', 'Echo: hi'], $fake->said(), 'Not resumed: a new session.');
        self::assertNotSame('old-session', $state->session(5));
    }

    public function testFormatSwitchesTheChatsRepliesAndKeepsTheChoice(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $fake->batches = [[FakeTelegram::message(5, '/format')], [FakeTelegram::message(5, 'hi')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        self::assertStringStartsWith('Replies are rich messages now', $fake->said()[0]);
        self::assertSame('Echo: hi', $fake->sent('sendRichMessage')[0]['rich_message']['markdown']);
        self::assertSame('rich', $state->get('format:5'));
    }

    public function testStatusSaysWhereTheChatStands(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $fake->batches = [[FakeTelegram::message(5, '/status')], [FakeTelegram::message(5, 'hi')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $fake->batches[] = [FakeTelegram::message(5, '/status')];
                Run::until(static fn (): bool => count($fake->said()) === 3);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        [$before, , $after] = $fake->said();
        self::assertStringContainsString('Session: new', $before);
        self::assertStringContainsString('Bia: not running', $before);
        self::assertStringContainsString('Replies: classic', $before);
        self::assertStringContainsString('Model: fake/model', $after);
        self::assertStringContainsString('Bia: idle, ready (pid ', $after);
        self::assertMatchesRegularExpression('/Session: session-\d+/', $after);
        self::assertStringContainsString('Workspace: ', $after);
        self::assertMatchesRegularExpression('/At your desk: bia resume session-\d+/', $after);
    }

    public function testPhotosFilesAndRepliesReachBia(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $photo = FakeTelegram::message(5, '');
        unset($photo['message']['text']);
        $photo['message']['caption'] = 'what is this?';
        $photo['message']['photo'] = [['file_id' => 'small', 'file_size' => 100], ['file_id' => 'large', 'file_size' => 900]];
        $photo['message']['reply_to_message'] = ['message_id' => 9, 'from' => ['id' => 1, 'is_bot' => true], 'text' => "Tea or coffee?\nPick one."];
        $document = FakeTelegram::message(5, '');
        unset($document['message']['text']);
        $document['message']['document'] = ['file_id' => 'doc', 'file_name' => '../report final.pdf', 'mime_type' => 'application/pdf', 'file_size' => 2000];
        $voice = FakeTelegram::message(5, '');
        unset($voice['message']['text']);
        $voice['message']['voice'] = ['file_id' => 'v', 'duration' => 3];
        $fake->batches = [[$photo], [$voice], [$document]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 3);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        $day = date('Y-m-d');
        $said = $fake->said();
        sort($said); // the notice comes at once; Bia's answers when it has them
        [$first, $third, $second] = $said;
        self::assertSame(
            "Echo: Replying to your message:\n<blockquote>Tea or coffee?\nPick one.</blockquote>\n\nwhat is this?\n\n[Photo saved at inbox/{$day}/photo.jpg] [images: photo.jpg]",
            $first,
            'The quote, the caption, the photo as an image, and where it was kept.',
        );
        self::assertSame('large', $fake->sent('getFile')[0]['file_id'], 'The largest size of a photo.');
        self::assertFileExists($this->home . "/workspace/inbox/{$day}/photo.jpg");
        self::assertSame('I can read text, photos and files for now.', $second);
        self::assertSame("Echo: [File saved at inbox/{$day}/report final.pdf]", $third, 'A file is kept under its own name, inside the inbox.');
    }

    private function settings(): Settings
    {
        return new Settings('123:token', $this->home, $this->home . '/workspace', [PHP_BINARY, __DIR__ . '/Fixtures/bia.php']);
    }
}
