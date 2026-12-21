<?php

declare(strict_types=1);

use Kinetis\Persistence\ConnectionOptions;
use Kinetis\Persistence\Driver\MysqliAsyncClient;
use Revolt\EventLoop;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Throughput of MysqliAsyncClient under Fiber concurrency, against a real
 * MySQL server named by MYSQL_HOST (and the MYSQL_* variables the
 * integration tests read).
 *
 * Each scenario runs N Fibers on one warmed pool for a fixed time. A
 * Fiber runs one query, optionally burns CPU to stand in for request
 * work, optionally makes one socket round trip through the event loop
 * to stand in for the HTTP read and write, and repeats. Reported per
 * scenario: queries per second, p99 query latency (pool wait included),
 * the p99 lateness of a 1 ms timer running alongside (how long other
 * event-loop work waits), and process CPU time as a share of wall time.
 *
 * The `idle` scenario keeps one `SELECT SLEEP()` in flight with nothing
 * else to do, so its CPU share is what waiting on the server costs.
 *
 * Usage: php bench/mysqli_concurrency.php [seconds]
 */
$seconds = (float) ($argv[1] ?? 3);

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$args = [$host, getenv('MYSQL_USER') ?: 'testuser', getenv('MYSQL_PASSWORD') ?: 'testpass', getenv('MYSQL_DATABASE') ?: 'testdb', (int) (getenv('MYSQL_PORT') ?: 3306)];

$setup = new MysqliAsyncClient(...$args, options: new ConnectionOptions(maxConnections: 1));
$setup->query('DROP TABLE IF EXISTS bench_world');
$setup->query('CREATE TABLE bench_world (id INT PRIMARY KEY, randomNumber INT NOT NULL)');
$setup->query('SET SESSION cte_max_recursion_depth = 10000');
$setup->query('INSERT INTO bench_world SELECT n, n * 7 % 10000 FROM (WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < 10000) SELECT n FROM seq) AS s');
$setup->query('DROP TABLE IF EXISTS bench_fortune');
$setup->query('CREATE TABLE bench_fortune (id INT PRIMARY KEY, message VARCHAR(2048) NOT NULL)');

for ($i = 1; $i <= 12; $i++) {
    $setup->execute('INSERT INTO bench_fortune (id, message) VALUES (?, ?)', [$i, str_repeat("fortune {$i} ", 4)]);
}

$setup->close();

/**
 * @return array{float, float, float, float}
 */
function scenario(array $args, int $fibers, int $pool, float $seconds, int $burnMicroseconds, string $kind, bool $io): array
{
    $db = new MysqliAsyncClient(...$args, options: new ConnectionOptions(maxConnections: $pool));
    $db->warmUp();

    $latencies = [];
    $lateness = [];
    $deadline = hrtime(true) + (int) ($seconds * 1e9);
    $expected = hrtime(true) + 1_000_000;
    $timer = EventLoop::repeat(0.001, static function () use (&$lateness, &$expected): void {
        $now = hrtime(true);
        $lateness[] = max(0, $now - $expected) / 1000;
        $expected = $now + 1_000_000;
    });

    $task = static function () use ($db, $deadline, $burnMicroseconds, $kind, $io, &$latencies): void {
        [$writer, $reader] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($reader, false);

        while (hrtime(true) < $deadline) {
            $start = hrtime(true);

            $result = match ($kind) {
                'db' => $db->execute('SELECT id, randomNumber FROM bench_world WHERE id = ?', [random_int(1, 10000)]),
                'fortunes' => $db->query('SELECT id, message FROM bench_fortune'),
                'idle' => $db->query('SELECT SLEEP(0.05) AS s'),
            };
            $rows = [];

            while (($row = $result->fetchRow()) !== null) {
                $rows[] = $row;
            }

            $latencies[] = (hrtime(true) - $start) / 1000;

            if ($rows === []) {
                throw new RuntimeException('Empty result');
            }

            if ($io) {
                // One socket round trip through the event loop, standing in
                // for the HTTP read and write around each request.
                fwrite($writer, 'x');
                $suspension = EventLoop::getSuspension();
                EventLoop::onReadable($reader, static function (string $id, $stream) use ($suspension): void {
                    EventLoop::cancel($id);
                    fread($stream, 1);
                    $suspension->resume();
                });
                $suspension->suspend();
            }

            if ($burnMicroseconds > 0) {
                $until = hrtime(true) + $burnMicroseconds * 1000;

                while (hrtime(true) < $until) {
                    // Request work.
                }
            }
        }
    };

    $before = getrusage();
    $wallStart = hrtime(true);

    for ($i = 0; $i < $fibers; $i++) {
        (new Fiber($task))->start();
    }

    EventLoop::unreference($timer);
    EventLoop::run();
    EventLoop::cancel($timer);

    $wall = (hrtime(true) - $wallStart) / 1e9;
    $after = getrusage();
    $cpu = ($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1e6
        + ($after['ru_stime.tv_sec'] - $before['ru_stime.tv_sec']) + ($after['ru_stime.tv_usec'] - $before['ru_stime.tv_usec']) / 1e6;
    $db->close();

    sort($latencies);
    sort($lateness);

    return [
        count($latencies) / $wall,
        $latencies[(int) (count($latencies) * 0.99)] ?? 0.0,
        $lateness === [] ? 0.0 : $lateness[(int) (count($lateness) * 0.99)],
        $cpu / $wall * 100,
    ];
}

$scenarios = [
    ['db', 16, 16, 0, false],
    ['db', 32, 16, 0, false],
    ['db', 64, 16, 0, false],
    ['db', 256, 16, 0, false],
    ['db', 256, 256, 0, false],
    ['db', 16, 16, 50, false],
    ['db', 256, 16, 50, false],
    ['db', 16, 16, 0, true],
    ['db', 64, 16, 0, true],
    ['db', 256, 16, 0, true],
    ['fortunes', 16, 16, 0, false],
    ['fortunes', 256, 16, 0, false],
    ['idle', 1, 1, 0, false],
];

printf("%-9s %5s %5s %6s %3s %12s %12s %14s %6s\n", 'query', 'N', 'pool', 'burn', 'io', 'queries/s', 'p99 us', 'timer p99 us', 'cpu%');

foreach ($scenarios as [$kind, $fibers, $pool, $burn, $io]) {
    [$qps, $p99, $timerP99, $cpu] = scenario($args, $fibers, $pool, $seconds, $burn, $kind, $io);
    printf("%-9s %5d %5d %6d %3s %12.0f %12.0f %14.0f %6.1f\n", $kind, $fibers, $pool, $burn, $io ? 'yes' : 'no', $qps, $p99, $timerP99, $cpu);
}
