<?php

namespace Tests\Unit;

use App\Advisor\DefenseModifier;
use PHPUnit\Framework\TestCase;

class DefenseModifierTest extends TestCase
{
    public function test_modifier_requires_four_defenders(): void
    {
        $this->assertEquals(0, DefenseModifier::bonus(7, [7, 7, 7]));
    }

    public function test_modifier_uses_best_three_and_table_a_thresholds(): void
    {
        $this->assertEquals(3, DefenseModifier::bonus(6.5, [6.0, 6.0, 6.5, 7.5], 'A'));
        $this->assertEquals(1, DefenseModifier::bonus(6.49, [6.49, 6.49, 6.49, 6.49], 'A'));
    }

    public function test_league_modifier_table(): void
    {
        $this->assertEquals(1, DefenseModifier::bonus(6.0, [6.0, 6.0, 6.0, 6.0], 'LEAGUE'));
        $this->assertEquals(2, DefenseModifier::bonus(6.5, [6.5, 6.5, 6.5, 6.5], 'LEAGUE'));
        $this->assertEquals(3, DefenseModifier::bonus(7.0, [7.0, 7.0, 7.0, 7.0], 'LEAGUE'));
    }
}
