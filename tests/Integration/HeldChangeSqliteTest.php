<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Tests\Integration;

use Nandan108\AttrecordMigrations\Tests\Integration\Cases\HeldChangeCases;
use Nandan108\AttrecordMigrations\Tests\Support\SqliteIntegrationTestCase;

/** @group Sqlite */
final class HeldChangeSqliteTest extends SqliteIntegrationTestCase
{
    use HeldChangeCases;

    protected function altersInPlace(): bool
    {
        return false;
    }

    protected function q(string $identifier): string
    {
        return '"'.$identifier.'"';
    }
}
