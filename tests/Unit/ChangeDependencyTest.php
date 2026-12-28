<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Tests\Unit;

use Nandan108\Attrecord\Attribute\Check;
use Nandan108\Attrecord\Attribute\Column;
use Nandan108\Attrecord\Attribute\ForeignKey;
use Nandan108\Attrecord\Attribute\Table;
use Nandan108\Attrecord\Dialect\MysqlDialect;
use Nandan108\Attrecord\Enum\ColumnType;
use Nandan108\Attrecord\Enum\ForeignKeyAction;
use Nandan108\Attrecord\Enum\GeneratedColumnMode;
use Nandan108\Attrecord\Record;
use Nandan108\Attrecord\Schema\TableSchema;
use Nandan108\AttrecordMigrations\Diff\SchemaDiffer;
use Nandan108\AttrecordMigrations\Emit\MysqlAlterEmitter;
use Nandan108\AttrecordMigrations\Live\LiveColumn;
use Nandan108\AttrecordMigrations\Live\LiveTable;
use Nandan108\AttrecordMigrations\Normalize\MysqlColumnNormalizer;
use Nandan108\AttrecordMigrations\Plan\ChangeClass;
use Nandan108\AttrecordMigrations\Plan\Plan;
use PHPUnit\Framework\TestCase;

#[Table(name: 'dep_parent')]
final class DepParentRecord extends Record
{
    #[Column(ColumnType::BigIntUnsigned, autoIncrement: true)]
    public ?int $id = null;
}

#[Table(name: 'dep_child')]
#[ForeignKey(column: 'parent_id', references: DepParentRecord::class, onDelete: ForeignKeyAction::SetNull)]
#[Check('span', 'low <= high')]
final class DepChildRecord extends Record
{
    #[Column(ColumnType::BigIntUnsigned, autoIncrement: true)]
    public ?int $id = null;

    #[Column(ColumnType::BigIntUnsigned, nullable: true)]
    public ?int $parent_id = null;

    #[Column(ColumnType::Int, default: 0)]
    public int $low = 0;

    #[Column(ColumnType::Int, default: 0)]
    public int $high = 0;

    #[Column(ColumnType::Int, nullable: true, generatedAs: 'high - low', generatedMode: GeneratedColumnMode::Virtual)]
    public ?int $width = null;
}

/** Which statements the differ knows to rely on which, on the engine that refuses the most. */
final class ChangeDependencyTest extends TestCase
{
    /**
     * @param array<string, LiveColumn> $columns  child columns that differ from the declaration
     * @param list<string>              $without  child columns the live table lacks
     * @param list<string>              $parentPk
     *
     * @return array<string, string> held change => the change it waits for
     */
    private static function held(array $columns, ChangeClass $allow = ChangeClass::Safe, array $without = [], array $parentPk = ['id']): array
    {
        $live = array_diff_key([
            'id'        => new LiveColumn('id', 'bigint(20) unsigned', false, null, true),
            'parent_id' => new LiveColumn('parent_id', 'bigint(20) unsigned', true, null, false),
            'low'       => new LiveColumn('low', 'int(11)', false, '0', false),
            'high'      => new LiveColumn('high', 'int(11)', false, '0', false),
            'width'     => new LiveColumn('width', 'int(11)', true, null, false, '`high` - `low`'),
            ...$columns,
        ], array_flip($without));

        $dialect = new MysqlDialect();
        $differ = new SchemaDiffer(new MysqlColumnNormalizer(), new MysqlAlterEmitter($dialect), $dialect);
        $parent = new LiveTable('dep_parent', ['id' => new LiveColumn('id', 'bigint(20) unsigned', false, null, true)], $parentPk, [], []);
        $plan = new Plan([
            ...$differ->diffTable(TableSchema::fromClass(DepParentRecord::class), $parent),
            ...$differ->diffTable(TableSchema::fromClass(DepChildRecord::class), new LiveTable('dep_child', $live, ['id'], [], [])),
        ]);

        $map = [];
        foreach ($plan->heldBack($allow) as $h) {
            $map[$h->change->kind] = trim($h->waitsFor->kind.' '.$h->waitsFor->subject);
        }

        return $map;
    }

    public function testNothingIsHeldWhenTheMissingConstraintsAreAllThatDiffers(): void
    {
        self::assertSame([], self::held([]));
    }

    public function testAForeignKeyWaitsForAMatchingType(): void
    {
        // Signedness alone makes MySQL refuse the pairing, though both are BIGINT.
        $signed = new LiveColumn('parent_id', 'bigint(20)', true, null, false);
        self::assertSame(['add_foreign_key' => 'modify_column parent_id'], self::held(['parent_id' => $signed]));
        self::assertSame([], self::held(['parent_id' => $signed], ChangeClass::Destructive));
    }

    public function testAForeignKeyWaitsForAPrimaryKeyToReference(): void
    {
        self::assertSame(['add_foreign_key' => 'manual id'], self::held([], parentPk: ['other']));
        self::assertSame([], self::held([], parentPk: ['id', 'other']), 'a live key that leads with the column serves');
    }

    public function testACheckAndAGeneratedColumnWaitForTheColumnsTheyName(): void
    {
        $text = new LiveColumn('low', 'text', false, null, false);
        self::assertSame(
            ['add_column' => 'modify_column low', 'add_check' => 'modify_column low'],
            self::held(['low' => $text], without: ['width']),
        );
    }

    public function testAnIntegerNarrowingHoldsNoCheckOrGeneratedColumnBack(): void
    {
        $wide = new LiveColumn('low', 'bigint(20)', false, '0', false);
        self::assertSame([], self::held(['low' => $wide], without: ['width']));
    }

    public function testAColumnDropWaitsWhileAGeneratedColumnStillComputesFromIt(): void
    {
        $columns = [
            'gone'  => new LiveColumn('gone', 'int(11)', true, null, false),
            'width' => new LiveColumn('width', 'int(11)', true, null, false, '`high` - `gone`'),
        ];
        self::assertSame(['drop_column' => 'modify_column width'], self::held($columns, ChangeClass::Destructive));
        self::assertSame([], self::held($columns, ChangeClass::Assisted));
    }
}
