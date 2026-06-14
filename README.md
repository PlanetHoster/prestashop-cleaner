# prestashop-cleaner

A CLI maintenance tool for PrestaShop databases. Backs up the database to S3, then purges bloated log and statistics tables using configurable date, row-count and size thresholds.

Designed to run as a cron job on shared hosting environments where direct DB access and a working PHP CLI are available, but root access and system cron tooling may not be.

## Table of Contents

- [prestashop-cleaner](#prestashop-cleaner)
  - [Table of Contents](#table-of-contents)
  - [Requirements](#requirements)
  - [Installation](#installation)
    - [Running with an alternate PHP version](#running-with-an-alternate-php-version)
    - [Setting a cron job](#setting-a-cron-job)
  - [Configuration](#configuration)
  - [Usage](#usage)
    - [Run the full pipeline (default)](#run-the-full-pipeline-default)
    - [Run individual commands](#run-individual-commands)
    - [Verbosity](#verbosity)
  - [Commands](#commands)
  - [Pipeline](#pipeline)
  - [Retention Policy](#retention-policy)
    - [Target Tables](#target-tables)
  - [Faceted Search (`ps_layered_filter_block`)](#faceted-search-ps_layered_filter_block)
  - [License](#license)
  - [Credits](#credits)

## Requirements

- PHP >= 7.2.5
  - Required extensions: pdo_mysql, xmlwriter
- `composer` available in PATH
- `mysqldump` available in PATH
- A running PrestaShop installation (1.6+)
- An S3-compatible storage bucket

## Installation

```bash
git clone https://github.com/PlanetHoster/prestashop-cleaner.git
cd prestashop-cleaner
composer install
cp .env.example .env
```

Then edit `.env` with your values.

You can then test it with the command:

```bash
bin/console config:show
```

### Running with an alternate PHP version

If your system's default PHP version is below 7.2.5, you can manually specify a higher version (CloudLinux example).

First, check which versions are available on your server:

```bash
ls /opt/alt/ | grep php
```

Then, run your command using the absolute path to that version, manually enabling the required extensions:

```bash
/opt/alt/php80/usr/bin/php -d extension=pdo.so -d extension=pdo_mysql.so -d extension=xmlwriter.so bin/console config:show
```

For convenience, you can define an **alias** in your `~/.bashrc` file to make this version your default for this project:

```bash
# Add to ~/.bashrc and run 'source ~/.bashrc' to apply
alias php80='/opt/alt/php80/usr/bin/php \
  -d extension=pdo.so \
  -d extension=pdo_mysql.so \
  -d extension=xmlwriter.so'

# Now you can just use:
php80 bin/console config:show
```

### Setting a cron job

When setting up a cron job, it is best practice to use **absolute paths** for both the PHP binary and the script. This ensures that changes to the server's default PHP version won't break your script.

**Example: Running at 3:00 AM every Sunday (PHP 8.0 CloudLinux)**

```bash
MAILTO=reports@domain.com
0 3 * * 0 /opt/alt/php80/usr/bin/php -d extension=pdo.so -d extension=pdo_mysql.so -d extension=xmlwriter.so /home/username/prestashop-cleaner/bin/console 2>&1
```

## Configuration

```dotenv
# --- PrestaShop Configuration ---
# The path to your PrestaShop root directory
# (e.g., /var/www/html or ../public_html)
# (Supports ~ for home directory)
PS_PATH="~/public_html"

# --- Retention Policy ---
# Maximum number of rows to keep in log tables
LOG_RETENTION_ROWS=500000
# Maximum age of logs in days
LOG_RETENTION_DAYS=365
# Truncate ps_layered_filter_block if it exceeds this size in MB (0 = disabled)
FACETED_SEARCH_MAX_MB=512
# Maximum number of backups to keep (0 to keep all backups)
BACKUP_RETENTION_NUMBER=3

# --- Backups ---
# Local directory for temporary backup files
# (Supports ~ for home directory)
LOCAL_BACKUP_PATH="~/backups-prestashop-cleaner"
# Distant directory for backups
DISTANT_BACKUP_PATH="private/backups-prestashop-cleaner"
# Compress backups in gzip
BACKUP_COMPRESS=false

# --- Cleanup ---
# Maximum rows to clean per batch
CLEANUP_BATCH_SIZE=25000
# Milliseconds of rest between batches
CLEANUP_SLEEP_MS=0

# --- Remote Storage (S3) ---
# Used for offloading backups before truncating
S3_ENDPOINT="https://ht2-storage.n0c.com:5443"
S3_REGION="ht2-storage"
S3_ACCESS_KEY="your_s3_key"
S3_SECRET_KEY="your_s3_secret"
S3_BUCKET="your_bucket_name"
```

## Usage

### Run the full pipeline (default)

```bash
php bin/console
# or explicitly:
php bin/console run
```

### Run individual commands

```bash
php bin/console config:show    # Check resolved config and DB connection
php bin/console db:stats       # Show current table sizes
php bin/console db:backup      # Dump the database locally
php bin/console s3:upload      # Upload the dump to S3
php bin/console s3:prune       # Rotate old S3 backups
php bin/console db:clean       # Purge log tables
```

### Verbosity

```bash
php bin/console        # Default: headers, results table, errors
php bin/console -v     # Verbose: per-table decisions, row counts, S3 activity
php bin/console -vv    # Debug: purge step detail, shell output, mysqldump command
```

## Commands

| Command       | Purpose                                                                        |
| ------------- | ------------------------------------------------------------------------------ |
| `config:show` | Display resolved config and DB connection info. Runs automatically at startup. |
| `db:stats`    | Show current row count and size of target tables.                              |
| `db:backup`   | Dump the database to a local `.sql` or `.sql.gz` file.                         |
| `s3:upload`   | Upload the local dump to S3, then delete the local file.                       |
| `s3:prune`    | Rotate S3 backups, keeping only the N most recent.                             |
| `db:clean`    | Purge bloated log/stats tables and handle Faceted Search.                      |
| `run`         | Default: chains the full pipeline in order.                                    |
| `run:summary` | Print execution report. Runs automatically after every command.                |

## Pipeline

```
config:show (auto)
    |
db:stats      -> snapshot table sizes before any changes
    |
db:backup     -> safety net before touching the DB
    |
s3:upload     -> move the backup to the cloud
    |
s3:prune      -> rotate old backups
    |
db:clean      -> purge log tables
    |
run:summary (auto)
```

Any command failure aborts the pipeline. `db:clean` never runs without a successful backup.

## Retention Policy

Two independent thresholds control log table cleanup:

- `LOG_RETENTION_DAYS` — deletes rows older than N days
- `LOG_RETENTION_ROWS` — keeps only the N most recent rows by primary key

Both apply per table. Setting either to `0` disables that check. Setting both log retentions to `0` triggers a full `TRUNCATE`.

### Target Tables

| Table                     | Date Column               |
| ------------------------- | ------------------------- |
| `ps_connections`          | `date_add`                |
| `ps_connections_source`   | `date_add`                |
| `ps_log`                  | `date_add`                |
| `ps_statssearch`          | `date_add`                |
| `ps_pagenotfound`         | `date_add`                |
| `ps_guest`                | _(row count only)_        |
| `ps_layered_filter_block` | _(size-based, see below)_ |

## Faceted Search (`ps_layered_filter_block`)

This table is handled separately. Its bloat comes from large serialized blobs, not row count — a table with 400k rows can easily be 5+ GB.

Action is triggered when the table exceeds `FACETED_SEARCH_MAX_MB`. Strategy depends on PrestaShop version:

| PS Version           | Strategy                                                                  |
| -------------------- | ------------------------------------------------------------------------- |
| 9.0+                 | `prestashop:search:index --full` via CLI, fallback to TRUNCATE on failure |
| 8.x and below        | TRUNCATE + reminder to reindex from back-office                           |
| Module not installed | TRUNCATE silently                                                         |

> After truncating on PS 8.x, reindex manually: **Back-office > Modules > Faceted Search > Index**.

## License

This project is licensed under the GNU General Public License v3.0.

## Credits

Developed by Fabrice Quenneville.

Special thanks to any libraries, APIs, or contributors.