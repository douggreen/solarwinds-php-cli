#!/usr/bin/env php
<?php

/**
 * Test script for ArchiveCommand
 *
 * Verifies the archive pipeline end-to-end:
 *  1. Logs spanning multiple months are spread to monthly shard files
 *  2. Main DB has the archived rows removed
 *  3. archive_files registry has correct entries
 *  4. Shards are readable and contain the right data
 *  5. Re-running archive is idempotent (INSERT OR IGNORE handles duplicates)
 */

require_once __DIR__ . '/../vendor/autoload.php';

use SolarWinds\Services\ConfigurationService;
use SolarWinds\Services\DatabaseService;
use SolarWinds\Services\LockService;
use SolarWinds\Commands\ArchiveCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Style\SymfonyStyle;

$testDir = '/tmp/solarwinds-archive-test-' . uniqid();
mkdir($testDir, 0755, TRUE);
$testDbPath = "$testDir/main.db";
$storageDir = "$testDir/storage";
mkdir($storageDir, 0755, TRUE);

echo "Test dir: $testDir\n\n";

// Mock config with archive enabled and pointing at our temp storage.
$mockConfig = new class($testDbPath, $storageDir) extends ConfigurationService {
  protected string $testDbPath;
  protected string $storageDir;

  /**
   * Capture the test database path and archive storage directory.
   */
  public function __construct(string $testDbPath, string $storageDir) {
    $this->testDbPath = $testDbPath;
    $this->storageDir = $storageDir;
  }

  /**
   * Return the test database path.
   */
  public function getDatabasePath(): string {
    return $this->testDbPath;
  }

  /**
   * Return a fixed retention window for testing.
   */
  public function getApiRetentionLimit(): int {
    return 14 * 86400;
  }

  /**
   * Shard period for this mock (set by the test).
   *
   * @var string
   */
  public string $shardPeriod = 'monthly';

  /**
   * Return archive config enabled and pointing at the test storage dir.
   */
  public function getArchiveConfig(): array {
    return [
      'enabled' => TRUE,
      'local_keep_days' => 60,
      'longterm_storage' => $this->storageDir,
      'shard_period' => $this->shardPeriod,
      'include_in_queries' => FALSE,
      'fail_on_unavailable' => TRUE,
    ];
  }
};

$db = new DatabaseService($mockConfig);
// Production databases carry the VIRTUAL generated columns added by
// bin/migrate-database; a fresh DB does not. Apply them so the archive is
// exercised against the real column set (SELECT * expands generated columns).
$db->migrateSchema();

$assert = function(string $name, bool $cond, string $detail = ''): void {
  echo ($cond ? "✅ PASS: " : "❌ FAIL: ") . $name . "\n";
  if ($detail !== '') {
    echo "   $detail\n";
  }
};

// Insert ~9 test logs spanning 3 distinct months that are all OLDER than the
// 60-day cutoff. We use times anchored 120-200 days ago so they fall safely
// inside "should be archived" territory.
$now = time();
$daysAgo = function(int $d) use ($now): int { return $now - $d * 86400; };

$logs = [];
$buckets = [
  ['ts' => $daysAgo(200), 'label' => 'oldest-month'],
  ['ts' => $daysAgo(199), 'label' => 'oldest-month'],
  ['ts' => $daysAgo(198), 'label' => 'oldest-month'],
  ['ts' => $daysAgo(150), 'label' => 'middle-month'],
  ['ts' => $daysAgo(149), 'label' => 'middle-month'],
  ['ts' => $daysAgo(148), 'label' => 'middle-month'],
  ['ts' => $daysAgo(100), 'label' => 'recent-month'],
  ['ts' => $daysAgo(99),  'label' => 'recent-month'],
  ['ts' => $daysAgo(98),  'label' => 'recent-month'],
  // One log INSIDE the keep window — should NOT be archived.
  ['ts' => $daysAgo(30),  'label' => 'hot'],
];

foreach ($logs as $_) { }
foreach ($buckets as $i => $b) {
  $iso = gmdate('Y-m-d\TH:i:s\Z', $b['ts']);
  $logs[] = [
    'id' => "log-$i-{$b['ts']}",
    'time' => $iso,
    'message' => json_encode([
      'client_ip' => '1.2.3.4',
      'req_uri' => '/test',
      'time' => $iso,
    ]),
  ];
}
$result = $db->insertLogs($logs);
echo "Inserted {$result['inserted']} logs\n\n";

// === Test 1: Dry run reports work without touching anything ===
echo "=== Test 1: Dry run ===\n";
$cmd = new class($mockConfig, $db) extends ArchiveCommand {
  /**
   * Inject the mocked config and database into the command under test.
   */
  public function __construct(ConfigurationService $config, DatabaseService $database) {
    parent::__construct();
    $this->config = $config;
    $this->database = $database;
    // Lock next to the test database, not the real one, so a maintenance job
    // on the live database cannot block the test.
    $this->lock = new LockService($config);
  }
};
$app = new Application();
$app->add($cmd);
$tester = new CommandTester($cmd);
$exit = $tester->execute(['--dry-run' => TRUE]);
$assert('dry-run exits 0', $exit === 0);
$output = $tester->getDisplay();
$assert('dry-run mentions Dry run yes', strpos($output, 'Dry run') !== FALSE);
$mainCount = (int) $db->query('SELECT COUNT(*) FROM logs')->fetchColumn();
$assert('dry-run leaves all 10 logs in main', $mainCount === 10, "got $mainCount");
echo "\n";

// === Test 2: Real archive moves the old logs and leaves the hot one ===
echo "=== Test 2: Real archive ===\n";
$tester2 = new CommandTester($cmd);
$exit2 = $tester2->execute([]);
$assert('archive exits 0', $exit2 === 0);
$mainCount = (int) $db->query('SELECT COUNT(*) FROM logs')->fetchColumn();
$assert('main DB now has only the 1 hot log', $mainCount === 1, "got $mainCount");

// Calculate expected shard count from the test data — depends on calendar
// month boundaries, not on how many "buckets" the test conceptually has.
$expectedMonths = [];
foreach ($buckets as $b) {
  if ($b['label'] !== 'hot') {
    $expectedMonths[gmdate('Y-m', $b['ts'])] = TRUE;
  }
}
$expectedShardCount = count($expectedMonths);

$shardFiles = glob("$storageDir/logs-*.db");
$assert("shard files created (expected $expectedShardCount)", count($shardFiles) === $expectedShardCount,
  'got ' . count($shardFiles) . ': ' . implode(', ', array_map('basename', $shardFiles)));

$registryRows = $db->query('SELECT file_path, record_count FROM archive_files ORDER BY year_month')->fetchAll(PDO::FETCH_ASSOC);
$assert("archive_files has $expectedShardCount entries", count($registryRows) === $expectedShardCount);
$totalArchived = array_sum(array_column($registryRows, 'record_count'));
$assert('archive_files total = 9 rows moved', $totalArchived === 9, "got $totalArchived");
echo "\n";

// === Test 3: Each shard contains its month's logs and is independently readable ===
echo "=== Test 3: Shard contents ===\n";
$shardTotal = 0;
foreach ($shardFiles as $sf) {
  $pdo = new PDO("sqlite:$sf");
  $count = (int) $pdo->query('SELECT COUNT(*) FROM logs')->fetchColumn();
  $shardTotal += $count;
}
$assert('shards together contain 9 logs', $shardTotal === 9, "got $shardTotal");

// Shards must mirror main column-for-column (including generated columns) so
// the archive-spanning UNION ALL view lines up.
$columnsOf = function(PDO $pdo): array {
  return array_column($pdo->query('PRAGMA table_xinfo(logs)')->fetchAll(PDO::FETCH_ASSOC), 'name');
};
$mainColumns = $columnsOf(new PDO("sqlite:$testDbPath"));
$shardColumns = $columnsOf(new PDO("sqlite:{$shardFiles[0]}"));
$assert('shard columns match main columns (' . count($mainColumns) . ')', $shardColumns === $mainColumns,
  'main=' . count($mainColumns) . ' shard=' . count($shardColumns));
$db->exec("ATTACH DATABASE '{$shardFiles[0]}' AS chk");
$unionCount = (int) $db->query('SELECT COUNT(*) FROM (SELECT * FROM main.logs UNION ALL SELECT * FROM chk.logs)')->fetchColumn();
$db->exec('DETACH DATABASE chk');
$assert('SELECT * UNION ALL across main and shard works', $unionCount > 1, "got $unionCount");
echo "\n";

// === Test 4: Re-running archive is idempotent (no errors, no double-move) ===
echo "=== Test 4: Idempotency ===\n";
$tester3 = new CommandTester($cmd);
$exit3 = $tester3->execute([]);
$assert('second archive exits 0', $exit3 === 0);
$mainCount = (int) $db->query('SELECT COUNT(*) FROM logs')->fetchColumn();
$assert('main DB still has just 1 hot log after re-run', $mainCount === 1, "got $mainCount");
$shardFiles2 = glob("$storageDir/logs-*.db");
$assert("still $expectedShardCount shard files (no new ones)", count($shardFiles2) === $expectedShardCount);
echo "\n";

// === Test 5: Weekly shard period names shards logs-YYYY-Www.db ===
echo "=== Test 5: Weekly shard period ===\n";
$weekDir = '/tmp/solarwinds-archive-test-wk-' . uniqid();
mkdir($weekDir, 0755, TRUE);
$weekStorage = "$weekDir/storage";
mkdir($weekStorage, 0755, TRUE);
$weekDbPath = "$weekDir/main.db";
$weekConfig = clone $mockConfig;
// Point the clone at a fresh DB + storage and switch to weekly.
(function() use ($weekConfig, $weekDbPath, $weekStorage) {
  $r = new ReflectionObject($weekConfig);
  $r->getProperty('testDbPath')->setValue($weekConfig, $weekDbPath);
  $r->getProperty('storageDir')->setValue($weekConfig, $weekStorage);
})();
$weekConfig->shardPeriod = 'weekly';
$weekDb = new DatabaseService($weekConfig);
$weekDb->migrateSchema();
// Insert logs in two distinct, fully-aged ISO weeks (~120 and ~127 days ago).
$weekLogs = [];
foreach ([120, 127] as $i => $d) {
  $ts = $now - $d * 86400;
  $iso = gmdate('Y-m-d\TH:i:s\Z', $ts);
  $weekLogs[] = [
    'id' => "wk-$i",
    'time' => $iso,
    'message' => json_encode(['client_ip' => '1.2.3.4', 'req_uri' => '/x', 'time' => $iso]),
  ];
}
$weekDb->insertLogs($weekLogs);
$weekCmd = new class($weekConfig, $weekDb) extends ArchiveCommand {
  /**
   * Inject the mocked config and database into the command under test.
   */
  public function __construct(ConfigurationService $config, DatabaseService $database) {
    parent::__construct();
    $this->config = $config;
    $this->database = $database;
    // Lock next to the test database, not the real one, so a maintenance job
    // on the live database cannot block the test.
    $this->lock = new LockService($config);
  }
};
(new CommandTester($weekCmd))->execute([]);
$weekShards = glob("$weekStorage/logs-*-W*.db");
$assert('weekly shards named logs-YYYY-Www.db', count($weekShards) === 2,
  'got ' . count($weekShards) . ': ' . implode(', ', array_map('basename', $weekShards)));
$weekMain = (int) $weekDb->query('SELECT COUNT(*) FROM logs')->fetchColumn();
$assert('weekly archive emptied main', $weekMain === 0, "got $weekMain");
echo "\n";

// === Test 6: A period failure surfaces as a non-zero exit via exception ===
echo "=== Test 6: Period failure is fatal ===\n";
$failDir = '/tmp/solarwinds-archive-test-fail-' . uniqid();
mkdir("$failDir/storage", 0755, TRUE);
$failConfig = clone $mockConfig;
(function() use ($failConfig, $failDir) {
  $r = new ReflectionObject($failConfig);
  $r->getProperty('testDbPath')->setValue($failConfig, "$failDir/main.db");
  $r->getProperty('storageDir')->setValue($failConfig, "$failDir/storage");
})();
$failDb = new DatabaseService($failConfig);
$failDb->insertLogs([[
  'id' => 'fail-1',
  'time' => gmdate('Y-m-d\TH:i:s\Z', $now - 120 * 86400),
  'message' => json_encode(['client_ip' => '1.2.3.4', 'req_uri' => '/x']),
]]);
$failCmd = new class($failConfig, $failDb) extends ArchiveCommand {
  /**
   * Inject the mocked config and database into the command under test.
   */
  public function __construct(ConfigurationService $config, DatabaseService $database) {
    parent::__construct();
    $this->config = $config;
    $this->database = $database;
    // Lock next to the test database, not the real one, so a maintenance job
    // on the live database cannot block the test.
    $this->lock = new LockService($config);
  }

  /**
   * Simulate a period that cannot be archived (e.g. storage copy failed).
   */
  protected function archivePeriod(array $bucket, string $storage, bool $dryRun, SymfonyStyle $io, bool $jsonMode): array {
    return ['key' => $bucket['key'], 'status' => 'error', 'rows_moved' => 0, 'error' => 'simulated copy failure'];
  }
};
$threw = NULL;
try {
  (new CommandTester($failCmd))->execute([]);
}
catch (RuntimeException $e) {
  $threw = $e->getMessage();
}
$assert('period failure throws (non-zero exit under cron)', $threw !== NULL);
$assert('exception names the period and the cause', $threw !== NULL && str_contains($threw, 'simulated copy failure'), (string) $threw);
$failMain = (int) $failDb->query('SELECT COUNT(*) FROM logs')->fetchColumn();
$assert('nothing deleted when the period failed', $failMain === 1, "got $failMain");
echo "\n";

// === Test 7: VACUUM is skipped when the disk lacks twice the DB size ===
echo "=== Test 7: VACUUM guard ===\n";
$lowDir = '/tmp/solarwinds-archive-test-low-' . uniqid();
mkdir("$lowDir/storage", 0755, TRUE);
$lowConfig = clone $mockConfig;
(function() use ($lowConfig, $lowDir) {
  $r = new ReflectionObject($lowConfig);
  $r->getProperty('testDbPath')->setValue($lowConfig, "$lowDir/main.db");
  $r->getProperty('storageDir')->setValue($lowConfig, "$lowDir/storage");
})();
$lowDb = new DatabaseService($lowConfig);
$lowDb->insertLogs([[
  'id' => 'low-1',
  'time' => gmdate('Y-m-d\TH:i:s\Z', $now - 120 * 86400),
  'message' => json_encode(['client_ip' => '1.2.3.4', 'req_uri' => '/x']),
]]);
$lowCmd = new class($lowConfig, $lowDb) extends ArchiveCommand {
  /**
   * Inject the mocked config and database into the command under test.
   */
  public function __construct(ConfigurationService $config, DatabaseService $database) {
    parent::__construct();
    $this->config = $config;
    $this->database = $database;
    // Lock next to the test database, not the real one, so a maintenance job
    // on the live database cannot block the test.
    $this->lock = new LockService($config);
  }

  /**
   * Pretend the volume has only one byte free.
   */
  protected function freeDiskSpace(string $dbPath): int {
    return 1;
  }
};
$lowTester = new CommandTester($lowCmd);
$lowExit = $lowTester->execute(['--json' => TRUE]);
$lowOut = json_decode($lowTester->getDisplay(), TRUE);
$assert('archive still succeeds when VACUUM is skipped', $lowExit === 0);
$assert('VACUUM reported as skipped for low disk', ($lowOut['vacuum']['status'] ?? '') === 'skipped_low_disk', json_encode($lowOut['vacuum'] ?? NULL));
$assert('the period itself was archived', ($lowOut['results'][0]['status'] ?? '') === 'archived');
echo "\n";

// === Test 8: Every run leaves one line in archive.log, failures included ===
echo "=== Test 8: Run log ===\n";
$logDir = '/tmp/solarwinds-archive-test-log-' . uniqid();
mkdir($logDir, 0755, TRUE);
$logConfig = clone $mockConfig;
(function() use ($logConfig, $logDir) {
  $r = new ReflectionObject($logConfig);
  $r->getProperty('testDbPath')->setValue($logConfig, "$logDir/main.db");
  // Storage that does not exist: the pre-flight check must fail and log it.
  $r->getProperty('storageDir')->setValue($logConfig, "$logDir/missing-storage");
})();
$logDb = new DatabaseService($logConfig);
$logCmd = new class($logConfig, $logDb) extends ArchiveCommand {
  /**
   * Inject the mocked config and database into the command under test.
   */
  public function __construct(ConfigurationService $config, DatabaseService $database) {
    parent::__construct();
    $this->config = $config;
    $this->database = $database;
    $this->lock = new LockService($config);
  }
};
$logTester = new CommandTester($logCmd);
$logThrew = NULL;
try {
  $logTester->execute([]);
}
catch (RuntimeException $e) {
  $logThrew = $e->getMessage();
}
$logPath = $logConfig->getArchiveLogPath();
$assert('unavailable storage throws (output under cron -q)', $logThrew !== NULL && str_contains($logThrew, 'not available'), (string) $logThrew);
$assert('archive.log sits next to the database', $logPath === "$logDir/archive.log", $logPath);
$logLines = is_file($logPath) ? array_values(array_filter(explode("\n", file_get_contents($logPath)), 'strlen')) : [];
$assert('one line written for the failed run', count($logLines) === 1, count($logLines) . ' lines');
$assert('line records status error and the storage path', count($logLines) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}T\S+ error storage not available at /', $logLines[0]) === 1, $logLines[0] ?? '');
// A dry run must not add a line.
try {
  $logTester->execute(['--dry-run' => TRUE]);
}
catch (RuntimeException $e) {
  // Storage is still missing; the throw is expected.
}
$logLines = array_values(array_filter(explode("\n", file_get_contents($logPath)), 'strlen'));
$assert('dry run is not logged', count($logLines) === 1, count($logLines) . ' lines');
// With storage present and nothing old enough, the run logs ok.
mkdir("$logDir/missing-storage", 0755, TRUE);
$logExit = $logTester->execute([]);
$logLines = array_values(array_filter(explode("\n", file_get_contents($logPath)), 'strlen'));
$assert('empty run exits zero', $logExit === 0, "got $logExit");
$assert('empty run appends an ok line', count($logLines) === 2 && str_contains($logLines[1], ' ok nothing to archive'), end($logLines));
echo "\n";

// === Cleanup ===
echo "=== Cleanup ===\n";
foreach ([$failDir, $lowDir, $logDir] as $d) {
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
  }
  @rmdir($d);
}
foreach (array_merge(glob("$testDir/*"), glob("$testDir/archive-tmp/*")) as $f) {
  if (is_file($f)) @unlink($f);
}
foreach (glob("$storageDir/*") as $f) {
  if (is_file($f)) @unlink($f);
}
@rmdir("$testDir/archive-tmp");
@rmdir($storageDir);
@rmdir($testDir);
foreach (array_merge(glob("$weekDir/*"), glob("$weekDir/archive-tmp/*"), glob("$weekStorage/*")) as $f) {
  if (is_file($f)) @unlink($f);
}
@rmdir("$weekDir/archive-tmp");
@rmdir($weekStorage);
@rmdir($weekDir);
echo "Removed test dirs.\n";

echo "\n=== archive tests complete ===\n";
