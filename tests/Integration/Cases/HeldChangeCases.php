<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Tests\Integration\Cases;

use Nandan108\Attrecord\Record;
use Nandan108\AttrecordMigrations\Plan\ChangeClass;
use Nandan108\AttrecordMigrations\Plan\HeldChange;
use Nandan108\AttrecordMigrations\Plan\Plan;
use Nandan108\AttrecordMigrations\SchemaMigrator;
use Nandan108\AttrecordMigrations\Tests\Fixtures\HeldArticleRecord;
use Nandan108\AttrecordMigrations\Tests\Fixtures\HeldGroupRecord;
use Nandan108\AttrecordMigrations\Tests\Fixtures\HeldNoteRecord;
use Nandan108\AttrecordMigrations\Tests\Fixtures\HeldTagRecord;
use Nandan108\AttrecordMigrations\Tests\Fixtures\RefTargetRecord;

/**
 * A change that relies on one the ceiling withheld is withheld too, and nothing else is.
 *
 * Every case applies at the default ceiling the way an unattended boot does, where a statement the
 * engine refuses would throw on this run and on each one after it.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 *
 * @phpstan-require-implements \Nandan108\AttrecordMigrations\Tests\Support\BackendIntegrationTest
 */
trait HeldChangeCases
{
    /** Whether this engine adds foreign keys to, and converts columns of, an existing table. */
    abstract protected function altersInPlace(): bool;

    private function heldMigrator(): SchemaMigrator
    {
        return new SchemaMigrator(Record::connection());
    }

    /**
     * @param list<HeldChange> $held
     *
     * @return array<string, string> held change => the change it waits for
     */
    private static function heldMap(array $held): array
    {
        $map = [];
        foreach ($held as $h) {
            $map[$h->change->kind.' '.$h->change->subject] = $h->waitsFor->kind.' '.$h->waitsFor->subject;
        }

        return $map;
    }

    private static function hasChange(Plan $plan, string $kind, string $table): bool
    {
        foreach ($plan->changes as $change) {
            if ($change->kind === $kind && $change->table === $table) {
                return true;
            }
        }

        return false;
    }

    public function testAnIndexOverAColumnThatCannotBeAddedWaitsAndTheRestRuns(): void
    {
        static::$session->exec('CREATE TABLE mig_held_articles (id BIGINT NOT NULL PRIMARY KEY, code BIGINT, label VARCHAR(32) NOT NULL)');
        $migrator = $this->heldMigrator();
        $models = [HeldArticleRecord::class, RefTargetRecord::class];

        $plan = $migrator->plan($models);
        self::assertSame(['create_index idx_held_rank' => 'manual rank'], self::heldMap($plan->heldBack()));

        $run = $migrator->apply($plan);
        $again = $migrator->plan($models);
        $migrator->apply($again);

        self::assertFalse(self::hasChange($again, 'create_table', 'mig_ref_targets'), 'a table later in the plan was created');
        $indexes = array_filter($again->changes, static fn ($c): bool => 'create_index' === $c->kind);
        self::assertSame(['idx_held_rank'], array_values(array_map(static fn ($c): string => $c->subject, $indexes)), 'only the index with no column is left');

        $recorded = array_values(array_filter($run->statements_json, static fn (array $o): bool => isset($o['waits_for'])));
        self::assertCount(1, $recorded);
        self::assertSame('manual mig_held_articles.rank', $recorded[0]['waits_for']);
    }

    public function testAForeignKeyWaitsForItsColumnsConversionThenFollowsIt(): void
    {
        static::$session->exec('CREATE TABLE mig_held_tags (id BIGINT NOT NULL PRIMARY KEY, article_id DECIMAL(20,0))');
        $migrator = $this->heldMigrator();
        $models = [RefTargetRecord::class, HeldTagRecord::class, HeldGroupRecord::class];

        $plan = $migrator->plan($models);
        $migrator->apply($plan);
        $again = $migrator->plan($models);
        self::assertFalse(self::hasChange($again, 'create_table', 'mig_held_groups'), 'a table later in the plan was created');

        if (!$this->altersInPlace()) {
            self::assertSame([], $plan->heldBack(), 'both changes are Manual already');

            return;
        }

        self::assertSame(['add_foreign_key fk_mig_held_tags_article_id'], array_keys(self::heldMap($again->heldBack())));
        self::assertSame([], $again->heldBack(ChangeClass::Destructive), 'nothing waits once the conversion is allowed');
        $migrator->apply($again, ChangeClass::Destructive);
        self::assertFalse(self::hasChange($migrator->plan($models), 'add_foreign_key', 'mig_held_tags'));
    }

    public function testANewTableIsCreatedWithoutTheForeignKeyThatWaits(): void
    {
        static::$session->exec('CREATE TABLE mig_held_groups (id BIGINT NOT NULL PRIMARY KEY, code DECIMAL(20,0) NOT NULL)');
        static::$session->exec('CREATE UNIQUE INDEX uniq_held_code ON mig_held_groups (code)');
        $migrator = $this->heldMigrator();
        $models = [HeldGroupRecord::class, HeldNoteRecord::class];

        $migrator->apply($migrator->plan($models));
        $again = $migrator->plan($models);
        self::assertFalse(self::hasChange($again, 'create_table', 'mig_held_notes'), 'the table was created');

        if (!$this->altersInPlace()) {
            self::assertFalse(self::hasChange($again, 'manual', 'mig_held_notes'), 'with its constraint, which could not be added later');

            return;
        }

        self::assertTrue(self::hasChange($again, 'add_foreign_key', 'mig_held_notes'), 'its constraint is still owed');
        $migrator->apply($again, ChangeClass::Destructive);
        self::assertFalse(self::hasChange($migrator->plan($models), 'add_foreign_key', 'mig_held_notes'));
    }

    public function testAPendingTighteningHoldsNothingBack(): void
    {
        // `label` is nullable live and NOT NULL declared: pending, and no obstacle to its index.
        static::$session->exec('CREATE TABLE mig_held_articles (id BIGINT NOT NULL PRIMARY KEY, code BIGINT, '.$this->q('rank').' INTEGER NOT NULL, label VARCHAR(32))');
        $migrator = $this->heldMigrator();

        $plan = $migrator->plan([HeldArticleRecord::class]);
        self::assertSame([], $plan->heldBack());
        $migrator->apply($plan);
        self::assertFalse(self::hasChange($migrator->plan([HeldArticleRecord::class]), 'create_index', 'mig_held_articles'));
    }

    protected function q(string $identifier): string
    {
        return '`'.$identifier.'`';
    }
}
