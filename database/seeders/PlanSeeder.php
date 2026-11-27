<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            [
                'name' => 'Premium Monthly',
                'type' => Plan::TYPE_PREMIUM,
                'price' => 250000,
                'duration_days' => 30,
                'is_active' => true,
            ],
            [
                'name' => '7-Day Boost',
                'type' => Plan::TYPE_PROMOTION,
                'price' => 100000,
                'duration_days' => 7,
                'is_active' => true,
            ],
        ];

        foreach ($defaults as $row) {
            $existing = Plan::query()
                ->where('type', $row['type'])
                ->where('name', $row['name'])
                ->first();

            if ($existing === null) {
                Plan::query()->create($row);
                continue;
            }

            $existing->forceFill([
                'price' => $row['price'],
                'duration_days' => $row['duration_days'],
                'is_active' => $row['is_active'],
            ])->save();
        }
    }
}
