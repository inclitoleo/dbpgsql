<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Integration;

use Inclitoleo\Pgsql\Database;
use Inclitoleo\Pgsql\Tests\TestDatabase;
use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected Database $db;

    protected function setUp(): void
    {
        $this->db = Database::connect(TestDatabase::url());
        TestDatabase::reset($this->db);
    }

    /**
     * @return list<mixed>
     */
    protected function names(): array
    {
        return $this->db->table('account')->orderBy('id')->pluck('name');
    }
}
