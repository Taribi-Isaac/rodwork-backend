<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdsSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_ads_foundation_tables_exist(): void
    {
        $this->assertTrue(Schema::hasTable('advertisers'));
        $this->assertTrue(Schema::hasTable('ad_campaigns'));
        $this->assertTrue(Schema::hasTable('ad_impressions'));

        $this->assertTrue(Schema::hasColumns('advertisers', [
            'id', 'name', 'email', 'phone', 'company_name', 'is_active', 'created_at',
        ]));
        $this->assertTrue(Schema::hasColumns('ad_campaigns', [
            'id', 'advertiser_id', 'name', 'targeting_category_id', 'targeting_city',
            'starts_at', 'ends_at', 'is_active', 'created_at',
        ]));
        $this->assertTrue(Schema::hasColumns('ad_impressions', [
            'id', 'campaign_id', 'user_id', 'viewed_at',
        ]));
    }
}
