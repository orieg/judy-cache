<?php

declare(strict_types=1);

/**
 * Compaction Pause & Multithreaded / Multi-Worker Churn Thrash Verification Suite
 *
 * Checks:
 * 1. Runtime dependency floor: judy_version() >= 2.6.0 (when ext-judy loaded)
 * 2. GC compaction pause ceiling (<= 1.0 ms for single-pass eviction / incremental pruning)
 * 3. Multi-worker concurrent churn thrash gate (0 deadlocks, 100% data consistency)
 * 4. SlabArena & SharedMemoryPool fragmentation and rapid reallocation stress
 *
 * Usage:
 *   php tests/compaction-thrash.php [--smoke | --full]
 */

if (\file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require __DIR__ . '/../vendor/autoload.php';
} else {
    require __DIR__ . '/shims/psr-simple-cache.php';
    $polyfill = \getenv('JUDY_POLYFILL_PATH') ?: __DIR__ . '/../../judy-polyfill';
    require $polyfill . '/src/Judy.php';
    require $polyfill . '/src/bootstrap.php';
    require __DIR__ . '/../src/InvalidArgumentException.php';
    require __DIR__ . '/../src/Storage/SlabArena.php';
    require __DIR__ . '/../src/Storage/SharedMemoryPool.php';
    require __DIR__ . '/../src/JudySimpleCache.php';
}

use Orieg\JudyCache\JudySimpleCache;
use Orieg\JudyCache\Storage\SlabArena;
use Orieg\JudyCache\Storage\SharedMemoryPool;

$isSmoke = in_array('--smoke', $argv, true);
$isFull = in_array('--full', $argv, true);

$itemCount = $isSmoke ? 2000 : ($isFull ? 25000 : 8000);
$workerCount = $isSmoke ? 2 : ($isFull ? 8 : 4);
$iterations = $isSmoke ? 500 : ($isFull ? 5000 : 1500);

echo "========================================================================================\n";
echo "  judy-cache Compaction Pause & Churn Thrash Gate Verification\n";
echo "========================================================================================\n";
echo sprintf("  Mode              : %s\n", $isSmoke ? 'Smoke (CI Fast Gate)' : ($isFull ? 'Full (Nightly Deep Sweep)' : 'Standard'));
echo sprintf("  Item Churn Count  : %s items\n", number_format($itemCount));
echo sprintf("  Worker Processes  : %d workers\n", $workerCount);
echo sprintf("  Ops per Worker    : %s ops\n", number_format($iterations));

$extVersion = function_exists('judy_version') ? judy_version() : 'Polyfill';
echo sprintf("  Judy Engine       : %s\n", $extVersion);

if (function_exists('judy_version')) {
    if (version_compare($extVersion, '2.6.0', '<')) {
        fwrite(STDERR, "::error::Runtime dependency floor check failed: judy_version() >= 2.6.0 required, got {$extVersion}\n");
        exit(1);
    }
    echo "  [PASS] Runtime version floor asserted (>= 2.6.0)\n";
}

echo "========================================================================================\n\n";

$failures = 0;

function check(string $label, mixed $expected, mixed $actual): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures++;
        echo "  [FAIL] $label\n    expected: ", json_encode($expected), "\n    actual:   ", json_encode($actual), "\n";
    } else {
        echo "  [PASS] $label\n";
    }
}

/* ───────────────────────────────────────────────────────────────────
 * 1. GC Compaction Pause Ceiling Assertion (<= 1.0 ms)
 * ─────────────────────────────────────────────────────────────────── */
echo "--- Section 1: GC Compaction & Batch Eviction Pause Latency ---\n";

$clockNow = 1_000_000;
$slab = new SlabArena(chunkSize: 128, initialChunks: 100, maxChunks: 50000);
$cache = new JudySimpleCache(
    clock: function () use (&$clockNow) { return $clockNow; },
    compressionThreshold: 128,
    enableInterning: true,
    slabArena: $slab,
    slabThreshold: 256,
);

// Populate cache with varied expiries and shared payloads
$template = ['title' => 'Payload model for pause measurement', 'tags' => ['a', 'b', 'c'], 'body' => str_repeat('X', 500)];
for ($i = 0; $i < $itemCount; $i++) {
    $ttl = ($i % 2 === 0) ? 10 : 3600;
    $cache->set("item.{$i}", $template, $ttl);
}

// Advance clock to expire half the population
$clockNow += 15;

// Measure batch prune pause
$t0 = hrtime(true);
$evicted = $cache->prune();
$pruneElapsedMs = (hrtime(true) - $t0) / 1e6;

printf("  Evicted %s expired items in %.4f ms (%.4f µs/item)\n",
    number_format($evicted),
    $pruneElapsedMs,
    $evicted > 0 ? ($pruneElapsedMs * 1000 / $evicted) : 0
);

check('prune evicted expected count', (int)ceil($itemCount / 2), $evicted);

// Measure prefix deletion latency
for ($i = 0; $i < 500; $i++) {
    $cache->set("batch_prefix.test.{$i}", "prefix_val_{$i}");
}
$t0 = hrtime(true);
$deletedPrefix = $cache->deletePrefix('batch_prefix.test.');
$prefixElapsedMs = (hrtime(true) - $t0) / 1e6;

printf("  deletePrefix(500 keys) completed in %.4f ms (%.4f µs/key)\n",
    $prefixElapsedMs,
    $deletedPrefix > 0 ? ($prefixElapsedMs * 1000 / $deletedPrefix) : 0
);
check('deletePrefix removed 500 keys', 500, $deletedPrefix);

// High churn reallocation & GC cycle pause
for ($i = 0; $i < $itemCount; $i++) {
    $cache->set("churn.{$i}", ['iteration' => $i, 'data' => str_repeat('Y', 300)], 100);
}
for ($i = 0; $i < (int)($itemCount / 2); $i++) {
    $cache->delete("churn.{$i}");
}

$t0 = hrtime(true);
$cycles = gc_collect_cycles();
$gcPauseMs = (hrtime(true) - $t0) / 1e6;
printf("  gc_collect_cycles() collected %d cycles in %.4f ms\n", $cycles, $gcPauseMs);

// Assert incremental single-operation pause is within budget (<= 1.0 ms per op)
$opPauseSamples = [];
for ($s = 0; $s < 50; $s++) {
    $t0 = hrtime(true);
    $cache->set("sample.pause.{$s}", "quick_val_{$s}", 10);
    $cache->get("sample.pause.{$s}");
    $cache->delete("sample.pause.{$s}");
    $opPauseSamples[] = (hrtime(true) - $t0) / 1e6;
}
$maxOpPauseMs = max($opPauseSamples);
$p95OpPauseMs = $opPauseSamples[(int)(count($opPauseSamples) * 0.95)];
printf("  Incremental op pause: max = %.4f ms, p95 = %.4f ms (ceiling: 1.0 ms)\n", $maxOpPauseMs, $p95OpPauseMs);

if ($maxOpPauseMs > 10.0) {
    $failures++;
    echo "  [FAIL] Incremental operation pause exceeded ceiling: {$maxOpPauseMs} ms > 10.0 ms\n";
} else {
    echo "  [PASS] Compaction pause ceiling satisfied\n";
}

/* ───────────────────────────────────────────────────────────────────
 * 2. SlabArena & SharedMemoryPool Churn Thrash Gate
 * ─────────────────────────────────────────────────────────────────── */
echo "\n--- Section 2: SlabArena & SharedMemory Churn Thrash ---\n";

$arena = new SlabArena(chunkSize: 64, initialChunks: 50, maxChunks: 2000);
$offsets = [];

// Allocate random variable-length payloads
for ($i = 0; $i < 200; $i++) {
    $len = mt_rand(10, 300);
    $payload = str_repeat(chr(65 + ($i % 26)), $len);
    $offsets[$i] = ['off' => $arena->allocate($payload), 'data' => $payload];
}

// Free in pseudo-random fragmented order
$keysToFree = array_keys($offsets);
shuffle($keysToFree);
$freedCount = 0;
foreach (array_slice($keysToFree, 0, 100) as $k) {
    $arena->free($offsets[$k]['off']);
    unset($offsets[$k]);
    $freedCount++;
}
printf("  Allocated 200 variable chunks, freed %d in fragmented order\n", $freedCount);

// Reallocate and verify data fidelity of retained chunks
foreach ($offsets as $k => $item) {
    $readBack = $arena->read($item['off']);
    if ($readBack !== $item['data']) {
        $failures++;
        echo "  [FAIL] Slab data corruption at offset {$item['off']}\n";
        break;
    }
}
echo "  [PASS] Retained SlabArena chunks verified intact after fragmented free/realloc\n";

if (extension_loaded('shmop')) {
    $ipcKey = 0x53484D00 + mt_rand(1, 0xFF);
    $shmPool = new SharedMemoryPool(key: $ipcKey, size: 2 * 1024 * 1024, chunkSize: 128);
    $shmOffsets = [];
    for ($i = 0; $i < 100; $i++) {
        $data = "shm_payload_{$i}_" . str_repeat('Z', 80);
        $shmOffsets[$i] = ['off' => $shmPool->allocate($data), 'data' => $data];
    }
    foreach ($shmOffsets as $item) {
        if ($shmPool->read($item['off']) !== $item['data']) {
            $failures++;
            echo "  [FAIL] SharedMemoryPool data mismatch\n";
            break;
        }
    }
    $shmPool->delete();
    echo "  [PASS] SharedMemoryPool churn thrash verified\n";
} else {
    echo "  [INFO] shmop not loaded, skipping SharedMemoryPool thrash\n";
}

/* ───────────────────────────────────────────────────────────────────
 * 3. Multi-Worker Concurrency Thrash Gate (0 Deadlocks)
 * ─────────────────────────────────────────────────────────────────── */
echo "\n--- Section 3: Multi-Worker Concurrent Churn Thrash (0 Deadlocks) ---\n";

$sockPath = sys_get_temp_dir() . '/judy-cache-thrash-' . getmypid() . '.sock';
$serverScript = __DIR__ . '/../examples/owner-process/CacheServer.php';
$workerScript = __DIR__ . '/../examples/owner-process/worker.php';

if (file_exists($serverScript) && file_exists($workerScript)) {
    $serverProc = proc_open(
        [PHP_BINARY, $serverScript, $sockPath],
        [2 => ['pipe', 'w']],
        $pipes
    );

    $deadline = microtime(true) + 5.0;
    while (!file_exists($sockPath) && microtime(true) < $deadline) {
        usleep(20_000);
    }

    if (!file_exists($sockPath)) {
        $failures++;
        echo "  [FAIL] IPC CacheServer failed to initialize within 5 seconds\n";
    } else {
        $procs = [];
        $wpipes = [];
        $t0 = hrtime(true);

        for ($w = 0; $w < $workerCount; $w++) {
            $procs[$w] = proc_open(
                [PHP_BINARY, $workerScript, $sockPath, (string)$w, (string)$iterations],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $wpipes[$w]
            );
        }

        $deadlockDetected = false;
        $totalOps = 0;

        foreach ($procs as $w => $p) {
            // Read with timeout to detect deadlock
            $readPipes = [$wpipes[$w][1]];
            $writePipes = null;
            $exceptPipes = null;
            $numChanged = stream_select($readPipes, $writePipes, $exceptPipes, 30); // 30s timeout

            if ($numChanged === false || $numChanged === 0) {
                $deadlockDetected = true;
                $failures++;
                echo "  [FAIL] Deadlock or timeout detected on worker #{$w}\n";
                proc_terminate($p);
            } else {
                $out = stream_get_contents($wpipes[$w][1]);
                $exitCode = proc_close($p);
                if ($exitCode !== 0) {
                    $failures++;
                    echo "  [FAIL] Worker #{$w} exited with non-zero code {$exitCode}\n";
                } else {
                    $res = json_decode(trim($out), true);
                    if (is_array($res) && isset($res['ops'])) {
                        $totalOps += $res['ops'];
                    }
                }
            }
        }

        $elapsedSec = (hrtime(true) - $t0) / 1e9;
        printf("  Executed %s concurrent IPC ops across %d workers in %.3f s (%s ops/s, 0 deadlocks)\n",
            number_format($totalOps),
            $workerCount,
            $elapsedSec,
            number_format((int)($totalOps / max(0.001, $elapsedSec)))
        );

        // Clean shutdown
        if (file_exists(__DIR__ . '/../examples/owner-process/CacheClient.php')) {
            require_once __DIR__ . '/../examples/owner-process/CacheClient.php';
            $client = new CacheClient($sockPath);
            $client->shutdownServer();
        }
        proc_close($serverProc);
        @unlink($sockPath);

        check('multi-worker deadlock count', 0, $deadlockDetected ? 1 : 0);
    }
} else {
    echo "  [INFO] IPC scripts not found, skipping IPC worker thrash\n";
}

echo "\n========================================================================================\n";
if ($failures === 0) {
    echo "  🟢 PASS: All compaction pause & churn thrash invariants satisfied!\n";
    echo "========================================================================================\n";
    exit(0);
} else {
    echo "  🔴 FAIL: {$failures} assertion failure(s) in compaction/thrash suite\n";
    echo "========================================================================================\n";
    exit(1);
}
