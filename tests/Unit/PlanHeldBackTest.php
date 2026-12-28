<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Tests\Unit;

use Nandan108\AttrecordMigrations\Plan\ChangeClass;
use Nandan108\AttrecordMigrations\Plan\HeldChange;
use Nandan108\AttrecordMigrations\Plan\Plan;
use Nandan108\AttrecordMigrations\Plan\PlannedChange;
use PHPUnit\Framework\TestCase;

/** Which changes a ceiling withholds beyond those it excludes itself. */
final class PlanHeldBackTest extends TestCase
{
    /**
     * @param list<string> $needs
     * @param list<string> $unsettled
     */
    private static function change(string $subject, ChangeClass $class, array $needs = [], array $unsettled = []): PlannedChange
    {
        return new PlannedChange('t', 'modify_column', $subject, $class, ['SQL'], 'reason', needs: $needs, unsettled: $unsettled);
    }

    /** @return array<string, string> */
    private static function held(Plan $plan, ChangeClass $allow = ChangeClass::Safe): array
    {
        $map = [];
        foreach ($plan->heldBack($allow) as $h) {
            self::assertInstanceOf(HeldChange::class, $h);
            $map[$h->change->subject] = $h->waitsFor->subject;
        }

        return $map;
    }

    public function testHoldingBackIsTransitiveWhateverThePlanOrder(): void
    {
        $plan = new Plan([
            self::change('last', ChangeClass::Safe, needs: ['b']),
            self::change('middle', ChangeClass::Safe, needs: ['a'], unsettled: ['b']),
            self::change('withheld', ChangeClass::Destructive, unsettled: ['a']),
            self::change('unrelated', ChangeClass::Safe, needs: ['z']),
        ]);

        self::assertSame(['last' => 'middle', 'middle' => 'withheld'], self::held($plan));
    }

    public function testRaisingTheCeilingReleasesWhatItAdmits(): void
    {
        $plan = new Plan([
            self::change('convert', ChangeClass::Destructive, unsettled: ['a']),
            self::change('rebuild', ChangeClass::Manual, unsettled: ['m']),
            self::change('onConvert', ChangeClass::Safe, needs: ['a']),
            self::change('onRebuild', ChangeClass::Safe, needs: ['m']),
        ]);

        self::assertSame(['onConvert' => 'convert', 'onRebuild' => 'rebuild'], self::held($plan));
        self::assertSame(['onRebuild' => 'rebuild'], self::held($plan, ChangeClass::Assisted));
    }

    public function testAChangeBeyondTheCeilingIsNotReportedAsHeld(): void
    {
        $plan = new Plan([
            self::change('one', ChangeClass::Destructive, unsettled: ['a']),
            self::change('two', ChangeClass::Destructive, needs: ['a']),
        ]);

        self::assertSame([], self::held($plan));
    }
}
