<?php

namespace Tests\Unit;

use App\Advisor\ProjectionBuilder;
use App\Advisor\Support\Tabular;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_guide_ids_absent_from_the_listone_are_skipped(): void
    {
        $guide = [
            ['id_fantacalcio' => 1, 'fascia' => 'TOP'],
            ['id_fantacalcio' => 99, 'fascia' => 'SEMITOP'],
        ];

        $this->assertSame([1], array_keys(ProjectionBuilder::activeAuctionGuide($guide, [['Id' => 1]])));
    }

    public function test_clean_record_converts_blank_csv_cells_to_json_null(): void
    {
        $this->assertSame(
            ['status' => 'TITOLARE', 'nota' => null],
            Tabular::jsonSafe(['status' => 'TITOLARE', 'nota' => NAN]),
        );
    }

    #[DataProvider('goalkeeperHierarchyProvider')]
    public function test_goalkeeper_hierarchy_is_normalized(mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, ProjectionBuilder::normalizeGoalkeeperHierarchy($value));
    }

    /**
     * @return list<array{0: mixed, 1: ?string}>
     */
    public static function goalkeeperHierarchyProvider(): array
    {
        return [
            [null, null],
            ['', null],
            [' primo ', 'PRIMO'],
            ['primo / secondo', 'PRIMO/SECONDO'],
            ['secondo/terzo', 'SECONDO/TERZO'],
            ['PRIMO/SECONDO/TERZO', 'PRIMO/SECONDO/TERZO'],
        ];
    }

    #[DataProvider('invalidGoalkeeperHierarchyProvider')]
    public function test_invalid_goalkeeper_hierarchy_is_rejected(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid goalkeeper hierarchy');
        ProjectionBuilder::normalizeGoalkeeperHierarchy($value);
    }

    /**
     * @return list<list<string>>
     */
    public static function invalidGoalkeeperHierarchyProvider(): array
    {
        return [['QUARTO'], ['PRIMO/TERZO'], ['TERZO/SECONDO'], ['PRIMO/PRIMO']];
    }

    public function test_unresolved_goalkeeper_hierarchy_rows_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('resolve to an active player');

        ProjectionBuilder::assertGoalkeeperHierarchy(
            [['nome' => 'Ghost', 'squadra' => 'Club', 'gerarchia_portiere' => 'PRIMO']],
            [['metodo' => 'nessuno', 'id_matched' => null]],
            [['Id' => 1, 'R' => 'P']],
        );
    }

    public function test_goalkeeper_hierarchy_for_ids_absent_from_the_listone_is_left_unknown(): void
    {
        ProjectionBuilder::assertGoalkeeperHierarchy(
            [['nome' => 'Perri', 'squadra' => 'Torino', 'id_fantacalcio' => 6534, 'gerarchia_portiere' => 'PRIMO']],
            [['metodo' => 'nessuno', 'id_matched' => null]],
            [['Id' => 1, 'R' => 'P']],
        );

        $this->addToAssertionCount(1);
    }

    public function test_goalkeeper_hierarchy_cannot_be_assigned_to_outfield_players(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('goalkeepers');

        ProjectionBuilder::assertGoalkeeperHierarchy(
            [['gerarchia_portiere' => 'PRIMO']],
            [['metodo' => 'auto', 'id_matched' => 7]],
            [['Id' => 7, 'R' => 'A']],
        );
    }

    public function test_duplicate_goalkeeper_hierarchy_ids_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unique');

        ProjectionBuilder::assertGoalkeeperHierarchy(
            [
                ['gerarchia_portiere' => 'PRIMO'],
                ['gerarchia_portiere' => 'SECONDO'],
            ],
            [
                ['metodo' => 'auto', 'id_matched' => 1],
                ['metodo' => 'auto', 'id_matched' => 1],
            ],
            [['Id' => 1, 'R' => 'P']],
        );
    }
}
