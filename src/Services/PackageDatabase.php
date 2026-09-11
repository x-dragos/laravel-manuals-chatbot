<?php

namespace ManualsChatbot\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final class PackageDatabase
{
    public function __construct(private readonly DatabaseManager $database, private readonly Settings $settings) {}

    public function connection(): Connection
    {
        $connection = $this->database->connection($this->settings->connection());
        if ($connection->getDriverName() !== 'pgsql') {
            throw new LogicException('Manuals require the configured PostgreSQL connection.');
        }

        return $connection;
    }
}
