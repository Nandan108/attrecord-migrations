<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Tests\Fixtures;

use Nandan108\Attrecord\Attribute\Column;
use Nandan108\Attrecord\Attribute\ForeignKey;
use Nandan108\Attrecord\Attribute\Table;
use Nandan108\Attrecord\Enum\ColumnType;
use Nandan108\Attrecord\Record;

/** A table that does not exist yet, referencing a column whose conversion is still pending. */
#[Table(name: 'mig_held_notes')]
#[ForeignKey(column: 'group_code', references: 'mig_held_groups', referencesColumn: 'code')]
final class HeldNoteRecord extends Record
{
    #[Column(ColumnType::BigIntUnsigned, autoIncrement: true)]
    public ?int $id = null;

    #[Column(ColumnType::BigInt, nullable: true)]
    public ?int $group_code = null;
}
