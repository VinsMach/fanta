<?php

namespace Tests\Unit;

use App\Advisor\ProjectionBuilder;
use App\Advisor\Support\Tabular;
use Tests\TestCase;

class ProjectionBuilderTest extends TestCase
{
    public function test_injury_warnings_are_not_treated_as_auction_tiers(): void
    {
        $guide = [
            ['id_fantacalcio' => 1, 'fascia' => 'TOP'],
            ['id_fantacalcio' => 2, 'fascia' => 'INFORTUNATO'],
        ];
        $listone = [['Id' => 1], ['Id' => 2]];

        $this->assertSame([1], array_keys(ProjectionBuilder::activeAuctionGuide($guide, $listone)));
    }

    public function test_duplicate_guide_ids_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unique');

        ProjectionBuilder::activeAuctionGuide(
            [
                ['id_fantacalcio' => 1, 'fascia' => 'TOP'],
                ['id_fantacalcio' => 1, 'fascia' => 'SEMITOP'],
            ],
            [['Id' => 1]],
        );
    }

    public function test_clean_record_converts_blank_csv_cells_to_json_null(): void
    {
        $this->assertSame(
            ['status' => 'TITOLARE', 'nota' => null],
            Tabular::jsonSafe(['status' => 'TITOLARE', 'nota' => NAN]),
        );
    }
}
