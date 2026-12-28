<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Tests\Integration;

use Nandan108\AttrecordMigrations\Tests\Integration\Cases\HeldChangeCases;
use Nandan108\AttrecordMigrations\Tests\Support\PgsqlIntegrationTestCase;

/** @group Pgsql */
final class HeldChangePgsqlTest extends PgsqlIntegrationTestCase
{
    use HeldChangeCases;

    protected function altersInPlace(): bool
    {
        return true;
    }

    protected function q(string $identifier): string
    {
        return '"'.$identifier.'"';
    }
}
