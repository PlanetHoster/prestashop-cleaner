# Creation Notes — prestashop-cleaner

## Table of Contents

- [Creation Notes — prestashop-cleaner](#creation-notes--prestashop-cleaner)
  - [Table of Contents](#table-of-contents)
  - [Commands](#commands)
  - [Process](#process)
  - [Key Design Decisions](#key-design-decisions)

## Commands

| Class Name        | File Path                          | CLI Command | Purpose                                   |
| ----------------- | ---------------------------------- | ----------- | ----------------------------------------- |
| ConfigShowCommand | src/Commands/ConfigShowCommand.php | config:show | Debugging: Check .env and PS paths.       |
| DbBackupCommand   | src/Commands/DbBackupCommand.php   | db:backup   | Dump the DB to a local .sql file.         |
| S3UploadCommand   | src/Commands/S3UploadCommand.php   | s3:upload   | Move local dumps to S3.                   |
| S3PruneCommand    | src/Commands/S3PruneCommand.php    | s3:prune    | Delete old backups from S3 (keep last 3). |
| DbCleanCommand    | src/Commands/DbCleanCommand.php    | db:clean    | Truncate/Delete those messy log tables.   |
| RunAllCommand     | src/Commands/RunAllCommand.php     | run         | Default: Chains all the above.            |

## Process

```bash
mkdir -p prestashop-cleaner
cd prestashop-cleaner

# Init project
composer init
composer require symfony/console:^5.4
composer require symfony/process:^5.4
composer require vlucas/phpdotenv:^5.6
composer require aws/aws-sdk-php:~3.337.0

# Project skeleton
mkdir -p bin src/Commands src/Utility misc

# Entrypoint
code bin/console
chmod +x bin/console

# Config files
code .gitignore
code .env.example

# Base and utilities
code src/Commands/BaseCommand.php
code src/Utility/PrestaConfig.php
code src/Utility/S3Factory.php
code src/Utility/ScriptState.php

# Commands
code src/Commands/ConfigShowCommand.php
code src/Commands/DbStatsCommand.php
code src/Commands/DbBackupCommand.php
code src/Commands/DbCleanCommand.php
code src/Commands/S3UploadCommand.php
code src/Commands/S3PruneCommand.php
code src/Commands/RunAllCommand.php
code src/Commands/SummaryCommand.php
```

## Key Design Decisions

- **Symfony 5.4 (LTS) over 6/7** — Pinned to 5.4 for maximum compatibility with PHP 7.4.
- **aws-sdk-php** - Pinned to 3.337.0 also for php 7.4 compatibility even if CVE PKSA-dxyf-6n16-t87m must be ignored on this version.
