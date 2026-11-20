<?php

/**
 * @file BackupCommand.php
 * @brief Writes one compressed JSON-lines dump per day of logs to storage
 *
 * @class BackupCommand
 * @brief Compact, restorable backup of the whole log history
 *
 * Every log row is fully described by its stored columns plus the leftover
 * data blob; indexes and generated columns rebuild from those. A day of logs
 * gzips to roughly a twentieth of its size in SQLite, and each day's file is
 * immutable once written, so the dump directory is cheap to keep a second
 * copy of and never needs re-copying.
 */

namespace SolarWinds\Commands;

use SolarWinds\Services\ConfigurationService;
use SolarWinds\Services\DatabaseService;
use SolarWinds\Services\LockService;
use SolarWinds\Services\LogQueryService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Daily backup dumps. For each UTC day older than backup.settle_days that has
 * no dump in backup.storage yet, streams the day's rows (hot table and
 * archived shards alike) into logs-YYYY-MM-DD.jsonl.gz, one JSON object per
 * row, built on local disk and then copied to storage and verified. Skips
 * days already present, so nightly runs are incremental and a first run
 * backfills all history. RestoreCommand reads these files back.
 */
class BackupCommand extends Command
{
  protected ConfigurationService $config;
  protected DatabaseService $database;
  protected LogQueryService $logQuery;
  protected LockService $lock;

  /**
   * Constructor.
   *
   * Initializes configuration, database, query, and lock services. Like the
   * archive command, backup never talks to the SolarWinds API.
   */
  public function __construct()
  {
    $this->config = new ConfigurationService();
    parent::__construct();
    $this->database = new DatabaseService($this->config);
    $this->logQuery = new LogQueryService($this->database);
    $this->lock = new LockService($this->config);
  }

  /**
   * Register command name, help text, and CLI options.
   */
  protected function configure(): void
  {
    $this
      ->setName('backup')
      ->setDescription('Write daily compressed JSON-lines dumps of the logs to backup.storage')
      ->setHelp("
        Writes one <info>logs-YYYY-MM-DD.jsonl.gz</info> file per UTC day of
        logs to <info>backup.storage</info> (configured in ~/.solarwinds.yml),
        covering both the hot database and archived shards. Days already
        present in storage are skipped, so each nightly run dumps only the
        days that have settled since the last run, and a first run backfills
        the whole history. Restore with <info>solarwinds restore</info>.

        <comment>Examples:</comment>
        <info>solarwinds backup</info>              # Dump every settled day not yet in storage
        <info>solarwinds backup --dry-run</info>    # List the days that would be written
        <info>solarwinds backup --days=7</info>     # Pace a backfill: at most 7 days this run
      ")
      ->addOption('days', NULL, InputOption::VALUE_REQUIRED, 'Write at most this many days this run')
      ->addOption('dry-run', NULL, InputOption::VALUE_NONE, 'Report what would happen, do nothing')
      ->addOption('json', NULL, InputOption::VALUE_NONE, 'Machine-readable output');
  }

  /**
   * Execute the backup pipeline.
   *
   * Validates configuration and storage, computes the settled-day boundary,
   * and writes each pending day. Exits non-zero, with the failures in the
   * exception message so cron mail shows them even under -q, if any day
   * could not be written.
   */
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $json = (bool) $input->getOption('json');
    $dryRun = (bool) $input->getOption('dry-run');
    $maxDays = $input->getOption('days') !== NULL ? (int) $input->getOption('days') : NULL;

    $cfg = $this->config->getBackupConfig();
    if (!$cfg['enabled']) {
      $io->error('backup.enabled is FALSE in configuration. Enable it in ~/.solarwinds.yml first.');
      return 1;
    }
    if ($cfg['storage'] === '') {
      $io->error('backup.storage is not configured.');
      return 1;
    }
    // Thrown, not returned: under -q (cron) only an uncaught exception
    // produces output, and output is what makes cron send mail.
    if (!is_dir($cfg['storage'])) {
      throw new \RuntimeException(sprintf('Backup storage not available at %s — mount the volume or correct configuration.', $cfg['storage']));
    }
    if (!is_writable($cfg['storage'])) {
      throw new \RuntimeException(sprintf('Backup storage at %s is not writable.', $cfg['storage']));
    }
    if ($maxDays !== NULL && $maxDays < 1) {
      $io->error("--days must be at least 1 (got $maxDays)");
      return 1;
    }

    // Only whole days that have settled: the last day written ends at least
    // settle_days ago, so late syncs have landed before the day is dumped.
    $settledBefore = $this->dayStart(time() - $cfg['settle_days'] * 86400);

    if (!$json) {
      $io->title('SolarWinds Backup');
      $io->definitionList(
        ['Storage path' => $cfg['storage']],
        ['Settle days' => $cfg['settle_days']],
        ['Days ending before' => gmdate('Y-m-d', $settledBefore)],
        ['Dry run' => $dryRun ? 'yes' : 'no'],
      );
    }

    // Shared maintenance lock: backup only reads, so it runs alongside syncs,
    // but an archive's VACUUM (exclusive) must not start mid-dump.
    $lockHandle = NULL;
    if (!$dryRun) {
      $lockHandle = $this->lock->acquire('db-maintenance', FALSE, 300);
      if ($lockHandle === NULL) {
        $io->error('Could not acquire the maintenance lock (an archive is running). Try again later.');
        return 1;
      }
    }

    $earliest = $this->logQuery->getEarliestTime();
    if ($earliest === NULL) {
      if ($json) {
        $output->writeln(json_encode(['status' => 'no_logs']));
      }
      else {
        $io->success('No logs to back up.');
      }
      return 0;
    }

    $results = [];
    $written = 0;
    $skipped = 0;
    $empty = 0;
    $failed = [];
    for ($day = $this->dayStart($earliest); $day + 86400 <= $settledBefore; $day += 86400) {
      $key = gmdate('Y-m-d', $day);
      $finalPath = rtrim($cfg['storage'], '/') . "/logs-$key.jsonl.gz";
      if (is_file($finalPath)) {
        $skipped++;
        continue;
      }
      if ($maxDays !== NULL && ($written + count($failed)) >= $maxDays) {
        break;
      }
      if ($dryRun) {
        $results[] = ['day' => $key, 'status' => 'dry_run', 'file_path' => $finalPath];
        $written++;
        if (!$json) {
          $io->text("Would write $key");
        }
        continue;
      }

      $result = $this->backupDay($key, $day, $day + 86400, $finalPath, $io, $json);
      // Days with no rows get no file and are re-checked next run; they are
      // counted rather than listed so a gap in history does not flood output.
      if ($result['status'] === 'empty') {
        $empty++;
        continue;
      }
      $results[] = $result;
      if ($result['status'] === 'error') {
        $failed[] = "$key: {$result['error']}";
      }
      elseif ($result['status'] === 'written') {
        $written++;
      }
    }

    if ($json) {
      $output->writeln(json_encode(['results' => $results, 'skipped_existing' => $skipped, 'empty_days' => $empty], JSON_PRETTY_PRINT));
    }
    elseif ($dryRun) {
      $io->success(sprintf('%d day(s) would be written; %d already in storage', $written, $skipped));
    }
    else {
      $rows = array_sum(array_column($results, 'rows'));
      $io->success(sprintf('Backup complete: %d day(s) written (%s rows); %d already in storage; %d empty', $written, number_format($rows), $skipped, $empty));
    }

    if (!empty($failed)) {
      throw new \RuntimeException("Backup failed for " . count($failed) . " day(s):\n  " . implode("\n  ", $failed));
    }
    return 0;
  }

  /**
   * Dump one day: stream rows into a local gzip file, copy it to storage,
   * verify the copy by hash, register it, then remove the local file.
   *
   * @param string $key Day label, YYYY-MM-DD (UTC)
   * @param int $start Day start, inclusive (unix)
   * @param int $end Day end, exclusive (unix)
   * @param string $finalPath Destination file in storage
   * @param SymfonyStyle $io Output styler
   * @param bool $jsonMode Suppress human output
   * @return array{day: string, status: string, rows: int, file_path?: string, size_bytes?: int, error?: string}
   */
  protected function backupDay(string $key, int $start, int $end, string $finalPath, SymfonyStyle $io, bool $jsonMode): array
  {
    $localTmp = $this->localTmpDir() . "/logs-$key-" . getmypid() . '.jsonl.gz';
    @unlink($localTmp);

    try {
      $gz = gzopen($localTmp, 'wb6');
      if ($gz === FALSE) {
        throw new \RuntimeException("Cannot open $localTmp for writing");
      }
      $rows = $this->logQuery->streamLogs($start, $end, function (array $row) use ($gz) {
        // The data blob is kept verbatim as a string so a restore writes back
        // byte-identical JSON; decoding and re-encoding could alter it.
        gzwrite($gz, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
      });
      gzclose($gz);

      if ($rows === 0) {
        @unlink($localTmp);
        return ['day' => $key, 'status' => 'empty', 'rows' => 0];
      }

      $localHash = hash_file('sha256', $localTmp);
      if (!@copy($localTmp, $finalPath)) {
        throw new \RuntimeException("Failed to copy dump to $finalPath");
      }
      clearstatcache(TRUE, $finalPath);
      $remoteHash = hash_file('sha256', $finalPath);
      if ($remoteHash !== $localHash) {
        @unlink($finalPath);
        throw new \RuntimeException("Copy verification failed for $finalPath (hash mismatch)");
      }
      $sizeBytes = filesize($finalPath) ?: 0;

      $register = $this->database->prepare(<<<'SQL'
INSERT INTO backup_files (file_path, day, start_time, end_time, record_count, size_bytes, sha256)
VALUES (:path, :day, :start, :end, :count, :size, :sha)
ON CONFLICT(file_path) DO UPDATE SET
  day = :day,
  start_time = :start,
  end_time = :end,
  record_count = :count,
  size_bytes = :size,
  sha256 = :sha,
  created_at = CURRENT_TIMESTAMP
SQL
      );
      $register->execute([
        ':path' => $finalPath,
        ':day' => $key,
        ':start' => $start,
        ':end' => $end,
        ':count' => $rows,
        ':size' => $sizeBytes,
        ':sha' => $localHash,
      ]);

      @unlink($localTmp);
      if (!$jsonMode) {
        $io->text(sprintf('  ✓ %s: %s rows, %s', $key, number_format($rows), $this->humanBytes($sizeBytes)));
      }
      return [
        'day' => $key,
        'status' => 'written',
        'rows' => $rows,
        'file_path' => $finalPath,
        'size_bytes' => $sizeBytes,
      ];
    }
    catch (\Throwable $e) {
      @unlink($localTmp);
      if (!$jsonMode) {
        $io->error(sprintf('Failed to back up %s: %s', $key, $e->getMessage()));
      }
      return ['day' => $key, 'status' => 'error', 'rows' => 0, 'error' => $e->getMessage()];
    }
  }

  /**
   * Midnight UTC of the day containing $timestamp.
   *
   * @param int $timestamp Unix timestamp
   * @return int Day start (unix)
   */
  protected function dayStart(int $timestamp): int
  {
    return $timestamp - ($timestamp % 86400);
  }

  /**
   * Local scratch directory for building dumps before copying to storage.
   *
   * @return string Absolute path to the local temp directory
   */
  protected function localTmpDir(): string
  {
    $dir = dirname($this->config->getDatabasePath()) . '/backup-tmp';
    if (!is_dir($dir)) {
      mkdir($dir, 0755, TRUE);
    }
    return $dir;
  }

  /**
   * Format a byte count as a human-readable string (e.g., "118.2 MB").
   *
   * @param int $bytes Raw byte count
   * @return string Formatted size
   */
  protected function humanBytes(int $bytes): string
  {
    $units = [
      'B',
      'KB',
      'MB',
      'GB',
      'TB',
    ];
    $i = 0;
    $size = (float) $bytes;
    while ($size >= 1024 && $i < count($units) - 1) {
      $size /= 1024;
      $i++;
    }
    return sprintf('%.1f %s', $size, $units[$i]);
  }
}
