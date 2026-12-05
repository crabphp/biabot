<?php

declare(strict_types=1);

namespace Biabot\Tests;

use Biabot\ConfigFile;
use Biabot\Markdown;
use Biabot\Settings;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    public function testDollarsAndAngleBracketsAreEscapedOutsideCodeOnly(): void
    {
        $text = "It costs \$5 or <b>\$10</b>, see `\$x <y>`\n```php\n\$a = '<p>';\n```\nDone \$1";
        self::assertSame("It costs \\\$5 or \\<b>\\\$10\\</b>, see `\$x <y>`\n```php\n\$a = '<p>';\n```\nDone \\\$1", Markdown::prepare($text));
    }

    public function testClassicHtmlKeepsTheFormattingTelegramHas(): void
    {
        $html = \Biabot\Html::from("## Plan\n**Bold**, *it*, snake_case, \$5 <x>\n- one `a<b`\n> quote\n\n| Name | Qty |\n|---|---|\n| Pho | 2 |\n```php\n\$a = '<p>';\n```\n```\nstill streaming");
        self::assertSame(
            "<b>Plan</b>\n<b>Bold</b>, <i>it</i>, snake_case, \$5 &lt;x&gt;\n• one <code>a&lt;b</code>\n<blockquote>quote</blockquote>\n\n<pre>Name  Qty\nPho   2</pre>\n<pre><code class=\"language-php\">\$a = '&lt;p&gt;';</code></pre>\n<pre><code>still streaming</code></pre>",
            $html,
        );
    }

    public function testLongTextIsCutAtParagraphs(): void
    {
        $parts = Markdown::split(str_repeat('a', 60) . "\n\n" . str_repeat('b', 60), 100);
        self::assertSame([str_repeat('a', 60), str_repeat('b', 60)], $parts);
        self::assertCount(3, Markdown::split(str_repeat('c', 250), 100));
    }

    public function testBiabotsSettingsAreItsPartOfBiasConfig(): void
    {
        $home = sys_get_temp_dir() . '/biabot-config-' . bin2hex(random_bytes(4));
        mkdir($home);
        $file = Settings::file($home);
        file_put_contents($file, "<?php\n\n// mine\nreturn [\n    'model' => ['name' => 'x'],\n];\n");
        ConfigFile::keepToken($file, '111:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        ConfigFile::keepToken($file, '222:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        $code = (string) file_get_contents($file);
        self::assertStringContainsString('// mine', $code, "Bia's own, as written.");
        self::assertStringContainsString("'workspace' => '~/biabot'", $code, 'Each default written out, to see and change.');
        self::assertStringNotContainsString('111:', $code);
        self::assertSame(0600, fileperms($file) & 0777);
        $config = require $file;
        self::assertSame(['name' => 'x'], $config['model']);
        self::assertSame('222:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', $config['biabot']['telegram']['token']);
        $settings = Settings::load($home);
        self::assertSame('222:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', $settings->token);
        self::assertSame(getenv('HOME') . '/biabot', $settings->workspace, 'A folder of its own, not inside .bia.');
        self::assertFalse($settings->rich);
    }

    public function testWhat01KeptUnderTelegramIsReadThenMoved(): void
    {
        $home = sys_get_temp_dir() . '/biabot-config-' . bin2hex(random_bytes(4));
        mkdir($home);
        file_put_contents($home . '/config.php', "<?php return ['model' => ['name' => 'x'], 'telegram' => ['token' => '333:ccccccccccccccccccccccccccccccccccc', 'owner' => 5, 'model' => 'p/m', 'workspace' => '~/old', 'bia' => ['php', '/opt/bia/bin/bia']]];\n");
        $settings = Settings::load($home);
        self::assertSame('333:ccccccccccccccccccccccccccccccccccc', $settings->token, 'Read from where 0.1 kept it.');
        self::assertSame(5, $settings->owner);
        self::assertSame('p/m', $settings->model);
        self::assertSame(getenv('HOME') . '/old', $settings->workspace);

        Settings::migrate($home);
        $biabot = (require $home . '/config.php')['biabot'];
        self::assertSame(['333:ccccccccccccccccccccccccccccccccccc', 5, 'classic'], [$biabot['telegram']['token'], $biabot['telegram']['owner'], $biabot['telegram']['format']]);
        self::assertSame(['p/m', '~/old'], [$biabot['model'], $biabot['workspace']], 'Moved under biabot, which is read from then on.');
        self::assertSame(['php', '/opt/bia/bin/bia'], $biabot['bia'], 'A command given as a list stays one.');
    }
}
