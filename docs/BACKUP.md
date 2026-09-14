# Backup and Restore

The `backup` command writes the log history as one compressed JSON-lines file
per day, and `restore` reads those files back. Together they give a compact,
restorable copy of the whole database without backing up the database file
itself.

## Why not back up logs.db

Every row in `logs` is fully described by its stored columns plus the leftover
`data` blob. Indexes and generated columns are derived from those and rebuild
on their own. The SQLite file is mostly index and page overhead, and it is
rewritten every hour by the sync, so file-level backup tools re-copy the
whole thing every time.

Measured on real data, one row costs about 1,380 bytes in SQLite and about
110 bytes as gzipped JSON lines. A day of logs is a few hundred megabytes; the
full history is a few gigabytes. Each day's file is immutable once written, so
the dump directory is cheap to keep a second copy of and never needs
re-copying.

## Configuration

In `~/.solarwinds.yml`:

```yaml
backup:
  enabled: true                       # off by default
  storage: /path/to/backup            # where the daily files live (e.g. a NAS mount)
  settle_days: 2                      # only dump days at least this old
```

`settle_days` keeps the most recent days out of the backup until the hourly
syncs have had time to fill them. Two days is a comfortable margin.

## What backup does

Run `solarwinds backup` (typically from cron). For each UTC day from the
earliest log on hand up to the settle boundary, if `logs-YYYY-MM-DD.jsonl.gz`
does not exist in storage yet, it:

1. Streams that day's rows, hot table and archived shards alike, into a
   gzipped file on local disk. One JSON object per line, holding every stored
   column. The `data` blob is kept verbatim as a string so a restore writes it
   back byte-for-byte.
2. Copies the finished file to storage and verifies the copy by SHA-256.
3. Registers it in the `backup_files` table (reporting only).

Days already present are skipped, so a nightly run dumps only what has settled
since the last run, and the first run backfills the whole history. `--days=N`
caps how many days one run writes, to pace a backfill. `--dry-run` lists the
days that would be written.

Days with no rows get no file and are re-checked next run. A day is dumped
once: if you later repair a gap inside an already-dumped day, delete that
day's file and run `backup` again.

The command takes the shared maintenance lock, like a sync, so an archive's
VACUUM cannot start mid-dump. It exits non-zero if any day fails, with the
failures in the error so cron mail shows them even under `-q`.

## What restore does

`solarwinds restore` reads every `logs-YYYY-MM-DD.jsonl.gz` in
`backup.storage` (or `--from=DIR`) and inserts the rows, skipping ids that
already exist. `--since` and `--until` select a range of days. `--dry-run`
lists the files.

Restore works from the files alone. It does not consult the registry table, so
a database rebuilt from scratch restores fine:

```bash
solarwinds restore                      # everything in backup.storage
solarwinds sync --14d                   # then refill the days newer than the backup
solarwinds archive                      # move restored old days back into shards
```

Restored rows land in the hot table. Days older than `archive.local_keep_days`
move back into shards on the next archive run, so a lost shard is recovered by
restoring its days and archiving.

## Relationship to the archive

Shards (see [ARCHIVE.md](ARCHIVE.md)) and dumps have different jobs. Shards
are the queryable cold tier: attached and unioned into wide-range queries in
place, which is why they keep SQLite's indexes and cost about six times more
space than the same rows dumped. Dumps are the backup of record for the whole
history, hot and cold. Because a shard is derivable from its days' dumps, only
the dump directory needs a second copy off the primary storage.

## Cron

Run nightly, after the archive:

```cron
35 4 * * *  solarwinds backup -n -q
```

## File format

Each line is one JSON object with the stored columns of the `logs` table, for
example:

```json
{"id":"2034071933808738331","time":1788897798,"retrieved_at":1788898631,"data":"{\"timestamp\":\"2026-09-08T21:17:57\",...}","client_ip":"203.0.113.9","resp_status":403,"req_user_agent":"...","req_uri":"/path","orig_host":"example.com","country":"US","req_method":"GET","city":"ashburn","log_type":null,"log_severity":null,"program":null,"message":null,"url_arguments":null,"base_path":"/path","cache_status":"ERROR","region":"VA"}
```

The column set is whatever `logs` has at dump time, so files written after a
schema change carry the new columns, and restore fills any column a file lacks
with NULL.
