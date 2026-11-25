<?php

namespace Tests\Unit;

use App\Models\ServiceCategory;
use App\Models\ServiceSynonym;
use App\Services\IntentParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IntentParserServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{lat: float, lng: float, display_name: string}> */
    private array $cityLookup = [
        'yaba' => ['lat' => 6.5095, 'lng' => 3.3711, 'display_name' => 'Yaba'],
        'ikeja' => ['lat' => 6.6018, 'lng' => 3.3515, 'display_name' => 'Ikeja'],
    ];

    private IntentParserService $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = app(IntentParserService::class);
    }

    public function test_abeg_find_plumber_around_me_uses_gps(): void
    {
        $this->category('plumber', 'Plumber');

        $parsed = $this->parser->parse(
            'Abeg find me a plumber around me',
            6.524,
            3.379,
            $this->cityLookup,
            'your current location',
        );

        $this->assertSame('Plumber', $parsed['parsed_query']);
        $this->assertTrue($parsed['use_gps']);
        $this->assertEqualsWithDelta(6.524, $parsed['parsed_lat'], 0.0001);
        $this->assertEqualsWithDelta(3.379, $parsed['parsed_lng'], 0.0001);
        $this->assertSame('your current location', $parsed['parsed_area_label']);
    }

    public function test_i_dey_find_wire_man_near_me_uses_gps(): void
    {
        $cat = $this->category('electrician', 'Electrician');
        ServiceSynonym::query()->create([
            'service_category_id' => $cat->id,
            'term' => 'wire man',
        ]);

        $parsed = $this->parser->parse(
            'I dey find wire man near me',
            6.45,
            3.39,
            $this->cityLookup,
        );

        $this->assertSame('Electrician', $parsed['parsed_query']);
        $this->assertTrue($parsed['use_gps']);
        $this->assertEqualsWithDelta(6.45, $parsed['parsed_lat'], 0.0001);
        $this->assertEqualsWithDelta(3.39, $parsed['parsed_lng'], 0.0001);
    }

    public function test_nearest_mechanic_uses_gps(): void
    {
        $this->category('mechanic', 'Mechanic');

        $parsed = $this->parser->parse(
            'nearest mechanic',
            6.5,
            3.4,
            $this->cityLookup,
        );

        $this->assertSame('Mechanic', $parsed['parsed_query']);
        $this->assertTrue($parsed['use_gps']);
    }

    public function test_plumber_in_yaba_uses_city_not_gps(): void
    {
        $this->category('plumber', 'Plumber');

        $parsed = $this->parser->parse(
            'plumber in Yaba',
            6.524,
            3.379,
            $this->cityLookup,
        );

        $this->assertSame('Plumber', $parsed['parsed_query']);
        $this->assertFalse($parsed['use_gps']);
        $this->assertEqualsWithDelta(6.5095, $parsed['parsed_lat'], 0.0001);
        $this->assertEqualsWithDelta(3.3711, $parsed['parsed_lng'], 0.0001);
        $this->assertSame('Yaba', $parsed['parsed_area_label']);
    }

    private function category(string $slug, string $name): ServiceCategory
    {
        return ServiceCategory::query()->create([
            'slug' => $slug,
            'name' => $name,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }
}
