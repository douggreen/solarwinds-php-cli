<?php

/**
 * @file RestoreCommand.php
 * @brief Reloads daily backup dumps into the logs table
 *
 * @class RestoreCommand
 * @brief Inverse of BackupCommand
 *
 * Reads logs-YYYY-MM-DD.jsonl.gz files and inserts their rows with the stored
 * columns as written; rows whose id already exists are skipped. Generated
 * columns and indexes come back on their own. Restored days older than the
 * archive keep window move to shards on the next archive run.
 */

namespace SolarWinds\Commands;

use SolarWinds\Services\ConfigurationService;
use SolarWinds\Services\DatabaseService;
use SolarWinds\Services\LockService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Restore logs from backup dumps. Works from the files alone: the registry
 * table is not consulted, so a database rebuilt from scratch restores fine.
 */
class RestoreCommand extends Command
{
  /**
   * Rows per insert transaction.
   */
  protected const BATCH_SIZE = 5000;

  protected ConfigurationService $config;
  protected DatabaseService $database;
  protected LockService $lock;

  /**
   * Constructor.
   *
   * Initializes configuration, database, and lock services.
   */
  public function __construct()
  {
    $this->config = new ConfigurationService();
    parent::__construct();
    $this->database = new DatabaseService($this->config);
    $this->lock = new LockService($this->config);
  }

  /**
   * Register command name, help text, and CLI options.
   */
  protected function configure(): void
  {
    $this
      ->setName('restore')
      ->setDescription('Reload daily backup dumps (logs-YYYY-MM-DD.jsonl.gz) into the logs table')
      ->setHelp("
        Reads the dump files written by <info>solarwinds backup</info> and
        inserts their rows. Existing ids are skipped, so restoring over a
        partially populated database is safe. After restoring days older than
        <info>archive.local_keep_days</info>, run <info>solarwinds archive</info>
        to move them back into shards.

        <comment>Examples:</comment>
        <info>solarwinds restore</info>                                   # Every dump in backup.storage
        <info>solarwinds restore --since=2026-06-12 --until=2026-06-30</info>  # A date range (inclusive)
        <info>solarwinds restore --from=/path/to/dumps --dry-run</info>   # From another directory, report only
      ")
      ->addOption('from', NULL, InputOption::VALUE_REQUIRED, 'Directory holding the dumps (default: backup.storage)')
      ->addOption('since', NULL, InputOption::VALUE_REQUIRED, 'First day to restore, YYYY-MM-DD')
      ->addOption('until', NULL, InputOption::VALUE_REQUIRED, 'Last day to restore, YYYY-MM-DD (inclusive)')
      ->addOption('dry-run', NULL, InputOption::VALUE_NONE, 'List the files that would be restored, do nothing')
      ->addOption('json', NULL, InputOption::VALUE_NONE, 'Machine-readable output');
  }

  /**
   * Execute the restore.
   *
   * Selects dump files by name within the requested day range, loads each in
   * batches, and reports inserted versus skipped rows.
   */
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $json = (bool) $input->getOption('json');
    $dryRun = (bool) $input->getOption('dry-run');

    $dir = $input->getOption('from') ?? $this->config->getBackupConfig()['storage'];
    if ($dir === '' || $dir === NULL) {
      $io->error('No dump directory: pass --from=DIR or configure backup.storage.');
      return 1;
    }
    if (!is_dir($dir)) {
      $io->error(sprintf('Dump directory not available at %s.', $dir));
      return 1;
    }

    $since = $this->parseDay($input->getOption('since'));
    $until = $this->parseDay($input->getOption('until'));
    if ($since === FALSE || $until === FALSE) {
      $io->error('--since and --until must be YYYY-MM-DD dates.');
      return 1;
    }

    $files = [];
    foreach (glob(rtrim($dir, '/') . '/logs-*.jsonl.gz') ?: [] as $path) {
      if (!preg_match('/logs-(\d{4}-\d{2}-\d{2})\.jsonl\.gz$/', $path, $m)) {
        continue;
      }
      if (($since !== NULL && $m[1] < $since) || ($until !== NULL && $m[1] > $until)) {
        continue;
      }
      $files[$m[1]] = $path;
    }
    ksort($files);

    if (!$json) {
      $io->title('SolarWinds Restore');
      $io->definitionList(
        ['Dump directory' => $dir],
        ['Days' => count($files) . ($files ? ' (' . array_key_first($files) . ' to ' . array_key_last($files) . ')' : '')],
        ['Dry run' => $dryRun ? 'yes' : 'no'],
      );
    }

    if (empty($files)) {
      if ($json) {
        $output->writeln(json_encode(['status' => 'no_files']));
      }
      else {
        $io->warning('No dump files match.');
      }
      return 0;
    }

    if ($dryRun) {
      if ($json) {
        $output->writeln(json_encode(['status' => 'dry_run', 'files' => array_values($files)], JSON_PRETTY_PRINT));
      }
      else {
        foreach ($files as $day => $path) {
          $io->text("Would restore $day from $path");
        }
        $io->success(sprintf('%d file(s) would be restored', count($files)));
      }
      return 0;
    }

    // Shared maintenance lock, like a sync: keeps an archive's VACUUM out
    // while rows are being written.
    $lockHandle = $this->lock->acquire('db-maintenance', FALSE, 300);
    if ($lockHandle === NULL) {
      $io->error('Could not acquire the maintenance lock (an archive is running). Try again later.');
      return 1;
    }

    $results = [];
    $failed = [];
    $totalInserted = $totalRead = 0;
    foreach ($files as $day => $path) {
      try {
        [$read, $inserted] = $this->restoreFile($path);
        $results[] = ['day' => $day, 'status' => 'restored', 'rows_read' => $read, 'rows_inserted' => $inserted];
        $totalRead += $read;
        $totalInserted += $inserted;
        if (!$json) {
          $io->text(sprintf('  ✓ %s: %s rows read, %s inserted, %s already present', $day, number_format($read), number_format($inserted), number_format($read - $inserted)));
        }
      }
      catch (\Throwable $e) {
        $results[] = ['day' => $day, 'status' => 'error', 'error' => $e->getMessage()];
        $failed[] = "$day: {$e->getMessage()}";
        if (!$json) {
          $io->error(sprintf('Failed to restore %s: %s', $day, $e->getMessage()));
        }
      }
    }

    if ($json) {
      $output->writeln(json_encode(['results' => $results], JSON_PRETTY_PRINT));
    }
    else {
      $io->success(sprintf('Restore complete: %s rows inserted of %s read', number_format($totalInserted), number_format($totalRead)));
    }

    if (!empty($failed)) {
      throw new \RuntimeException("Restore failed for " . count($failed) . " day(s):\n  " . implode("\n  ", $failed));
    }
    return 0;
  }

  /**
   * Load one dump file in batches.
   *
   * @param string $path Path to a logs-YYYY-MM-DD.jsonl.gz file
   * @return array{0: int, 1: int} Rows read and rows inserted
   * @throws \RuntimeException On an unreadable file or malformed line
   */
  protected function restoreFile(string $path): array
  {
    $gz = gzopen($path, 'rb');
    if ($gz === FALSE) {
      throw new \RuntimeException("Cannot open $path");
    }
    $read = $inserted = 0;
    $batch = [];
    $lineNo = 0;
    try {
      while (($line = gzgets($gz)) !== FALSE) {
        $lineNo++;
        $line = rtrim($line, "\r\n");
        if ($line === '') {
          continue;
        }
        $row = json_decode($line, TRUE);
        if (!is_array($row) || !isset($row['id'])) {
          throw new \RuntimeException("Malformed line $lineNo in " . basename($path));
        }
        $batch[] = $row;
        $read++;
        if (count($batch) >= static::BATCH_SIZE) {
          $inserted += $this->database->insertStoredRows($batch);
          $batch = [];
        }
      }
      if (!empty($batch)) {
        $inserted += $this->database->insertStoredRows($batch);
      }
    }
    finally {
      gzclose($gz);
    }
    return [$read, $inserted];
  }

  /**
   * Validate a YYYY-MM-DD option value.
   *
   * @param string|null $value Option value
   * @return string|null|false The value, NULL when absent, FALSE when malformed
   */
  protected function parseDay(?string $value): string|null|false
  {
    if ($value === NULL) {
      return NULL;
    }
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : FALSE;
  }
}
