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

    public function testTheTokenIsKeptInBiasConfigAsWritten(): void
    {
        $home = sys_get_temp_dir() . '/biabot-config-' . bin2hex(random_bytes(4));
        mkdir($home);
        $file = $home . '/config.php';
        file_put_contents($file, "<?php\n\n// mine\nreturn [\n    'model' => ['name' => 'x'],\n];\n");
        ConfigFile::keepToken($file, '111:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        ConfigFile::keepToken($file, '222:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        $code = (string) file_get_contents($file);
        self::assertStringContainsString('// mine', $code);
        self::assertStringNotContainsString('111:', $code);
        $settings = Settings::load($home);
        self::assertSame('222:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', $settings->token);
        self::assertSame($home . '/telegram/workspace', $settings->workspace);
        self::assertSame(0600, fileperms($file) & 0777);

        file_put_contents($file, "<?php\nreturn ['telegram' => ['workspace' => '~/Bia']];\n");
        ConfigFile::keepToken($file, '333:ccccccccccccccccccccccccccccccccccc');
        $settings = Settings::load($home);
        self::assertSame('333:ccccccccccccccccccccccccccccccccccc', $settings->token);
        self::assertSame(getenv('HOME') . '/Bia', $settings->workspace);
    }
}
