<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations;

use Nandan108\Attrecord\Connection;
use Nandan108\Attrecord\Dialect\SqliteDialect;
use Nandan108\Attrecord\Record;
use Nandan108\Attrecord\Schema\TableSchema;
use Nandan108\AttrecordMigrations\Diff\SchemaDiffer;
use Nandan108\AttrecordMigrations\Ledger\SchemaRunRecord;
use Nandan108\AttrecordMigrations\Ledger\SchemaStepRecord;
use Nandan108\AttrecordMigrations\Plan\ChangeClass;
use Nandan108\AttrecordMigrations\Plan\DependencyOrder;
use Nandan108\AttrecordMigrations\Plan\HeldChange;
use Nandan108\AttrecordMigrations\Plan\Plan;
use Nandan108\AttrecordMigrations\Plan\PlannedChange;
use Nandan108\AttrecordMigrations\Plan\PlanStep;

/**
 * The facade (the design contract §3): `plan()` / `apply()` / `dataStep()` / `fingerprint()`.
 *
 * - `plan()` is **pure** — introspection reads only, always safe to call, inspectable output.
 * - `apply()` is explicit and guarded: advisory-locked, ceiling-filtered (Safe by default,
 *   Destructive by opt-in, Manual never), per-statement execution with no atomic-converge
 *   pretense (§5.2), every run recorded in the schema-runs ledger (§5.3, forensics only).
 * - `dataStep()` is the run-once registry for data-shape transforms invisible to the differ
 *   (§6.2) — the one place the ledger is authoritative.
 *
 * The migrator binds all its Record work (the two ledger tables) to its own Connection via
 * `Record::usingConnection()`, so it neither depends on nor disturbs the consumer's global
 * attrecord binding.
 *
 * @see https://github.com/Nandan108/attrecord/blob/main/docs/arch-migrations.md — the design contract this implements.
 */
final class SchemaMigrator
{
    public const LOCK_NAME = 'attrecord_migrations';
    public const LOCK_TIMEOUT_SECONDS = 30;

    private readonly DialectSupport $support;
    private readonly SchemaDiffer $differ;
    private bool $ledgerInstalled = false;

    /**
     * @param class-string<SchemaRunRecord>  $runRecordClass  subclass the built-in Record with your own `#[Table(name:)]` to put the run ledger under your project's naming instead of the generic `attrecord_schema_runs`
     * @param class-string<SchemaStepRecord> $stepRecordClass same, for the run-once step ledger
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly string $runRecordClass = SchemaRunRecord::class,
        private readonly string $stepRecordClass = SchemaStepRecord::class,
    ) {
        $this->support = DialectSupport::for($connection->dialect);
        $this->differ = new SchemaDiffer($this->support->normalizer, $this->support->emitter, $connection->dialect);
    }

    /**
     * Diff every model against the live database. Pure: executes no DDL, takes no lock.
     * Pass them in any order — creation order is derived from the declared foreign keys.
     *
     * A model is normally a Record **class-string**. It may also be a ready-made `TableSchema`,
     * for a table whose shape is not fully expressible as a class — see
     * {@see TableSchema::extendedWith()}. A `TableSchema` is taken at face value: it describes
     * exactly what it describes, so {@see PartiallyDeclared} does not apply to it (the point of
     * building one is that the previously-undescribable columns are now described).
     *
     * @param list<class-string<Record>|TableSchema> $models
     */
    public function plan(array $models): Plan
    {
        $schemas = [];
        $classByTable = [];
        foreach ($models as $model) {
            $schema = $model instanceof TableSchema ? $model : TableSchema::fromClass($model);
            $schemas[] = $schema;
            if (!$model instanceof TableSchema) {
                $classByTable[$schema->tableName] = $model;
            }
        }

        // Ordering is derived, not demanded of the caller: a table's FK targets must exist before
        // it does, and the attributes already say which those are. A cycle has no such order, so
        // one constraint per loop is deferred out of its CREATE and added at the end.
        $resolution = DependencyOrder::resolve($schemas);

        $changesByTable = [];
        $omitByTable = [];
        $missing = [];
        foreach ($resolution->schemas as $schema) {
            $table = $schema->tableName;
            $omitByTable[$table] = $resolution->deferredFor($table);
            $live = $this->support->introspector->introspectTable($this->connection->session, $table);
            $class = $classByTable[$table] ?? null;
            $partial = null !== $class && is_a($class, PartiallyDeclared::class, true);
            $changesByTable[$table] = $this->differ->diffTable($schema, $live, $omitByTable[$table], $partial);
            if (null === $live) {
                $missing[] = $schema;
            }
        }

        // A new table may reference a column whose own conversion waits for opt-in. Left inside the
        // CREATE, that one constraint would hold the whole table back; as a change of its own, only
        // the constraint waits.
        $unsettled = (new Plan(array_merge(...array_values($changesByTable))))->unsettledUnder(ChangeClass::Safe);
        foreach ($missing as $schema) {
            $table = $schema->tableName;
            $defer = $this->differ->foreignKeysWaitingOn($schema, $unsettled);
            if ([] !== $defer) {
                $omitByTable[$table] = array_values(array_unique([...$omitByTable[$table], ...$defer]));
                $changesByTable[$table] = $this->differ->diffTable($schema, null, $omitByTable[$table]);
            }
        }

        $changes = [];
        $deferredChanges = [];
        foreach ($changesByTable as $table => $tableChanges) {
            $omit = $omitByTable[$table];
            foreach ($tableChanges as $change) {
                // A deferred constraint's target may be created later in this same plan, so its
                // ADD has to trail every create rather than sit beside its own table's.
                if (\in_array($change->subject, $omit, true) && \in_array($change->kind, ['add_foreign_key', 'manual'], true)) {
                    $deferredChanges[] = $change;
                    continue;
                }
                $changes[] = $change;
            }
        }

        return new Plan([...$changes, ...$deferredChanges], Fingerprint::of($this->connection->dialect, $resolution->schemas));
    }

    /**
     * Execute the plan's changes **within the ceiling** (`Safe` by default; pass
     * `ChangeClass::Destructive` to also run destructive changes; Manual never runs). Changes
     * beyond the ceiling are skipped, not errors — they stay visible in the plan for the consumer
     * to surface. A change that relies on a skipped one is **held back** with it and recorded as
     * such in the ledger; everything else still runs (see {@see Plan::heldBack()}). Runs under an advisory lock; each statement executes individually (MySQL has no
     * transactional DDL — recovery from a mid-plan failure is re-plan, §5.2); the run is recorded
     * in the schema-runs ledger either way.
     *
     * @return SchemaRunRecord the recorded run (forensics: executed statements + outcomes)
     *
     * @throws MigrationFailedException on the first failing statement
     */
    public function apply(Plan $plan, ChangeClass $allow = ChangeClass::Safe): SchemaRunRecord
    {
        $this->installLedger();

        /** @var SchemaRunRecord */
        return $this->withLock(
            function () use ($plan, $allow): SchemaRunRecord {
                $runClass = $this->runRecordClass;
                $run = $runClass::newWith([
                    'fingerprint' => $plan->fingerprint,
                    'started_at'  => new \DateTimeImmutable(),
                ]);

                $outcomes = [];
                $failure = null;
                $held = $plan->heldBack($allow);
                $heldChanges = array_map(static fn (HeldChange $h): PlannedChange => $h->change, $held);
                foreach ($plan->changes as $change) {
                    if (!$change->class->withinCeiling($allow) || \in_array($change, $heldChanges, true)) {
                        continue;
                    }

                    // A step runs at its position relative to the change, never merely "somewhere in
                    // the run": wrap-before-ALTER and backfill-after-ADD are both real, and each is
                    // wrong in the other's place.
                    [$stepOutcomes, $failure] = $this->runSteps($plan->stepsFor($change, true), $change);
                    $outcomes = [...$outcomes, ...$stepOutcomes];
                    if (null !== $failure) {
                        break;
                    }

                    foreach ($change->statements as $sql) {
                        try {
                            $this->connection->session->exec($sql);
                            $outcomes[] = self::outcome($change, $sql, true);
                        } catch (\Throwable $e) {
                            $outcomes[] = self::outcome($change, $sql, false, $e->getMessage());
                            $failure = new MigrationFailedException($change, $sql, $e);
                            break;
                        }
                    }
                    if (null !== $failure) {
                        break;
                    }

                    [$stepOutcomes, $failure] = $this->runSteps($plan->stepsFor($change, false), $change);
                    $outcomes = [...$outcomes, ...$stepOutcomes];
                    if (null !== $failure) {
                        break;
                    }
                }

                foreach ($held as $h) {
                    $outcomes[] = [
                        ...self::outcome($h->change, '(held back)', true),
                        'waits_for' => PlanStep::selectorFor($h->waitsFor),
                    ];
                }

                // A step whose change is not in this plan did not run. That is the normal state on a
                // converged install — the change was applied long ago — so it is not an error, but
                // it is recorded, because "my backfill never ran" should be answerable afterwards
                // rather than a matter of reasoning about what the plan contained.
                foreach ($plan->unmatchedSteps() as $step) {
                    $outcomes[] = [
                        'kind'      => 'step',
                        'subject'   => $step->selector,
                        'sql'       => '(step)',
                        'ok'        => true,
                        'unmatched' => true,
                    ];
                }

                $run->statements_json = $outcomes;
                $run->finished_at = new \DateTimeImmutable();
                $run->error = $failure?->getMessage();
                Record::usingConnection($this->connection, static fn () => $run->save());

                if (null !== $failure) {
                    throw $failure;
                }

                return $run;
            },
        );
    }

    /**
     * Run-once data step (the design contract §6.2): executes `$step` at most once per database,
     * keyed by `$key`, recording the key in the step ledger. Returns true when the step ran, false
     * when its key had already run. The closure receives this migrator's `DbSession`.
     *
     * For data-shape transforms the schema differ cannot see (content changes within an unchanged
     * column type). Steps should be idempotent where the transform allows it.
     */
    public function dataStep(string $key, \Closure $step): bool
    {
        $this->installLedger();

        /** @var bool */
        return $this->withLock(
            function () use ($key, $step): bool {
                $stepClass = $this->stepRecordClass;
                $ran = Record::usingConnection(
                    $this->connection,
                    static fn (): ?SchemaStepRecord => $stepClass::findOne('step_key = ?', [$key]),
                );
                if (null !== $ran) {
                    return false;
                }

                $step($this->connection->session);

                $record = $stepClass::newWith(['step_key' => $key, 'applied_at' => new \DateTimeImmutable()]);
                Record::usingConnection($this->connection, static fn () => $record->save());

                return true;
            },
        );
    }

    /**
     * Canonical hash of the desired model set — store it (e.g. in a WP option) and skip even
     * `plan()`'s introspection while the running code's fingerprint matches the stored one.
     *
     * Takes the same models as {@see Plan()}: Record class-strings, ready-made `TableSchema`s, or
     * a mix. A built schema's columns are part of the hash like any other, so a consumer whose
     * table shape depends on runtime data gets a fingerprint that moves when that data does.
     *
     * @param list<class-string<Record>|TableSchema> $models
     */
    public function fingerprint(array $models): string
    {
        $schemas = array_map(
            static fn (string | TableSchema $m): TableSchema => $m instanceof TableSchema ? $m : TableSchema::fromClass($m),
            $models,
        );

        // Sorted first, so the fingerprint is a function of the model *set* — passing the same
        // models in a different order must not read as a schema change.
        return Fingerprint::of($this->connection->dialect, DependencyOrder::resolve($schemas)->schemas);
    }

    /**
     * Advisory-lock wrapper. SQLite has no named advisory locks (GET_LOCK is MySQL-family) and
     * needs none — it serializes writers at the database level — so the lock is bypassed there.
     *
     * @param \Closure(): mixed $callback
     */
    private function withLock(\Closure $callback): mixed
    {
        if ($this->connection->dialect instanceof SqliteDialect) {
            return $callback();
        }

        return $this->connection->session->withAdvisoryLock(self::LOCK_NAME, self::LOCK_TIMEOUT_SECONDS, $callback);
    }

    /** Idempotently create the two ledger tables (they use the ambient attrecord table prefix). */
    private function installLedger(): void
    {
        if ($this->ledgerInstalled) {
            return;
        }
        foreach ([$this->runRecordClass, $this->stepRecordClass] as $class) {
            $ddl = $this->connection->dialect->buildCreateTable(TableSchema::fromClass($class), ifNotExists: true);
            foreach (explode(";\n", $ddl) as $statement) {
                if ('' !== trim($statement)) {
                    $this->connection->session->exec($statement);
                }
            }
        }
        $this->ledgerInstalled = true;
    }

    /**
     * Run the steps attached to one change, in attachment order.
     *
     * A step's exception is reported as a {@see MigrationFailedException} against the change it was
     * attached to, because that is the position a reader needs in order to know what the database
     * now looks like: on MySQL the DDL either side of it is already committed and is not coming
     * back.
     *
     * @param list<PlanStep> $steps
     *
     * @return array{list<array<string, mixed>>, MigrationFailedException|null} the outcomes to record, and the failure that stopped the run
     */
    private function runSteps(array $steps, PlannedChange $change): array
    {
        $outcomes = [];

        foreach ($steps as $step) {
            $label = ($step->runBefore ? 'before ' : 'after ').$step->selector;
            try {
                ($step->run)($this->connection->session);
                $outcomes[] = self::outcome($change, $label, true);
            } catch (\Throwable $e) {
                $outcomes[] = self::outcome($change, $label, false, $e->getMessage());

                return [$outcomes, new MigrationFailedException($change, $label, $e)];
            }
        }

        return [$outcomes, null];
    }

    /** @return array<string, mixed> */
    private static function outcome(PlannedChange $change, string $sql, bool $ok, ?string $error = null): array
    {
        return array_filter([
            'table'   => $change->table,
            'kind'    => $change->kind,
            'subject' => $change->subject,
            'class'   => $change->class->value,
            'sql'     => $sql,
            'ok'      => $ok,
            'error'   => $error,
        ], static fn (mixed $v): bool => null !== $v);
    }
}
