<?php

namespace App\Backup;

use RuntimeException;

/** A backup could not be made, or was refused before anything was restored. */
class BackupFailed extends RuntimeException {}
