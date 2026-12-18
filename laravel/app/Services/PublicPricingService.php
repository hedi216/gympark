<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Db;
use App\Support\Str;
use Illuminate\Support\Facades\DB as Sql;

class PublicPricingService
{
    public function read(bool $management): array
    {
        $settings = (array) Sql::table('PublicPricingSettings')->where('Id', 1)->first();
        $prices = Sql::table('PublicPrices')->orderBy('Id')->get()->map(fn ($p) => (array) $p)->all();

        return $this->view($settings, $prices, $management);
    }

    private function view(array $s, array $prices, bool $management): array
    {
        $enabled = (bool) $s['PromotionEnabled'];

        return [
            'visible' => (bool) $s['Visible'], 'promotionEnabled' => $enabled, 'promotionTitle' => $s['PromotionTitle'],
            'promotionMode' => $s['PromotionMode'], 'percentage' => (float) $s['Percentage'],
            'prices' => array_map(function ($p) use ($s, $management, $enabled) {
                $standard = (float) $p['StandardPrice'];
                $effective = $s['PromotionMode'] === 'Percentage'
                    ? round($standard * (100 - (float) $s['Percentage']) / 100 + 1e-9, 3)
                    : (float) $p['PromotionalPrice'];

                return [
                    'id' => $p['Id'], 'standardPrice' => $standard,
                    'promotionalPrice' => $management ? (float) $p['PromotionalPrice'] : ($enabled ? $effective : $standard),
                    'price' => $enabled ? $effective : $standard,
                ];
            }, $management || $s['Visible'] ? $prices : []),
        ];
    }

    private function validate(array $input): void
    {
        $ids = Sql::table('PublicPrices')->pluck('Id')->all();
        $percentage = $input['percentage'];
        if ($percentage < 0 || $percentage > 100 || abs(round($percentage, 2) - $percentage) > 1e-9
            || ! in_array($input['promotionMode'], ['Percentage', 'Custom'], true)
            || ($input['promotionEnabled'] && Str::blank($input['promotionTitle']))) {
            throw new ApiException(400, 'Promotion invalide : intitulé requis et pourcentage entre 0 et 100 (deux décimales maximum).');
        }
        $received = array_column($input['prices'], 'id');
        if (count($received) !== count($ids) || count(array_unique($received)) !== count($ids) || array_diff($received, $ids) !== []) {
            throw new ApiException(400, 'Conservez toutes les formules existantes, sans ajout ni doublon.');
        }
        foreach ($input['prices'] as $p) {
            foreach (['standardPrice', 'promotionalPrice'] as $key) {
                if ($p[$key] < 0 || $p[$key] > 999999999 || abs(round($p[$key], 3) - $p[$key]) > 1e-9) {
                    $this->invalidAmount();
                }
            }
            if ($input['promotionEnabled'] && $input['promotionMode'] === 'Custom' && $p['promotionalPrice'] > $p['standardPrice']) {
                $this->invalidAmount();
            }
        }
    }

    private function invalidAmount(): never
    {
        throw new ApiException(400, 'Montant invalide : prix positifs ou nuls, trois décimales maximum, promotion inférieure ou égale au tarif standard.');
    }

    private function settings(array $input): array
    {
        return [
            'Visible' => $input['visible'], 'PromotionEnabled' => $input['promotionEnabled'], 'PromotionTitle' => Str::trim($input['promotionTitle']),
            'PromotionMode' => $input['promotionMode'], 'Percentage' => number_format($input['percentage'], 2, '.', ''),
        ];
    }

    private function prices(array $input): array
    {
        return array_map(fn ($p) => [
            'Id' => $p['id'], 'StandardPrice' => number_format($p['standardPrice'], 3, '.', ''), 'PromotionalPrice' => number_format($p['promotionalPrice'], 3, '.', ''),
        ], $input['prices']);
    }

    /** Property names the former API stored in the audit trail for the previous values. */
    private function auditShape(array $view): array
    {
        return [
            'Visible' => $view['visible'], 'PromotionEnabled' => $view['promotionEnabled'], 'PromotionTitle' => $view['promotionTitle'],
            'PromotionMode' => $view['promotionMode'], 'Percentage' => $view['percentage'],
            'prices' => array_map(fn ($p) => ['Id' => $p['id'], 'StandardPrice' => $p['standardPrice'], 'promotionalPrice' => $p['promotionalPrice'], 'price' => $p['price']], $view['prices']),
        ];
    }

    public function preview(array $input): array
    {
        $this->validate($input);

        return $this->view($this->settings($input), $this->prices($input), true);
    }

    public function save(array $input, string $actor): array
    {
        return Db::transaction(function () use ($input, $actor) {
            Sql::table('PublicPricingSettings')->where('Id', 1)->lockForUpdate()->first();
            $this->validate($input);
            $old = $this->read(true);
            Sql::table('PublicPricingSettings')->where('Id', 1)->update($this->settings($input));
            foreach ($this->prices($input) as $p) {
                Sql::table('PublicPrices')->where('Id', $p['Id'])->update(['StandardPrice' => $p['StandardPrice'], 'PromotionalPrice' => $p['PromotionalPrice']]);
            }
            $after = [
                'Visible' => $input['visible'], 'PromotionEnabled' => $input['promotionEnabled'], 'PromotionTitle' => $input['promotionTitle'],
                'PromotionMode' => $input['promotionMode'], 'Percentage' => $input['percentage'],
                'Prices' => array_map(fn ($p) => ['Id' => $p['id'], 'StandardPrice' => $p['standardPrice'], 'PromotionalPrice' => $p['promotionalPrice']], $input['prices']),
            ];
            Audit::write($actor, 'PublicPricingChanged', 'PublicPricing', '1', null, null, Audit::json(['before' => $this->auditShape($old), 'after' => $after]));

            return $this->read(true);
        });
    }
}
