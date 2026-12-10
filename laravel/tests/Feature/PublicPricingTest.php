<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicPricingTest extends TestCase
{
    public function test_prices_visibility_and_promotions_are_persisted_and_settings_protected(): void
    {
        $admin = $this->admin();
        [$staff] = $this->createAccount($admin, 'employees', 'pricing.staff');
        $anonymous = $this->anonymous();
        $original = $admin->get('settings/pricing')->assertOk()->json('prices');
        $this->assertCount(8, $original);
        $prices = array_map(fn ($p) => ['id' => $p['id'], 'standardPrice' => $p['id'] === 'libre-1' ? 100.125 : $p['standardPrice'], 'promotionalPrice' => 50.001], $original);
        $input = fn (bool $visible, bool $enabled, string $mode = 'Percentage', int $percentage = 20) => ['visible' => $visible, 'promotionEnabled' => $enabled,
            'promotionTitle' => 'Offre du club', 'promotionMode' => $mode, 'percentage' => $percentage, 'prices' => $prices];
        $staff->put('settings/pricing', $input(true, true))->assertStatus(403);
        $admin->put('settings/pricing', $input(true, true))->assertSuccessful();
        $public = $anonymous->get('public/pricing')->assertOk();
        $price = collect($public->json('prices'))->firstWhere('id', 'libre-1');
        $this->assertEquals(80.1, $price['price']);
        $this->assertEquals(100.125, $price['standardPrice']);
        $this->assertStringNotContainsStringIgnoringCase('member', $public->getContent());
        $admin->put('settings/pricing', $input(false, true))->assertSuccessful();
        $this->assertCount(0, $anonymous->get('public/pricing')->json('prices'));
        $this->assertCount(8, $admin->get('settings/pricing')->json('prices'));
        $admin->put('settings/pricing', $input(true, true, 'Custom'))->assertSuccessful();
        foreach ($anonymous->get('public/pricing')->json('prices') as $current) {
            $this->assertEquals(50.001, $current['price']);
        }
        $admin->put('settings/pricing', $input(true, false))->assertSuccessful();
        foreach ($anonymous->get('public/pricing')->json('prices') as $current) {
            $this->assertEquals($current['standardPrice'], $current['price']);
        }
        $admin->put('settings/pricing', $input(true, true, 'Percentage', 101))->assertStatus(400);
        $admin->put('settings/pricing', ['visible' => true, 'promotionEnabled' => false, 'promotionTitle' => 'Test', 'promotionMode' => 'Custom', 'percentage' => 0,
            'prices' => [['id' => 'invented', 'standardPrice' => 0, 'promotionalPrice' => 0]]])->assertStatus(400);
    }
}
