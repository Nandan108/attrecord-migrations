<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Tests\Fixtures;

use Nandan108\Attrecord\Attribute\Column;
use Nandan108\Attrecord\Attribute\Index;
use Nandan108\Attrecord\Attribute\Table;
use Nandan108\Attrecord\Enum\ColumnType;
use Nandan108\Attrecord\Record;

/** Its live table has a `code` of another type, and lacks `rank`, which has no default to add it with. */
#[Table(name: 'mig_held_articles')]
#[Index('idx_held_rank', columns: ['rank'])]
#[Index('idx_held_label', columns: ['label'])]
final class HeldArticleRecord extends Record
{
    #[Column(ColumnType::BigIntUnsigned, autoIncrement: true)]
    public ?int $id = null;

    #[Column(ColumnType::BigInt, nullable: true)]
    public ?int $code = null;

    #[Column(ColumnType::Int)]
    public int $rank = 0;

    #[Column(ColumnType::VarChar, length: 32)]
    public string $label = '';
}
