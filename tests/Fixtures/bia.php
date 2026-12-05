<?php

// A stand-in for `bia --stdio`: speaks its protocol with scripted answers.
declare(strict_types=1);

$resume = null;
foreach ($argv as $i => $argument) {
    if ($argument === '--resume') {
        $resume = $argv[$i + 1] ?? null;
    }
}
$out = static function (array $event): void {
    fwrite(STDOUT, json_encode($event) . "\n");
    fflush(STDOUT);
};
$session = $resume;
$out(['type' => 'ready', 'session' => $session, 'model' => 'fake/model', 'workspace' => getcwd()]);
// A task planned for now, as the real Bia runs one when it starts: its words in due.txt.
if (is_file('due.txt')) {
    $task = trim((string) file_get_contents('due.txt'));
    unlink('due.txt');
    $session ??= 'session-' . getmypid();
    $out(['type' => 'session', 'id' => $session]);
    $out(['type' => 'turn', 'by' => 'schedule']);
    $out(['type' => 'text_delta', 'text' => $task, 'data' => []]);
    $out(['type' => 'completed', 'text' => '', 'data' => ['finish_reason' => 'stop']]);
    $out(['type' => 'result', 'text' => $task]);
    $out(['type' => 'schedule', 'next' => null]);
    $out(['type' => 'idle']);
}
while (($line = fgets(STDIN)) !== false) {
    $input = json_decode($line, true);
    if (($input['type'] ?? '') !== 'message') {
        continue;
    }
    if ($session === null) {
        $session = 'session-' . getmypid();
        $out(['type' => 'session', 'id' => $session]);
    }
    $text = (string) $input['text'];
    if ($text === 'ask') {
        $out(['type' => 'question', 'id' => 1, 'text' => 'Tea or coffee?', 'choices' => [['label' => 'Tea', 'detail' => ''], ['label' => 'Coffee', 'detail' => '']]]);
        $answer = json_decode((string) fgets(STDIN), true);
        $out(['type' => 'answered', 'id' => 1]);
        $text = 'You chose ' . ($answer['text'] ?? '?');
        $out(['type' => 'text_delta', 'text' => $text, 'data' => []]);
    } elseif ($text === 'tools') {
        $out(['type' => 'text_delta', 'text' => 'Looking', 'data' => []]);
        $out(['type' => 'tool_call', 'text' => '', 'data' => ['name' => 'search']]);
        $out(['type' => 'completed', 'text' => '', 'data' => ['finish_reason' => 'tool_calls']]);
        $out(['type' => 'tool_result', 'name' => 'search', 'ok' => true, 'text' => 'hit']);
        $text = 'Found it, it costs $5';
        $out(['type' => 'text_delta', 'text' => $text, 'data' => []]);
    } elseif ($text === 'slow') {
        $out(['type' => 'text_delta', 'text' => 'Echo: slow hello', 'data' => []]);
        usleep(1_600_000); // past a second: the reply is shown, then edited
        $text = 'Echo: slow hello world';
        $out(['type' => 'text_delta', 'text' => ' world', 'data' => []]);
    } elseif ($text === 'cwd') {
        $text = getcwd();
        $out(['type' => 'text_delta', 'text' => $text, 'data' => []]);
    } else {
        $images = array_map(basename(...), $input['images'] ?? []);
        $text = 'Echo: ' . $text . ($resume !== null ? " (resumed {$resume})" : '') . ($images !== [] ? ' [images: ' . implode(', ', $images) . ']' : '');
        $out(['type' => 'text_delta', 'text' => 'Echo: ', 'data' => []]);
        $out(['type' => 'text_delta', 'text' => substr($text, 6), 'data' => []]);
    }
    $out(['type' => 'completed', 'text' => '', 'data' => ['finish_reason' => 'stop']]);
    $out(['type' => 'result', 'text' => $text]);
    $out(['type' => 'idle']);
}
