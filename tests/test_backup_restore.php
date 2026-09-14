#!/usr/bin/env php
<?php

/**
 * Test script for BackupCommand and RestoreCommand.
 *
 * Verifies the round trip end-to-end on a throwaway database:
 *  1. Backup writes one gzipped JSON-lines file per settled day, spanning
 *     both the hot table and an archived shard, and registers each file
 *  2. Files hold exactly the day's rows; days already in storage are skipped
 *  3. --days paces a backfill
 *  4. Restore into an empty database reproduces every stored column
 *     byte-for-byte, generated columns work on restored rows, and a second
 *     restore inserts nothing
 *  5. --since/--until select a subset of days
 */

require_once __DIR__ . '/../vendor/autoload.php';

use SolarWinds\Commands\ArchiveCommand;
use SolarWinds\Commands\BackupCommand;
use SolarWinds\Commands\RestoreCommand;
use SolarWinds\Services\ConfigurationService;
use SolarWinds\Services\DatabaseService;
use SolarWinds\Services\LockService;
use SolarWinds\Services\LogQueryService;
use Symfony\Component\Console\Tester\CommandTester;

$testDir = '/tmp/solarwinds-backup-test-' . uniqid();
foreach (['', '/storage', '/shards', '/restore-storage'] as $sub) {
  mkdir("$testDir$sub", 0755, TRUE);
}
$mainDbPath = "$testDir/main.db";
$storageDir = "$testDir/storage";
$shardDir = "$testDir/shards";
$restoreDbPath = "$testDir/restored.db";

echo "Test dir: $testDir\n\n";

$failures = 0;
$assert = function(string $name, bool $cond, string $detail = '') use (&$failures): void {
  echo ($cond ? "✅ PASS: " : "❌ FAIL: ") . $name . "\n";
  if ($detail !== '') {
    echo "   $detail\n";
  }
  if (!$cond) {
    $failures++;
  }
};

/**
 * Mock configuration pointing every path at the test directory.
 */
$makeConfig = function(string $dbPath) use ($storageDir, $shardDir): ConfigurationService {
  return new class($dbPath, $storageDir, $shardDir) extends ConfigurationService {
    /**
     * Capture the paths for this mock.
     */
    public function __construct(protected string $dbPath, protected string $storage, protected string $shards) {
    }

    /**
     * Return the test database path.
     */
    public function getDatabasePath(): string {
      return $this->dbPath;
    }

    /**
     * Return a fixed retention window for testing.
     */
    public function getApiRetentionLimit(): int {
      return 14 * 86400;
    }

    /**
     * Backup enabled, pointing at the test storage, two-day settle.
     */
    public function getBackupConfig(): array {
      return ['enabled' => TRUE, 'storage' => $this->storage, 'settle_days' => 2];
    }

    /**
     * Archive enabled with monthly shards in the test shard directory.
     */
    public function getArchiveConfig(): array {
      return [
        'enabled' => TRUE,
        'local_keep_days' => 60,
        'longterm_storage' => $this->shards,
        'shard_period' => 'monthly',
        'include_in_queries' => FALSE,
        'fail_on_unavailable' => TRUE,
      ];
    }
  };
};

/**
 * Build a command with the mocked services injected.
 */
$makeCommand = function(string $class, ConfigurationService $config, DatabaseService $db) {
  return new class($class, $config, $db) extends \Symfony\Component\Console\Command\Command {
    /**
     * Wrap the real command, then swap in the mocked services.
     */
    public function __construct(string $class, ConfigurationService $config, DatabaseService $db) {
      parent::__construct('wrapper');
      $this->inner = new $class();
      $r = new ReflectionObject($this->inner);
      $set = function(string $prop, $value) use ($r): void {
        if ($r->hasProperty($prop)) {
          $p = $r->getProperty($prop);
          $p->setValue($this->inner, $value);
        }
      };
      $set('config', $config);
      $set('database', $db);
      $set('logQuery', new LogQueryService($db));
      $set('lock', new LockService($config));
    }

    public \Symfony\Component\Console\Command\Command $inner;
  };
};

$config = $makeConfig($mainDbPath);
$db = new DatabaseService($config);
// Production databases carry the generated columns; exercise that shape.
$db->migrateSchema();

// Three UTC days ~100 days back (will be archived) and two ~10 days back
// (hot, settled), plus one yesterday (not settled: must be left alone).
$now = time();
$day = fn(int $daysAgo): int => ($now - $daysAgo * 86400) - (($now - $daysAgo * 86400) % 86400);
$rowsByDay = [
  gmdate('Y-m-d', $day(100)) => 3,
  gmdate('Y-m-d', $day(99)) => 2,
  gmdate('Y-m-d', $day(98)) => 4,
  gmdate('Y-m-d', $day(10)) => 5,
  gmdate('Y-m-d', $day(9)) => 1,
];
$logs = [];
$n = 0;
foreach ([100, 99, 98, 10, 9, 1] as $daysAgo) {
  $count = $rowsByDay[gmdate('Y-m-d', $day($daysAgo))] ?? 2;
  for ($i = 0; $i < $count; $i++) {
    $t = $day($daysAgo) + 3600 * ($i + 1) + $i;
    $iso = gmdate('Y-m-d\TH:i:s\Z', $t);
    $logs[] = [
      'id' => 'log-' . (++$n),
      'time' => $iso,
      'message' => json_encode([
        'client_ip' => "10.0.0.$i",
        'req_uri' => "/path/$i?x=1&y=ü",
        'req_method' => 'GET',
        'resp_status' => 200 + $i,
        'req_user_agent' => 'TestAgent/1.0 "quoted"',
        'orig_host' => 'example.com',
        'cache_status' => 'HIT',
        'tls_client_ja3_md5' => sprintf('%032x', $n),
        'time' => $iso,
      ]),
    ];
  }
}
$db->insertLogs($logs);
$totalRows = count($logs);
echo "Inserted $totalRows logs across " . count($rowsByDay) . " settled days plus 2 unsettled\n\n";

// Move the ~100-day-old rows into a shard so backup has to span the archive.
$archive = $makeCommand(ArchiveCommand::class, $config, $db);
(new CommandTester($archive->inner))->execute([]);
$hotCount = (int) $db->query('SELECT COUNT(*) FROM logs')->fetchColumn();
$assert('archive moved the old days out of the hot table', $hotCount === $totalRows - 9, "hot rows: $hotCount");
echo "\n";

// === Test 1: backup writes every settled day, including archived ones ===
echo "=== Test 1: Backup ===\n";
$backup = $makeCommand(BackupCommand::class, $config, $db);
$tester = new CommandTester($backup->inner);
$exit = $tester->execute([]);
$assert('backup exits 0', $exit === 0, $exit !== 0 ? $tester->getDisplay() : '');
$files = glob("$storageDir/logs-*.jsonl.gz");
sort($files);
$assert('one file per settled day (' . count($rowsByDay) . ')', count($files) === count($rowsByDay),
  'got ' . count($files) . ': ' . implode(', ', array_map('basename', $files)));
$assert('unsettled yesterday not written', !is_file("$storageDir/logs-" . gmdate('Y-m-d', $day(1)) . '.jsonl.gz'));

$lineCounts = [];
foreach ($files as $f) {
  preg_match('/logs-(\d{4}-\d{2}-\d{2})/', $f, $m);
  $gz = gzopen($f, 'rb');
  $c = 0;
  while (($line = gzgets($gz)) !== FALSE) {
    if (trim($line) !== '') {
      $c++;
    }
  }
  gzclose($gz);
  $lineCounts[$m[1]] = $c;
}
$assert('each file holds exactly that day\'s rows', $lineCounts === $rowsByDay,
  'files=' . json_encode($lineCounts) . ' expected=' . json_encode($rowsByDay));
$registry = (int) $db->query('SELECT COUNT(*) FROM backup_files')->fetchColumn();
$assert('backup_files registry has one row per file', $registry === count($files), "got $registry");
$registryRows = (int) $db->query('SELECT SUM(record_count) FROM backup_files')->fetchColumn();
$assert('registry row counts sum to the settled rows', $registryRows === array_sum($rowsByDay), "got $registryRows");
echo "\n";

// === Test 2: re-running skips existing files ===
echo "=== Test 2: Idempotency ===\n";
$tester2 = new CommandTester($backup->inner);
$tester2->execute(['--json' => TRUE]);
$out = json_decode($tester2->getDisplay(), TRUE);
$assert('second backup writes nothing', empty($out['results']), json_encode($out['results'] ?? NULL));
$assert('second backup reports all days as already in storage', ($out['skipped_existing'] ?? -1) === count($rowsByDay));
echo "\n";

// === Test 3: --days paces the backfill ===
echo "=== Test 3: --days pacing ===\n";
foreach ($files as $f) {
  unlink($f);
}
$tester3 = new CommandTester($backup->inner);
$tester3->execute(['--days' => '2']);
$paced = glob("$storageDir/logs-*.jsonl.gz");
$assert('--days=2 writes exactly two files', count($paced) === 2, 'got ' . count($paced));
(new CommandTester($backup->inner))->execute([]);
$files = glob("$storageDir/logs-*.jsonl.gz");
sort($files);
$assert('follow-up run completes the rest', count($files) === count($rowsByDay));
echo "\n";

// === Test 4: restore into an empty database reproduces the rows ===
echo "=== Test 4: Restore ===\n";
$restoreConfig = $makeConfig($restoreDbPath);
$restoreDb = new DatabaseService($restoreConfig);
$restoreDb->migrateSchema();
$restore = $makeCommand(RestoreCommand::class, $restoreConfig, $restoreDb);
$tester4 = new CommandTester($restore->inner);
$exit4 = $tester4->execute(['--from' => $storageDir]);
$assert('restore exits 0', $exit4 === 0, $exit4 !== 0 ? $tester4->getDisplay() : '');
$restoredCount = (int) $restoreDb->query('SELECT COUNT(*) FROM logs')->fetchColumn();
$assert('restored row count equals settled rows', $restoredCount === array_sum($rowsByDay), "got $restoredCount");

// Compare every stored column of every settled row, sourced from the
// archive-aware view of the original (hot + shard) against the restore.
$columns = implode(', ', $db->getLogsStoredColumns());
$original = [];
(new LogQueryService($db))->streamLogs(0, $day(2), function (array $row) use (&$original): void {
  $original[$row['id']] = $row;
});
$restored = [];
foreach ($restoreDb->query("SELECT $columns FROM logs ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
  $restored[$row['id']] = $row;
}
ksort($original);
ksort($restored);
$assert('every stored column of every row is identical after restore', $original === $restored,
  $original === $restored ? '' : 'first diff: ' . json_encode(array_diff_assoc($original[array_key_first($original)] ?? [], $restored[array_key_first($original)] ?? [])));
$ja3 = (int) $restoreDb->query("SELECT COUNT(*) FROM logs WHERE ja3_md5 IS NOT NULL")->fetchColumn();
$assert('generated columns work on restored rows (ja3_md5)', $ja3 === array_sum($rowsByDay), "got $ja3");

$tester5 = new CommandTester($restore->inner);
$tester5->execute(['--from' => $storageDir, '--json' => TRUE]);
$out5 = json_decode($tester5->getDisplay(), TRUE);
$reinserted = array_sum(array_column($out5['results'] ?? [], 'rows_inserted'));
$assert('second restore inserts nothing', $reinserted === 0, "got $reinserted");
echo "\n";

// === Test 5: --since/--until subset ===
echo "=== Test 5: Date range ===\n";
$subsetConfig = $makeConfig("$testDir/subset.db");
$subsetDb = new DatabaseService($subsetConfig);
$subset = $makeCommand(RestoreCommand::class, $subsetConfig, $subsetDb);
$firstDay = array_key_first($rowsByDay);
(new CommandTester($subset->inner))->execute(['--from' => $storageDir, '--since' => $firstDay, '--until' => $firstDay]);
$subsetCount = (int) $subsetDb->query('SELECT COUNT(*) FROM logs')->fetchColumn();
$assert("--since/--until restores only $firstDay", $subsetCount === $rowsByDay[$firstDay], "got $subsetCount");
echo "\n";

// === Cleanup ===
echo "=== Cleanup ===\n";
$db = $restoreDb = $subsetDb = NULL;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
  $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($testDir);
echo "Removed test dir.\n";

echo "\n=== backup/restore tests complete ===\n";
exit($failures === 0 ? 0 : 1);
