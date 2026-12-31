<?php

namespace App\Update;

/**
 * This server cannot dump the configured database: no dump tool for it is
 * installed, or the database is of a kind this application cannot dump.
 */
final class DatabaseBackupUnavailable extends \RuntimeException
{
}
