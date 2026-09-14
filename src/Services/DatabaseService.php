<?php

/**
 * @file DatabaseService.php
 * @brief SQLite database service for efficient HTTP log storage and querying
 *
 * @class DatabaseService
 * @brief Manages SQLite database for storing and querying HTTP logs
 *
 * Replaces JSON-based caching with indexed SQLite database for:
 * - Fast IP address lookups (for volume analysis)
 * - Fast URI pattern matching (for exploit detection)
 * - Pre-parsed URL arguments (for efficient pattern matching)
 * - Compressed storage (SQLite is more efficient than JSON)
 * - Scalable to months of data (not just 2 weeks)
 */

namespace SolarWinds\Services;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Database Service - SQLite storage for HTTP logs
 *
 * Provides indexed storage and efficient querying of HTTP traffic logs.
 *
 * ARCHITECTURE: This service provides ONLY low-level database operations:
 * - Schema management (CREATE TABLE, indexes)
 * - Raw CRUD operations (INSERT, SELECT, UPDATE, DELETE)
 * - Transaction management
 *
 * APPLICATION LOGIC BELONGS IN HIGHER-LEVEL SERVICES:
 * - Query building with business logic → CampaignAnalysisService, SyncTrackingService
 * - WHERE clause construction → Command classes
 * - Result filtering/transformation → Command classes or specialized services
 *
 * If you're adding a method that takes application-specific parameters (like
 * $whereClause, $since, $until), it probably belongs in a higher-level service.
 */
class DatabaseService
{
  protected PDO $db;
  protected string $dbPath;

  /**
   * Constructor.
   *
   * Initializes database connection and ensures schema exists.
   *
   * @param ConfigurationService $config Configuration service
   * @throws \RuntimeException If database initialization fails
   */
  public function __construct(protected ConfigurationService $config)
  {
    // Get database path from configuration.
    $this->dbPath = $config->getDatabasePath();

    // Ensure parent directory exists.
    $dbDir = dirname($this->dbPath);
    if (!is_dir($dbDir)) {
      mkdir($dbDir, 0755, TRUE);
    }

    $this->initializeDatabase();
  }

  /**
   * Initialize SQLite database and create schema if needed.
   *
   * Sets up PDO connection with WAL mode for better concurrency.
   *
   * @throws \RuntimeException If database initialization fails
   */
  protected function initializeDatabase(): void
  {
    try {
      $this->db = new PDO('sqlite:' . $this->dbPath);
      $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

      // Set busy_timeout FIRST so every subsequent PRAGMA, schema-creation,
      // and query tolerates writer contention from sibling processes. Setting
      // it after journal_mode would leave a window during init where a busy
      // database returns SQLITE_BUSY immediately.
      $this->db->exec('PRAGMA busy_timeout=30000');

      // Enable WAL mode for concurrent readers and a single writer.
      $this->db->exec('PRAGMA journal_mode=WAL');

      // Create schema if it doesn't exist.
      $this->createSchema();
    }
    catch (PDOException $e) {
      throw new \RuntimeException('Failed to initialize database: ' . $e->getMessage());
    }
  }

  /**
   * Create database schema.
   *
   * Uses JSON column to store heterogeneous log types (HTTP logs, Drupal logs, etc.)
   * with generated columns for common indexed fields.
   *
   * Creates logs table with generated virtual columns and indexes for fast queries.
   *
   * Only creates indexes for columns that exist - safe for both new and existing databases.
   *
   * Generated columns:
   * - retrieved_at: Timestamp when log was fetched from API (for freshness tracking)
   * - url_arguments: Pre-parsed JSON of URL query parameters (for fast exploit detection)
   * - program: Program name from syslog/Drupal logs
   * - orig_host: Original host/site name (commonly used for grouping)
   * - message: Log message text (Drupal message field)
   * - country: Country code from geoip data
   * - city: City name from geoip data
   */
  protected function createSchema(): void
  {
    // Create table with regular columns (not GENERATED) for new databases.
    // As of December 2024, we use regular columns populated during INSERT
    // instead of GENERATED columns for better performance.
    $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS logs (
  id TEXT PRIMARY KEY,
  time INTEGER NOT NULL,
  retrieved_at INTEGER NOT NULL DEFAULT (strftime('%s', 'now')),
  data JSON NOT NULL,
  client_ip TEXT,
  resp_status INTEGER,
  req_user_agent TEXT,
  req_uri TEXT,
  orig_host TEXT,
  country TEXT,
  req_method TEXT,
  city TEXT,
  log_type TEXT,
  log_severity TEXT,
  program TEXT,
  message TEXT,
  url_arguments TEXT,
  base_path TEXT,
  cache_status TEXT,
  region TEXT
);
SQL;

    $this->db->exec($sql);

    // Create sync_ranges tracking table.
    $syncRangesSql = <<<'SQL'
CREATE TABLE IF NOT EXISTS sync_ranges (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  start_time TEXT NOT NULL,
  end_time TEXT NOT NULL,
  status TEXT NOT NULL CHECK(status IN ('pending', 'in_progress', 'completed', 'failed', 'interrupted')),
  started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at TEXT,
  records_expected INTEGER,
  records_inserted INTEGER DEFAULT 0,
  chunks_total INTEGER,
  chunks_completed INTEGER DEFAULT 0,
  error_message TEXT
);
SQL;
    $this->db->exec($syncRangesSql);

    // Create indexes for sync_ranges.
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_sync_status ON sync_ranges(status)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_sync_times ON sync_ranges(start_time, end_time)");
    $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_sync_range_unique ON sync_ranges(start_time, end_time, status) WHERE status IN ('in_progress', 'completed')");

    // Registry of archive shard files. Each row is one archived month/period
    // stored at file_path. ArchiveCommand writes here; LogQueryService reads
    // here to know which shards to ATTACH for a given time-range query.
    $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS archive_files (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  file_path TEXT NOT NULL UNIQUE,
  year_month TEXT NOT NULL,
  start_time INTEGER NOT NULL,
  end_time INTEGER NOT NULL,
  record_count INTEGER NOT NULL,
  size_bytes INTEGER,
  archived_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sha256 TEXT
);
SQL
    );
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_archive_files_time ON archive_files(start_time, end_time)");

    // Registry of daily backup dump files written by BackupCommand. Reporting
    // only: RestoreCommand works from the files themselves, so losing this
    // table (or the whole database) does not affect a restore.
    $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS backup_files (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  file_path TEXT NOT NULL UNIQUE,
  day TEXT NOT NULL,
  start_time INTEGER NOT NULL,
  end_time INTEGER NOT NULL,
  record_count INTEGER NOT NULL,
  size_bytes INTEGER,
  sha256 TEXT,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
SQL
    );

    // Drop and recreate campaign_analysis with new schema.
    // Data loss is acceptable since campaigns can be regenerated.
    // Migration: Check if we need to recreate (missing columns).
    try {
      $result = $this->db->query("SELECT campaign_severity, attack_severity, targeted_sites, risk_inputs, ja3 FROM campaign_analysis LIMIT 1");
    }
    catch (\PDOException $e) {
      // Table doesn't exist or missing columns - drop and recreate.
      $this->db->exec("DROP TABLE IF EXISTS campaign_analysis");
    }

    // Create campaign_analysis table for storing exploit campaign analysis.
    $campaignAnalysisSql = <<<'SQL'
CREATE TABLE IF NOT EXISTS campaign_analysis (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ip TEXT NOT NULL,
  country TEXT,

  -- Analysis timeframe
  time_start TEXT NOT NULL,
  time_end TEXT NOT NULL,
  time_range TEXT NOT NULL,
  analyzed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,

  -- Campaign metrics
  total_requests INTEGER NOT NULL,
  exploit_requests INTEGER NOT NULL,
  first_seen TEXT,
  last_seen TEXT,
  time_span_days REAL,

  -- Attack patterns (JSON arrays)
  scan_types TEXT,
  campaign_severity TEXT,
  attack_severity TEXT,
  top_paths TEXT,
  targeted_sites TEXT,

  -- Behavior analysis
  behavior_type TEXT,
  request_rate REAL,
  ratio_40x REAL,
  ratio_exploit REAL,
  path_diversity REAL,
  uri_dup_ratio REAL,

  -- Blocking recommendation
  should_block INTEGER,
  confidence TEXT,
  block_reasons TEXT,

  -- Risk scoring inputs (JSON) - risk_score/risk_level calculated on load
  risk_inputs TEXT,

  -- Context
  user_agent TEXT,
  bot_name TEXT,
  total_volume INTEGER,
  ratio_edge_blocked REAL,

  -- Deep dive flag
  from_deep_dive INTEGER DEFAULT 0,

  -- TLS fingerprint (dominant JA3 md5 and count of distinct fingerprints)
  ja3 TEXT,
  ja3_count INTEGER,

  UNIQUE(ip, time_start, time_end)
);
SQL;
    $this->db->exec($campaignAnalysisSql);

    // Create indexes for campaign_analysis.
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_campaign_ip ON campaign_analysis(ip)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_campaign_analyzed_at ON campaign_analysis(analyzed_at)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_campaign_confidence ON campaign_analysis(confidence)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_campaign_time_range ON campaign_analysis(time_range)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_campaign_last_seen ON campaign_analysis(last_seen)");

    // Create ip_blocklist table for tracking blocking decisions.
    $ipBlocklistSql = <<<'SQL'
CREATE TABLE IF NOT EXISTS ip_blocklist (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ip TEXT NOT NULL UNIQUE,

  -- Decision tracking
  added_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  added_by TEXT,
  reason TEXT,

  -- Block status
  status TEXT NOT NULL DEFAULT 'active',
  expires_at TEXT,

  -- Reference to analysis
  campaign_analysis_id INTEGER,

  FOREIGN KEY(campaign_analysis_id) REFERENCES campaign_analysis(id)
);
SQL;
    $this->db->exec($ipBlocklistSql);

    // Create indexes for ip_blocklist.
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_blocklist_status ON ip_blocklist(status)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_blocklist_ip ON ip_blocklist(ip)");

    // Create realtime_alerts table for 15-minute scan alerts.
    $realtimeAlertsSql = <<<'SQL'
CREATE TABLE IF NOT EXISTS realtime_alerts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ip TEXT NOT NULL,

  -- Alert details
  detected_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  alert_type TEXT NOT NULL,
  severity TEXT NOT NULL,

  -- Metrics that triggered alert
  time_window TEXT NOT NULL,
  requests_in_window INTEGER,
  request_rate REAL,
  scan_types TEXT,

  -- Context
  in_historical_analysis INTEGER DEFAULT 0,
  deep_dive_performed INTEGER DEFAULT 0,

  -- Status
  status TEXT NOT NULL DEFAULT 'new',
  acknowledged_at TEXT,
  acknowledged_by TEXT
);
SQL;
    $this->db->exec($realtimeAlertsSql);

    // Create indexes for realtime_alerts.
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_alerts_detected_at ON realtime_alerts(detected_at)");

    // Create bot_ip_ranges table for verified bot IP ranges.
    $botIpRangesSql = <<<'SQL'
CREATE TABLE IF NOT EXISTS bot_ip_ranges (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  bot_name TEXT NOT NULL,              -- 'googlebot', 'bingbot', 'facebookbot', etc.
  ip_range TEXT NOT NULL,              -- CIDR notation: '66.249.64.0/19'
  source TEXT,                         -- GitHub URL or source identifier
  updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  verified_at TEXT                     -- When we last verified this range is still valid
);
SQL;
    $this->db->exec($botIpRangesSql);

    // Create indexes for bot_ip_ranges.
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_bot_ip_bot_name ON bot_ip_ranges(bot_name)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_bot_ip_updated ON bot_ip_ranges(updated_at)");

    // Create bot_ip_metadata table for tracking bot IP list updates.
    $botIpMetadataSql = <<<'SQL'
CREATE TABLE IF NOT EXISTS bot_ip_metadata (
  bot_name TEXT PRIMARY KEY,
  source_url TEXT NOT NULL,            -- GitHub raw URL to fetch from
  last_checked TEXT NOT NULL,          -- When we last checked for updates
  last_updated TEXT NOT NULL,          -- When we last successfully updated ranges
  range_count INTEGER NOT NULL DEFAULT 0,
  enabled INTEGER NOT NULL DEFAULT 1,  -- Allow disabling specific bot verification
  etag TEXT,                           -- ETag from HTTP response headers
  last_modified TEXT,                  -- Last-Modified from HTTP response headers
  content_hash TEXT,                   -- SHA-256 hash of source content
  range_version TEXT                   -- Hash of all IP ranges for cache invalidation
);
SQL;
    $this->db->exec($botIpMetadataSql);

    // Migrate existing metadata table if needed (add new columns).
    // Check which columns exist to avoid duplicate column errors.
    $metadataColumns = [];
    $result = $this->db->query("PRAGMA table_info(bot_ip_metadata)");
    if ($result) {
      while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
        $metadataColumns[] = $row['name'];
      }
    }

    if (!in_array('etag', $metadataColumns)) {
      $this->db->exec("ALTER TABLE bot_ip_metadata ADD COLUMN etag TEXT");
    }
    if (!in_array('last_modified', $metadataColumns)) {
      $this->db->exec("ALTER TABLE bot_ip_metadata ADD COLUMN last_modified TEXT");
    }
    if (!in_array('content_hash', $metadataColumns)) {
      $this->db->exec("ALTER TABLE bot_ip_metadata ADD COLUMN content_hash TEXT");
    }
    if (!in_array('range_version', $metadataColumns)) {
      $this->db->exec("ALTER TABLE bot_ip_metadata ADD COLUMN range_version TEXT");
    }

    // Create index for bot_ip_metadata.
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_bot_metadata_last_checked ON bot_ip_metadata(last_checked)");

    // Create bot_verification_cache table for caching verification results.
    $botVerificationCacheSql = <<<'SQL'
CREATE TABLE IF NOT EXISTS bot_verification_cache (
  ip TEXT NOT NULL,
  bot_name TEXT NOT NULL,
  verified INTEGER NOT NULL,           -- 0 or 1
  method TEXT NOT NULL,                -- 'cidr', 'reverse_dns', 'cidr_failed', etc.
  hostname TEXT,                       -- Hostname from reverse DNS (if applicable)
  ttl INTEGER,                         -- TTL from DNS records (if applicable)
  cached_at TEXT NOT NULL,             -- When verification was performed
  expires_at TEXT NOT NULL,            -- When cache entry expires
  cidr_range TEXT,                     -- Which CIDR matched (for CIDR method)
  range_version TEXT,                  -- Hash of bot ranges at cache time
  PRIMARY KEY (ip, bot_name)
);
SQL;
    $this->db->exec($botVerificationCacheSql);

    // Create indexes for bot_verification_cache.
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_bot_cache_expires ON bot_verification_cache(expires_at)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_bot_cache_bot_name ON bot_verification_cache(bot_name)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_alerts_status ON realtime_alerts(status)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_alerts_ip ON realtime_alerts(ip)");

    // Create analysis_runs table for tracking exploit detection runs.
    $analysisRunsSql = <<<'SQL'
CREATE TABLE IF NOT EXISTS analysis_runs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,

  -- When and what was analyzed
  run_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  time_range TEXT NOT NULL,
  time_start TEXT NOT NULL,
  time_end TEXT NOT NULL,

  -- Configuration snapshot (JSON)
  risk_scoring_config TEXT NOT NULL,
  blocking_config TEXT NOT NULL,

  -- Git context
  git_commit TEXT,
  git_branch TEXT,
  git_dirty INTEGER DEFAULT 0,

  -- Summary statistics
  total_campaigns INTEGER DEFAULT 0,
  block_now_count INTEGER DEFAULT 0,
  block_maybe_count INTEGER DEFAULT 0,
  review_count INTEGER DEFAULT 0,
  allow_count INTEGER DEFAULT 0,

  -- Severity breakdown
  critical_count INTEGER DEFAULT 0,
  high_count INTEGER DEFAULT 0,
  medium_count INTEGER DEFAULT 0,
  low_count INTEGER DEFAULT 0,

  -- User notes
  notes TEXT,

  UNIQUE(run_at, time_start, time_end)
);
SQL;
    $this->db->exec($analysisRunsSql);

    // Create indexes for analysis_runs.
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_runs_time_range ON analysis_runs(time_range)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_runs_run_at ON analysis_runs(run_at)");
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_runs_git_commit ON analysis_runs(git_commit)");

    // Add run_id column to campaign_analysis if it doesn't exist.
    $campaignColumns = [];
    $result = $this->db->query("PRAGMA table_info(campaign_analysis)");
    if ($result) {
      while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
        $campaignColumns[] = $row['name'];
      }
    }

    if (!in_array('run_id', $campaignColumns)) {
      $this->db->exec("ALTER TABLE campaign_analysis ADD COLUMN run_id INTEGER REFERENCES analysis_runs(id)");
    }

    // Create index for campaign_analysis.run_id.
    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_campaign_run_id ON campaign_analysis(run_id)");

    // Get list of existing columns to avoid creating indexes on non-existent columns.
    $existingColumns = [];
    $result = $this->db->query("PRAGMA table_info(logs)");
    while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
      $existingColumns[] = $row['name'];
    }

    // Create composite index on (time, req_method) first - this can serve both time-only and time+method queries
    // This is more efficient than separate indexes and dramatically speeds up exploit command queries
    if (in_array('time', $existingColumns) && in_array('req_method', $existingColumns)) {
      $this->db->exec("CREATE INDEX IF NOT EXISTS idx_time_method ON logs(time, req_method) WHERE req_method IS NOT NULL");
    }

    // Plain index on time. idx_time_method is PARTIAL (WHERE req_method IS NOT
    // NULL), so it cannot serve predicates on time alone across all rows — a
    // COUNT/SELECT filtered purely by time (archive, gap detection, status,
    // time-windowed search) would otherwise full-scan the whole table.
    if (in_array('time', $existingColumns)) {
      $this->db->exec("CREATE INDEX IF NOT EXISTS idx_time ON logs(time)");
    }

    // Drop old idx_hostname if it exists (hostname column is unused and being removed)
    $this->db->exec("DROP INDEX IF EXISTS idx_hostname");

    // Create composite index on (client_ip, time) to optimize IP-based queries with time filtering and ordering
    // This eliminates the need for temp B-tree sorting when querying by IP and ordering by time
    if (in_array('client_ip', $existingColumns) && in_array('time', $existingColumns)) {
      $this->db->exec("CREATE INDEX IF NOT EXISTS idx_client_ip_time ON logs(client_ip, time) WHERE client_ip IS NOT NULL");
    }

    // Create indexes only for columns that exist.
    // Note: idx_req_method IS created for queries that filter only on req_method
    // Note: idx_client_ip is NOT created here since idx_client_ip_time covers client_ip queries
    $indexDefinitions = [
      'idx_req_method' => 'req_method',
      'idx_resp_status' => 'resp_status',
      'idx_log_type' => 'log_type',
      'idx_log_severity' => 'log_severity',
      'idx_program' => 'program',
      'idx_orig_host' => 'orig_host',
      'idx_country' => 'country',
      'idx_city' => 'city',
      'idx_base_path' => 'base_path',
    ];

    foreach ($indexDefinitions as $indexName => $columnName) {
      if (in_array($columnName, $existingColumns)) {
        $this->db->exec("CREATE INDEX IF NOT EXISTS $indexName ON logs($columnName) WHERE $columnName IS NOT NULL");
      }
    }
  }

  /**
   * Migrate database schema to add new columns and indexes.
   *
   * This adds new VIRTUAL columns and indexes to an existing database.
   * Safe to run multiple times - uses IF NOT EXISTS.
   *
   * @return array Statistics about the migration (columns_added, indexes_created)
   */
  public function migrateSchema(): array
  {
    $stats = ['columns_added' => 0, 'indexes_created' => 0];

    // Get list of existing columns.
    $existingColumns = [];
    $result = $this->db->query("PRAGMA table_info(logs)");
    while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
      $existingColumns[] = $row['name'];
    }

    // List of new columns to add. These are denormalized out of the data JSON
    // as VIRTUAL generated columns: computed on read, self-maintaining on sync,
    // and instant to add to an existing table (no backfill). Indexed ones below
    // give fast lookups; the correlation queries also ride idx_client_ip_time.
    $newColumns = [
      'program' => "TEXT GENERATED ALWAYS AS (json_extract(data, '\$.program')) VIRTUAL",
      'orig_host' => "TEXT GENERATED ALWAYS AS (json_extract(data, '\$.orig_host')) VIRTUAL",
      'message' => "TEXT GENERATED ALWAYS AS (json_extract(data, '\$.message')) VIRTUAL",
      'country' => "TEXT GENERATED ALWAYS AS (COALESCE(json_extract(data, '\$.geoip.country_code2'), json_extract(data, '\$.geoip.country_name'), json_extract(data, '\$.country'), json_extract(data, '\$.geo.country'))) VIRTUAL",
      'city' => "TEXT GENERATED ALWAYS AS (COALESCE(json_extract(data, '\$.geoip.city_name'), json_extract(data, '\$.city'), json_extract(data, '\$.geo.city'))) VIRTUAL",
      'base_path' => "TEXT GENERATED ALWAYS AS (json_extract(data, '\$.base_path')) VIRTUAL",
      // Drupal watchdog identity fields (login events carry the acting user).
      // Guarded with json_valid so occasional empty/malformed data rows yield
      // NULL instead of throwing during index builds or queries.
      'drupal_user' => "TEXT GENERATED ALWAYS AS (CASE WHEN json_valid(data) THEN json_extract(data, '\$.user') END) VIRTUAL",
      'uid' => "TEXT GENERATED ALWAYS AS (CASE WHEN json_valid(data) THEN json_extract(data, '\$.uid') END) VIRTUAL",
      'email' => "TEXT GENERATED ALWAYS AS (CASE WHEN json_valid(data) THEN json_extract(data, '\$.post.name') END) VIRTUAL",
      'site' => "TEXT GENERATED ALWAYS AS (CASE WHEN json_valid(data) THEN json_extract(data, '\$.site') END) VIRTUAL",
      // Request/edge fields useful for detection and correlation.
      'ja3_md5' => "TEXT GENERATED ALWAYS AS (CASE WHEN json_valid(data) THEN json_extract(data, '\$.tls_client_ja3_md5') END) VIRTUAL",
      'referer' => "TEXT GENERATED ALWAYS AS (CASE WHEN json_valid(data) THEN COALESCE(json_extract(data, '\$.referer'), json_extract(data, '\$.req_referer')) END) VIRTUAL",
      'datacenter' => "TEXT GENERATED ALWAYS AS (CASE WHEN json_valid(data) THEN json_extract(data, '\$.datacenter') END) VIRTUAL",
      'final_host' => "TEXT GENERATED ALWAYS AS (CASE WHEN json_valid(data) THEN json_extract(data, '\$.final_host') END) VIRTUAL",
      'time_elapsed' => "INTEGER GENERATED ALWAYS AS (CASE WHEN json_valid(data) THEN json_extract(data, '\$.time_elapsed') END) VIRTUAL",
    ];

    // Add missing columns.
    foreach ($newColumns as $columnName => $columnDef) {
      if (!in_array($columnName, $existingColumns)) {
        try {
          $this->db->exec("ALTER TABLE logs ADD COLUMN $columnName $columnDef");
          $stats['columns_added']++;
        }
        catch (PDOException $e) {
          // Column might already exist or other error - continue.
        }
      }
    }

    // Create indexes for new columns.
    // Note: message field has no index - LIKE '%text%' queries don't benefit from indexes.
    $indexes = [
      'idx_program' => 'program',
      'idx_orig_host' => 'orig_host',
      'idx_country' => 'country',
      'idx_city' => 'city',
      'idx_base_path' => 'base_path',
      'idx_drupal_user' => 'drupal_user',
      'idx_uid' => 'uid',
      'idx_email' => 'email',
      'idx_site' => 'site',
      // ja3_md5 is denormalized as a column but left unindexed: it spans
      // millions of access-log rows (a very expensive index) and the
      // fingerprint queries already run over the narrowed exploit set.
    ];

    foreach ($indexes as $indexName => $columnName) {
      $this->db->exec("CREATE INDEX IF NOT EXISTS $indexName ON logs($columnName) WHERE $columnName IS NOT NULL");
      $stats['indexes_created']++;
    }

    return $stats;
  }

  /**
   * Create a logs table in an attached schema that mirrors main.logs.
   *
   * Reads the live CREATE TABLE text from sqlite_master instead of keeping a
   * second copy of the DDL, so the clone carries every column main has,
   * including VIRTUAL generated columns added later by migrateSchema().
   * Identical column order is what lets SELECT * UNION ALL across main and
   * an archive shard line up.
   *
   * @param string $schema Attached schema name (e.g. 'arc')
   * @throws \RuntimeException If the main logs definition cannot be read
   */
  public function createLogsTableLike(string $schema): void
  {
    $sql = $this->db->query("SELECT sql FROM main.sqlite_master WHERE type = 'table' AND name = 'logs'")->fetchColumn();
    if (!is_string($sql) || $sql === '') {
      throw new \RuntimeException('Cannot read the logs table definition from the main database.');
    }
    $cloned = preg_replace(
      '/^\s*CREATE\s+TABLE\s+("logs"|`logs`|\[logs\]|logs)\b/i',
      "CREATE TABLE IF NOT EXISTS $schema.logs",
      $sql,
      1,
      $count
    );
    if ($count !== 1) {
      throw new \RuntimeException('Unexpected logs table definition: ' . substr($sql, 0, 60));
    }
    $this->db->exec($cloned);
  }

  /**
   * Names of the stored (non-generated) columns of main.logs, in table order.
   *
   * Generated columns cannot be written, and SELECT * expands them, so a row
   * copy between logs tables must name these columns explicitly.
   *
   * @return string[] Column names
   */
  public function getLogsStoredColumns(): array
  {
    $columns = [];
    $result = $this->db->query('PRAGMA main.table_xinfo(logs)');
    while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
      // hidden: 0 = ordinary, 2 = generated VIRTUAL, 3 = generated STORED.
      if ((int) $row['hidden'] === 0) {
        $columns[] = $row['name'];
      }
    }
    return $columns;
  }

  /**
   * Insert rows that already carry the stored logs columns, skipping ids
   * that exist.
   *
   * Plain CRUD for restoring backup dumps: rows are written exactly as given
   * (any stored column missing from a row becomes NULL) with no parsing or
   * field extraction, unlike insertLogs(), which expects raw API entries.
   *
   * @param array $rows Rows keyed by stored column name
   * @return int Rows actually inserted (existing ids are ignored)
   */
  public function insertStoredRows(array $rows): int
  {
    if (empty($rows)) {
      return 0;
    }
    $columns = $this->getLogsStoredColumns();
    $placeholders = implode(', ', array_map(fn($c) => ':' . $c, $columns));
    $stmt = $this->db->prepare(sprintf(
      'INSERT OR IGNORE INTO logs (%s) VALUES (%s)',
      implode(', ', $columns),
      $placeholders
    ));

    $this->db->exec('BEGIN IMMEDIATE');
    try {
      $inserted = 0;
      foreach ($rows as $row) {
        $params = [];
        foreach ($columns as $column) {
          $params[':' . $column] = $row[$column] ?? NULL;
        }
        $stmt->execute($params);
        $inserted += $stmt->rowCount();
      }
      $this->db->exec('COMMIT');
      return $inserted;
    }
    catch (\Throwable $e) {
      $this->db->exec('ROLLBACK');
      throw $e;
    }
  }

  /**
   * Insert log entries into database.
   *
   * Stores entire log as JSON. Generated columns automatically extract indexed fields.
   * Parses URL query parameters into url_arguments column for fast exploit detection.
   *
   * @param array $logs Array of log entries from SolarWinds API
   * @return array Array with 'inserted' count and 'fixed' count
   */
  public function insertLogs(array $logs): array
  {
    if (empty($logs)) {
      return ['inserted' => 0, 'fixed' => 0];
    }

    // Prepare statements once — they persist across transactions on this
    // connection, so we don't need to re-prepare per batch.
    $checkStmt = $this->db->prepare('SELECT 1 FROM logs WHERE id = :id LIMIT 1');

    $stmt = $this->db->prepare(<<<'SQL'
INSERT OR REPLACE INTO logs (
  id, time, data,
  client_ip, resp_status, req_user_agent, req_uri, orig_host,
  country, req_method, city, log_type, log_severity,
  program, message, url_arguments, base_path, cache_status, region
)
VALUES (
  :id, :time, :data,
  :client_ip, :resp_status, :req_user_agent, :req_uri, :orig_host,
  :country, :req_method, :city, :log_type, :log_severity,
  :program, :message, :url_arguments, :base_path, :cache_status, :region
)
SQL
    );

    // Batch into smaller transactions to cap how long the writer lock is
    // held in any one cycle. A single transaction covering thousands of rows
    // can exceed busy_timeout for a concurrent sync process waiting on the
    // lock; 500 rows keeps each batch in the ~500ms range.
    $batchSize = 500;
    $inserted = $fixed = 0;

    $batches = array_chunk($logs, $batchSize);
    $lastBatchIndex = count($batches) - 1;
    foreach ($batches as $i => $batch) {
      $batchResult = $this->insertLogBatch($batch, $checkStmt, $stmt);
      $inserted += $batchResult['inserted'];
      $fixed += $batchResult['fixed'];

      // Yield to other writers between batches. The ~1ms gap between commit
      // and the next beginTransaction is too brief for SQLite's busy-handler
      // polling cadence (settles to 25ms intervals) to reliably catch — a
      // sibling process can spend its entire 30s busy_timeout polling out of
      // phase. 10ms gives a deterministic release window the busy handler
      // will see within a single poll. Skip after the last batch.
      if ($i < $lastBatchIndex) {
        usleep(10000);
      }
    }

    return ['inserted' => $inserted, 'fixed' => $fixed];
  }

  /**
   * Insert one batch of logs inside a single transaction.
   *
   * Extracted from insertLogs() so the SQLite writer lock is held only for
   * the duration of one ~500-row batch, allowing concurrent sync processes
   * to interleave their own writes without exceeding busy_timeout.
   *
   * @param array $batch Subset of log entries to insert
   * @param \PDOStatement $checkStmt Prepared existence-check statement (reused across batches)
   * @param \PDOStatement $stmt Prepared INSERT statement (reused across batches)
   * @return array{inserted: int, fixed: int}
   */
  protected function insertLogBatch(array $batch, \PDOStatement $checkStmt, \PDOStatement $stmt): array
  {
    // Use BEGIN IMMEDIATE (not the default DEFERRED via beginTransaction)
    // because the first statement in this transaction is a SELECT, which
    // would otherwise start a read transaction. When a sibling process
    // holds the writer lock, SQLite refuses to upgrade the read txn to
    // write (the INSERT step) — it returns SQLITE_BUSY immediately with
    // no busy_timeout retry, because upgrade-retry could deadlock.
    // BEGIN IMMEDIATE acquires the writer lock up front, so this whole
    // batch is a write transaction from the start.
    $this->db->exec('BEGIN IMMEDIATE');
    try {
      $inserted = $fixed = 0;
      foreach ($batch as $log) {
        $logId = $log['id'] ?? '';

        // Fast check: does this ID already exist?
        $checkStmt->execute([':id' => $logId]);
        if ($checkStmt->fetchColumn() !== FALSE) {
          $checkStmt->closeCursor();
          // Already exists - skip expensive JSON processing
          continue;
        }
        $checkStmt->closeCursor();

        $message = $log['message'] ?? '';

        // Decode JSON once and handle errors inline.
        $logData = NULL;
        if (!empty($message)) {
          $logData = json_decode($message, TRUE);

          // If decode failed, try to fix malformed JSON.
          if (json_last_error() !== JSON_ERROR_NONE) {
            $fixed++;
            // Try to fix control characters by removing them.
            $cleanedMessage = preg_replace('/[\x00-\x1F\x7F]/u', '', $message);
            $logData = json_decode($cleanedMessage, TRUE);

            if (json_last_error() !== JSON_ERROR_NONE) {
              // Last resort: store the original as a JSON-escaped string.
              $message = json_encode(['raw' => $message, 'error' => json_last_error_msg()], JSON_INVALID_UTF8_SUBSTITUTE);
              $logData = NULL;
            }
            else {
              $message = $cleanedMessage;
            }
          }
        }

        // Inject URL arguments and base path into JSON data for fast exploit detection.
        if ($logData && isset($logData['req_uri'])) {
          $urlParts = $this->parseUriComponents($logData['req_uri']);
          if ($urlParts) {
            if ($urlParts['base_path'] !== NULL) {
              $logData['base_path'] = $urlParts['base_path'];
            }
            if ($urlParts['url_arguments'] !== NULL) {
              $logData['url_arguments'] = $urlParts['url_arguments'];
            }
          }
        }

        // Extract values for column storage BEFORE removing from JSON.
        // Handle both HTTP logs and Drupal logs with fallback chains.
        $extractedValues = [
          'client_ip' => NULL,
          'resp_status' => NULL,
          'req_user_agent' => NULL,
          'req_uri' => NULL,
          'orig_host' => NULL,
          'country' => NULL,
          'req_method' => NULL,
          'city' => NULL,
          'log_type' => NULL,
          'log_severity' => NULL,
          'program' => NULL,
          'message' => NULL,
          'url_arguments' => NULL,
          'base_path' => NULL,
          'cache_status' => NULL,
          'region' => NULL,
        ];

        if ($logData) {
          // Extract client_ip (HTTP: geoip.ip, Drupal: ip, fallback: client_ip)
          $extractedValues['client_ip'] = $logData['geoip']['ip'] ?? $logData['ip'] ?? $logData['client_ip'] ?? NULL;

          // Extract req_method (HTTP: req_method, Drupal: request_method, alternative: method)
          $extractedValues['req_method'] = $logData['req_method'] ?? $logData['request_method'] ?? $logData['method'] ?? NULL;

          // Extract country (multiple fallbacks for different log formats)
          $extractedValues['country'] = $logData['geoip']['country_code2']
            ?? $logData['geoip']['country_name']
            ?? $logData['country']
            ?? $logData['geo']['country']
            ?? NULL;

          // Extract city (multiple fallbacks)
          $extractedValues['city'] = $logData['geoip']['city_name']
            ?? $logData['city']
            ?? $logData['geo']['city']
            ?? NULL;

          // Extract region (multiple fallbacks)
          $extractedValues['region'] = $logData['geoip']['region_name']
            ?? $logData['region']
            ?? $logData['geo']['region']
            ?? NULL;

          // Extract other fields (with fallbacks for alternative field names)
          $extractedValues['resp_status'] = $logData['resp_status'] ?? NULL;
          $extractedValues['req_user_agent'] = $logData['req_user_agent'] ?? $logData['user_agent'] ?? NULL;
          $extractedValues['req_uri'] = $logData['req_uri'] ?? $logData['uri'] ?? NULL;
          $extractedValues['orig_host'] = $logData['orig_host'] ?? $logData['req_host'] ?? $logData['host'] ?? NULL;
          $extractedValues['log_type'] = $logData['type'] ?? NULL;
          $extractedValues['log_severity'] = $logData['severity'] ?? NULL;
          $extractedValues['program'] = $logData['program'] ?? NULL;
          $extractedValues['message'] = $logData['message'] ?? NULL;
          $extractedValues['base_path'] = $logData['base_path'] ?? NULL;
          $extractedValues['cache_status'] = $logData['cache_status'] ?? NULL;

          // Handle url_arguments (may be array, needs JSON encoding)
          if (isset($logData['url_arguments'])) {
            $extractedValues['url_arguments'] = is_array($logData['url_arguments'])
              ? json_encode($logData['url_arguments'])
              : $logData['url_arguments'];
          }

          // Strip extracted fields from JSON to reduce redundancy.
          unset(
            $logData['client_ip'],
            $logData['ip'],
            $logData['resp_status'],
            $logData['req_user_agent'],
            $logData['user_agent'],
            $logData['req_uri'],
            $logData['uri'],
            $logData['orig_host'],
            $logData['req_host'],
            $logData['host'],
            $logData['req_method'],
            $logData['request_method'],
            $logData['method'],
            $logData['url_arguments'],
            $logData['type'],
            $logData['severity'],
            $logData['program'],
            $logData['message'],
            $logData['base_path'],
            $logData['country'],
            $logData['city'],
            $logData['cache_status'],
            $logData['region']
          );

          // Remove from nested structures
          if (isset($logData['geoip'])) {
            unset(
              $logData['geoip']['country_code2'],
              $logData['geoip']['country_name'],
              $logData['geoip']['city_name'],
              $logData['geoip']['region_name'],
              $logData['geoip']['ip']
            );
            if (empty($logData['geoip'])) {
              unset($logData['geoip']);
            }
          }
          if (isset($logData['geo'])) {
            unset($logData['geo']['country'], $logData['geo']['city'], $logData['geo']['region']);
            if (empty($logData['geo'])) {
              unset($logData['geo']);
            }
          }

          // Use JSON_INVALID_UTF8_SUBSTITUTE to handle URIs with special characters.
          $message = json_encode($logData, JSON_INVALID_UTF8_SUBSTITUTE);
        }

        // Convert ISO 8601 time to unix timestamp for INTEGER storage
        $timeValue = $log['time'] ?? '';
        $unixTime = $timeValue ? strtotime($timeValue) : 0;

        $stmt->execute([
          ':id' => $log['id'] ?? '',
          ':time' => $unixTime,
          ':data' => $message,
          ':client_ip' => $extractedValues['client_ip'],
          ':resp_status' => $extractedValues['resp_status'],
          ':req_user_agent' => $extractedValues['req_user_agent'],
          ':req_uri' => $extractedValues['req_uri'],
          ':orig_host' => $extractedValues['orig_host'],
          ':country' => $extractedValues['country'],
          ':req_method' => $extractedValues['req_method'],
          ':city' => $extractedValues['city'],
          ':log_type' => $extractedValues['log_type'],
          ':log_severity' => $extractedValues['log_severity'],
          ':program' => $extractedValues['program'],
          ':message' => $extractedValues['message'],
          ':url_arguments' => $extractedValues['url_arguments'],
          ':base_path' => $extractedValues['base_path'],
          ':cache_status' => $extractedValues['cache_status'],
          ':region' => $extractedValues['region'],
        ]);

        $inserted++;
      }

      // Use exec('COMMIT') to match exec('BEGIN IMMEDIATE') above — PDO's
      // commit() only knows about transactions started via beginTransaction().
      $this->db->exec('COMMIT');
      return ['inserted' => $inserted, 'fixed' => $fixed];
    }
    catch (PDOException $e) {
      $this->db->exec('ROLLBACK');
      throw new \RuntimeException('Failed to insert logs: ' . $e->getMessage());
    }
  }

  /**
   * Execute a simple SQL query.
   *
   * @param string $sql SQL query to execute
   * @return StatementWrapper Fluent statement wrapper for chaining
   */
  public function query(string $sql): StatementWrapper
  {
    return new StatementWrapper($this->db->query($sql));
  }

  /**
   * Prepare a SQL statement for execution.
   *
   * @param string $sql SQL query with placeholders
   * @return StatementWrapper Fluent statement wrapper for chaining
   */
  public function prepare(string $sql): StatementWrapper
  {
    return new StatementWrapper($this->db->prepare($sql));
  }

  /**
   * Execute a SQL statement with parameters.
   *
   * @param string $sql SQL query with placeholders
   * @param array $params Parameters to bind
   * @return StatementWrapper Fluent statement wrapper for chaining
   */
  public function execute(string $sql, array $params = []): StatementWrapper
  {
    $stmt = $this->db->prepare($sql);
    $stmt->execute($params);
    return new StatementWrapper($stmt);
  }

  /**
   * Execute a SQL statement directly (for DDL commands).
   *
   * @param string $sql SQL command to execute
   * @return int Number of affected rows
   */
  public function exec(string $sql): int
  {
    return $this->db->exec($sql);
  }

  /**
   * Begin a database transaction.
   *
   * @return self For method chaining
   */
  public function beginTransaction(): self
  {
    $this->db->beginTransaction();
    return $this;
  }

  /**
   * Commit the current transaction.
   *
   * @return self For method chaining
   */
  public function commit(): self
  {
    $this->db->commit();
    return $this;
  }

  /**
   * Roll back the current transaction.
   *
   * @return self For method chaining
   */
  public function rollBack(): self
  {
    $this->db->rollBack();
    return $this;
  }

  /**
   * Get the ID of the last inserted row.
   *
   * @return string Last insert ID
   */
  public function lastInsertId(): string
  {
    return $this->db->lastInsertId();
  }

  /**
   * Parse URI components into base path and URL arguments.
   *
   * Parses the URI once and extracts both the base path (path portion)
   * and URL arguments (query parameters). This is more efficient than
   * parsing the URL multiple times.
   *
   * @param string $uri Request URI
   * @return array|null Array with 'base_path' and 'url_arguments', or NULL
   */
  protected function parseUriComponents(string $uri): ?array
  {
    // Parse URL once.
    $parts = parse_url($uri);

    if ($parts === FALSE) {
      return NULL;
    }

    $result = [
      'base_path' => NULL,
      'url_arguments' => NULL,
    ];

    // Extract base path.
    if (isset($parts['path']) && !empty($parts['path'])) {
      $result['base_path'] = $parts['path'];
    }

    // Extract and parse query parameters.
    if (isset($parts['query']) && !empty($parts['query'])) {
      // parse_str() honors PHP's max_input_vars (default 1000): a request with
      // more parameters truncates silently AND emits a warning per row. A
      // parameter-enumeration attack does exactly this. Count the parameters
      // first; skip the full parse for pathological requests to avoid the
      // warning flood, and record the count so the flood stays visible as a
      // signal. The 900 threshold leaves headroom under the 1000 cap for
      // nested params that inflate the real count.
      $paramCount = substr_count($parts['query'], '&') + 1;
      if ($paramCount >= 900) {
        $result['url_arguments'] = ['__param_flood__' => $paramCount];
      }
      else {
        parse_str($parts['query'], $params);
        $result['url_arguments'] = $params;
      }
    }

    return $result;
  }

}
