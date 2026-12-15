<?php
declare(strict_types=1);

// Standalone PHP CLI test. All keys live under a unique temporary root.
namespace app\service;

use RuntimeException;

require_once __DIR__ . '/../app/service/CloudToken.php';

function root_path(): string
{
    global $root;
    return $root;
}

// Simulate storage failures and make the first-write race deterministic.
function fwrite($file, string $data): int|false
{
    global $mode;
    if ($mode === 'worker') {
        usleep(50000);
    }
    return \fwrite($file, $mode === 'short-write' ? substr($data, 0, 8) : $data);
}

function rename(string $from, string $to): bool
{
    global $mode;
    return $mode !== 'rename-failure' && \rename($from, $to);
}

$worker = ($argv[1] ?? '') === '--worker';
$id = $worker ? ($argv[2] ?? '') : bin2hex(random_bytes(16));
if (!preg_match('/^[0-9a-f]{32}$/D', $id)) {
    throw new RuntimeException('Invalid temporary test ID');
}
$root = sys_get_temp_dir() . '/azpanel-key-test-' . $id . '/';
$dir = $root . 'storage';
$key = $dir . '/cloud-token.key';
$owner = 'linode:1';
if ($worker) {
    $mode = 'worker';
    echo "ready\n";
    if (fgets(STDIN) !== "start\n") {
        exit(1);
    }
    echo CloudToken::seal('test-token', $owner);
    exit;
}

$checks = 0;
function check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

function rejects(callable $attempt): void
{
    global $checks;
    try {
        $attempt();
    } catch (RuntimeException) {
        ++$checks;
        return;
    }
    throw new RuntimeException('Expected storage error');
}

if (!mkdir($root, 0700, true)) {
    throw new RuntimeException('Temporary workspace unavailable');
}
$workers = [];
try {
    foreach (['short-write', 'rename-failure'] as $mode) {
        rejects(fn () => CloudToken::seal('test-token', $owner));
        check(is_dir($dir) && (fileperms($dir) & 0777) === 0700, 'Create missing key directory privately');
        check(!file_exists($key), 'Failed writes must not publish the key');
        check(!array_diff(scandir($dir), ['.', '..', 'cloud-token.key.lock']), 'Temporary key leaked');
    }
    $mode = 'normal';
    for ($i = 0; $i < 12; $i++) {
        $proc = proc_open([PHP_BINARY, __FILE__, '--worker', $id], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
        if (!$proc) {
            throw new RuntimeException('Unable to start PHP worker');
        }
        $workers[] = [$proc, $pipes[0], $pipes[1]];
    }
    foreach ($workers as [, , $out]) {
        check(fgets($out) === "ready\n", 'Worker failed to start');
    }
    foreach ($workers as [, $in]) {
        \fwrite($in, "start\n");
        fclose($in);
    }
    foreach ($workers as [$proc, , $out]) {
        $cipher = stream_get_contents($out);
        fclose($out);
        check(proc_close($proc) === 0 && str_starts_with($cipher, 'enc:v1:'), 'Concurrent seal failed');
        check(CloudToken::open($cipher, $owner) === 'test-token', 'Keys diverged during first use');
    }
    check(filesize($key) === 32 && (fileperms($key) & 0777) === 0600, 'Invalid key size or permissions');
    check(!array_diff(scandir($dir), ['.', '..', 'cloud-token.key', 'cloud-token.key.lock']), 'Temporary key leaked');
    unlink($key);
    rejects(fn () => CloudToken::open($cipher, $owner));
    check(!file_exists($key), 'Decryption created a replacement key');
    foreach (['', 'partial', random_bytes(33)] as $broken) {
        file_put_contents($key, $broken);
        rejects(fn () => CloudToken::seal('test-token', $owner));
        rejects(fn () => CloudToken::open($cipher, $owner));
        check(file_get_contents($key) === $broken, 'A damaged key was overwritten');
    }
    echo "CloudToken: $checks checks passed (12 concurrent writers)\n";
} finally {
    foreach ($workers as [$proc]) {
        if (is_resource($proc)) {
            proc_terminate($proc);
            proc_close($proc);
        }
    }
    foreach (glob($key . '*') as $file) {
        unlink($file);
    }
    rmdir($dir);
    rmdir($root);
}
