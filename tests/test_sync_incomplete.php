#!/usr/bin/env php
<?php

/**
 * Test script for SyncTrackingService::getIncompleteSyncRanges().
 *
 * Verifies that failed attempts are only cleared once completed syncs cover
 * their whole range, and that several failed attempts at one range do not
 * stop the sync from starting.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use SolarWinds\Services\ConfigurationService;
use SolarWinds\Services\DatabaseService;
use SolarWinds\Services\SyncTrackingService;

$testDbPath = '/tmp/solarwinds-test-incomplete-' . uniqid() . '.db';
echo "Test Database: $testDbPath\n\n";

$mockConfig = new class($testDbPath) extends ConfigurationService {
  protected string $testDbPath;

  /**
   * Capture the test database path.
   */
  public function __construct(string $testDbPath) {
    $this->testDbPath = $testDbPath;
  }

  /**
   * Return the test database path.
   */
  public function getDatabasePath(): string {
    return $this->testDbPath;
  }

  /**
   * Return a retention window wide enough for the fixed test times.
   */
  public function getApiRetentionLimit(): int {
    return time();
  }
};

$resetDb = function() use ($mockConfig, $testDbPath): array {
  @unlink($testDbPath);
  @unlink($testDbPath . '-shm');
  @unlink($testDbPath . '-wal');
  $db = new DatabaseService($mockConfig);
  $tracking = new SyncTrackingService($mockConfig, $db);
  return [$db, $tracking];
};

$failures = 0;
$assert = function(string $name, bool $cond, string $detail = '') use (&$failures): void {
  if ($cond) {
    echo "✅ PASS: $name\n";
  }
  else {
    echo "❌ FAIL: $name\n";
    $failures++;
  }
  if ($detail !== '') {
    echo "   $detail\n";
  }
};

// Add a sync_ranges row the way a past sync attempt would have left it.
$addRange = function(DatabaseService $db, int $start, int $end, string $status): void {
  $stmt = $db->prepare(<<<'SQL'
INSERT INTO sync_ranges (start_time, end_time, status, started_at)
VALUES (:start, :end, :status, datetime('now', '-1 day'))
SQL
  );
  $stmt->execute([
    ':start' => $start,
    ':end' => $end,
    ':status' => $status,
  ]);
};

// Add one log line at a given time, as a partial fetch would have.
$addLog = function(DatabaseService $db, int $time): void {
  $stmt = $db->prepare('INSERT INTO logs (id, time, data) VALUES (:id, :time, :data)');
  $stmt->execute([
    ':id' => 'log-' . $time,
    ':time' => $time,
    ':data' => '{}',
  ]);
};

// Count the sync_ranges rows with a status.
$countStatus = function(DatabaseService $db, string $status): int {
  $stmt = $db->prepare('SELECT COUNT(*) FROM sync_ranges WHERE status = :status');
  $stmt->execute([':status' => $status]);
  return (int) $stmt->fetchColumn();
};

// Test 1: Three failed attempts at one range, the last a partial fetch.
echo "=== Test 1: Several failed attempts at one range ===\n";
[$db, $tracking] = $resetDb();
$addRange($db, 1000, 4600, 'failed');
$addRange($db, 1000, 4600, 'failed');
$addRange($db, 1000, 4600, 'failed');
$addLog($db, 4000);
$error = '';
try {
  $tracking->getIncompleteSyncRanges();
}
catch (\Throwable $e) {
  $error = $e->getMessage();
}
$assert('does not throw', $error === '', $error);
$assert('nothing is marked completed', $countStatus($db, 'completed') === 0);
echo "\n";

// Test 2: A partial fetch leaves the range to be fetched again.
echo "=== Test 2: Partial data does not complete a failed range ===\n";
[$db, $tracking] = $resetDb();
$addRange($db, 0, 1000, 'completed');
$addRange($db, 1000, 4600, 'failed');
$addLog($db, 4000);
$incomplete = $tracking->getIncompleteSyncRanges();
$assert('failed row is still reported', count($incomplete) === 1);
$gaps = $tracking->detectGapsInSyncedRanges(0, 4600);
$assert(
  'the whole failed range is still a gap',
  count($gaps) === 1 && (int) $gaps[0]['start_time'] === 1000 && (int) $gaps[0]['end_time'] === 4600,
  json_encode($gaps)
);
echo "\n";

// Test 3: A completed attempt at the same range clears the failed ones.
echo "=== Test 3: Completed sibling clears failed rows ===\n";
[$db, $tracking] = $resetDb();
$addRange($db, 1000, 4600, 'failed');
$addRange($db, 1000, 4600, 'interrupted');
$addRange($db, 1000, 4600, 'completed');
$incomplete = $tracking->getIncompleteSyncRanges();
$assert('nothing left to report', count($incomplete) === 0);
$assert('one completed row remains', $countStatus($db, 'completed') === 1);
echo "\n";

// Test 4: Completed syncs with other boundaries cover the failed range.
echo "=== Test 4: Covering completed ranges clear a failed row ===\n";
[$db, $tracking] = $resetDb();
$addRange($db, 1000, 4600, 'failed');
$addRange($db, 500, 2000, 'completed');
$addRange($db, 2000, 5000, 'completed');
$incomplete = $tracking->getIncompleteSyncRanges();
$assert('nothing left to report', count($incomplete) === 0);
$assert('failed row is gone', $countStatus($db, 'failed') === 0);
echo "\n";

// Test 5: Completed syncs that leave a hole do not clear the failed row.
echo "=== Test 5: Partly covered failed row stays ===\n";
[$db, $tracking] = $resetDb();
$addRange($db, 1000, 4600, 'failed');
$addRange($db, 500, 2000, 'completed');
$addRange($db, 3000, 5000, 'completed');
$incomplete = $tracking->getIncompleteSyncRanges();
$assert('failed row is still reported', count($incomplete) === 1);
echo "\n";

@unlink($testDbPath);
@unlink($testDbPath . '-shm');
@unlink($testDbPath . '-wal');

echo $failures === 0 ? "All tests passed.\n" : "$failures test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
