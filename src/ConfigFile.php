<?php

declare(strict_types=1);

namespace Biabot;

/**
 * Writes the bot token into Bia's config.php, leaving the rest of the file
 * as the user wrote it.
 */
final class ConfigFile
{
    public static function keepToken(string $file, string $token): void
    {
        $code = is_file($file) ? (string) file_get_contents($file) : "<?php\n\nreturn [\n];\n";
        $value = var_export($token, true);
        if (preg_match('/([\'"])telegram\1\s*=>/', $code) === 1) {
            // A telegram part already: its token is replaced, or one is added to it.
            $changed = preg_replace('/(([\'"])telegram\2\s*=>\s*(?:\[|array\s*\()(?:(?!\]).)*?([\'"])token\3\s*=>\s*)([\'"])(?:\\\\.|(?!\4).)*\4/s', '${1}' . $value, $code, 1, $count);
            if ($count === 0) {
                $changed = preg_replace('/(([\'"])telegram\2\s*=>\s*(?:\[|array\s*\())/', '${1}' . "'token' => {$value}, ", $code, 1, $count);
            }
            if ($count === 0 || !is_string($changed)) {
                throw new \RuntimeException("Set 'token' under 'telegram' in {$file} yourself: its telegram part is not one biabot can change.");
            }
        } else {
            $changed = preg_replace('/return\s*(\[|array\s*\()/', '$0' . "\n    'telegram' => ['token' => {$value}],", $code, 1, $count);
            if ($count === 0 || !is_string($changed)) {
                throw new \RuntimeException("Add 'telegram' => ['token' => '…'] to what {$file} returns: biabot cannot find where.");
            }
        }
        try {
            token_get_all($changed, TOKEN_PARSE);
        } catch (\ParseError) {
            throw new \RuntimeException("Could not keep the token: {$file} would not parse after it.");
        }
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create {$directory}.");
        }
        $temporary = $file . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($temporary, $changed) === false || !rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException("Could not write {$file}.");
        }
        @chmod($file, 0600); // it holds keys
    }
}
