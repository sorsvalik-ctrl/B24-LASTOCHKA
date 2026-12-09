<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Migrator;

function freshTestDb(): Database
{
    $db = new Database('sqlite::memory:');
    (new Migrator($db))->migrate(APP_ROOT . '/migrations/sqlite');

    return $db;
}
