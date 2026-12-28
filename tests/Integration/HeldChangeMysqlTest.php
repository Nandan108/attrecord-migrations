<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Tests\Integration;

use Nandan108\AttrecordMigrations\Tests\Integration\Cases\HeldChangeCases;
use Nandan108\AttrecordMigrations\Tests\Support\MysqlIntegrationTestCase;

/** @group Mysql */
final class HeldChangeMysqlTest extends MysqlIntegrationTestCase
{
    use HeldChangeCases;

    protected function altersInPlace(): bool
    {
        return true;
    }
}
