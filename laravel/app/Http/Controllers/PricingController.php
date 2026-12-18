<?php

namespace App\Http\Controllers;

use App\Services\PublicPricingService;
use App\Support\Input;
use Illuminate\Http\Request;

class PricingController extends Controller
{
    public function __construct(private PublicPricingService $pricing) {}

    public function public()
    {
        return response()->json($this->pricing->read(false));
    }

    public function show()
    {
        return response()->json($this->pricing->read(true));
    }

    private function input(Request $request): array
    {
        $input = Input::json($request);
        $values = [
            'visible' => $input->bool('Visible'),
            'promotionEnabled' => $input->bool('PromotionEnabled'),
            'promotionTitle' => $input->string('PromotionTitle', required: true, max: 150),
            'promotionMode' => $input->string('PromotionMode', required: true, regex: 'Percentage|Custom'),
            'percentage' => $input->decimal('Percentage'),
            'prices' => $input->objects('Prices', fn (Input $p) => [
                'id' => $p->string('Id', required: true),
                'standardPrice' => $p->decimal('StandardPrice'),
                'promotionalPrice' => $p->decimal('PromotionalPrice'),
            ]),
        ];
        $input->check();

        return $values;
    }

    public function update(Request $request)
    {
        return response()->json($this->pricing->save($this->input($request), $this->account($request)->Id));
    }

    public function preview(Request $request)
    {
        return response()->json($this->pricing->preview($this->input($request)));
    }
}
