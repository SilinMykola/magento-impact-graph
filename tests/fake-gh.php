#!/usr/bin/env php
<?php
declare(strict_types=1);

/** Stands in for "gh api" in the tests of the GitHub Action. Refuses what the real API refuses. */
$fail = static function (string $message): never {
    fwrite(STDERR, "gh: $message\n");
    exit(1);
};
$arguments = array_slice($argv, 1);
array_shift($arguments) === 'api' || $fail('unknown command');
getenv('GH_TOKEN') || $fail('To use GitHub CLI in a GitHub Actions workflow, set the GH_TOKEN environment variable.');
[$method, $endpoint, $body, $filter] = ['GET', null, null, null];
while ($arguments) {
    $argument = array_shift($arguments);
    match ($argument) {
        '--method' => $method = array_shift($arguments),
        '--jq' => $filter = array_shift($arguments),
        '-F' => $body = array_shift($arguments),
        '--paginate', '--silent' => null,
        default => $endpoint === null && $argument[0] !== '-' ? $endpoint = $argument : $fail("unknown argument $argument"),
    };
}
$comments = json_decode((string)file_get_contents((string)getenv('FAKE_COMMENTS')), true);
if ($method === 'GET' && $endpoint === 'repos/acme/shop/issues/5/comments') {
    $process = proc_open(['jq', '-r', (string)$filter], [0 => ['pipe', 'r']], $pipes);
    fwrite($pipes[0], json_encode($comments));
    fclose($pipes[0]);
    exit(proc_close($process));
}
getenv('FAKE_READ_ONLY') && $fail('Resource not accessible by integration (HTTP 403)');
preg_match('/^body=@(.+)$/', (string)$body, $m) || $fail('Invalid request. "body" wasn\'t supplied. (HTTP 422)');
$text = (string)file_get_contents($m[1]);
$text !== '' && strlen($text) <= 65536 || $fail('Validation Failed (HTTP 422)');
if ($method === 'POST' && $endpoint === 'repos/acme/shop/issues/5/comments') {
    $comments[] = ['id' => count($comments) + 1, 'user' => ['login' => 'github-actions[bot]'], 'body' => $text];
} elseif ($method === 'PATCH' && preg_match('~^repos/acme/shop/issues/comments/(\d+)$~', (string)$endpoint, $m)) {
    $index = array_search((int)$m[1], array_column($comments, 'id'), true);
    $index !== false && $comments[$index]['user']['login'] === 'github-actions[bot]' || $fail('Not Found (HTTP 404)');
    $comments[$index]['body'] = $text;
} else {
    $fail('Not Found (HTTP 404)');
}
file_put_contents((string)getenv('FAKE_COMMENTS'), json_encode($comments));
