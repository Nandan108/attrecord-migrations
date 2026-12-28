<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Plan;

/**
 * A change the ceiling admits but that cannot run yet, because it relies on one that will not run.
 *
 * @see Plan::heldBack()
 */
final class HeldChange
{
    public function __construct(
        public readonly PlannedChange $change,
        /** The change it waits for: beyond the ceiling, or itself held back. */
        public readonly PlannedChange $waitsFor,
    ) {
    }
}
