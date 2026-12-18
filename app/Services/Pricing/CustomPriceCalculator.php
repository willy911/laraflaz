<?php

namespace App\Services\Pricing;

use App\Models\CustomPrice;
use App\Models\Service;

/**
 * Perhitungan harga khusus (custom_price) tanpa mengubah skema DB.
 *
 * Encoding baris mode dinamis (kolom `price` bertipe double, tanpa kolom
 * diskon):
 *  - `price = -(discount_percent + 1)` -> diskon 0 = -1, diskon 100 = -101.
 *  - `profit` menyimpan profit provider/service (mengikuti provider, bukan
 *    input manual admin).
 * Baris lama dengan `price >= 0` tetap mode fixed override: `price` adalah
 * harga final tetap dan `profit` adalah profit custom apa adanya.
 *
 * Mode dinamis:
 *  - gross            = service.price (harga jual normal, sudah termasuk
 *                       profit provider)
 *  - discountAmount   = gross * discount_percent / 100
 *  - harga efektif    = max(0, round(gross - discountAmount, 2))
 *  - profit efektif   = round(serviceProfit - discountAmount, 2)
 *                       (memakai profit service/provider, BUKAN storedProfit)
 */
class CustomPriceCalculator
{
    /** Encode diskon persen (0..100) menjadi nilai `price` negatif tersimpan. */
    public function encodePrice(float $discountPercent): float
    {
        $clamped = max(0.0, min(100.0, $discountPercent));

        return -1 * ($clamped + 1.0);
    }

    /** Decode diskon persen dari nilai `price` tersimpan (0 untuk baris legacy). */
    public function decodeDiscountPercent(float $storedPrice): float
    {
        if ($storedPrice >= 0) {
            return 0.0;
        }

        return max(0.0, abs($storedPrice) - 1.0);
    }

    /** True bila nilai `price` tersimpan menandai mode dinamis (negatif). */
    public function isDynamicPrice(float $storedPrice): bool
    {
        return $storedPrice < 0;
    }

    /**
     * Hitung harga & profit efektif per unit dari nilai mentah service dan
     * custom_price. Pada mode dinamis profit memakai `$serviceProfit`
     * (profit service/provider), BUKAN `$storedProfit` custom; `$storedProfit`
     * hanya dipakai baris legacy `storedPrice >= 0`.
     *
     * @return array{price: float, profit: float, discount_percent: float, discount_amount: float, is_dynamic: bool}
     */
    public function effective(
        float $servicePrice,
        float $serviceProfit,
        float $storedPrice,
        float $storedProfit
    ): array {
        if ($storedPrice >= 0) {
            return [
                'price' => $storedPrice,
                'profit' => $storedProfit,
                'discount_percent' => 0.0,
                'discount_amount' => 0.0,
                'is_dynamic' => false,
            ];
        }

        $discountPercent = $this->decodeDiscountPercent($storedPrice);
        $gross = $servicePrice;
        $discountAmount = $gross * $discountPercent / 100;
        $finalPrice = max(0.0, round($gross - $discountAmount, 2));
        $effectiveProfit = round($serviceProfit - $discountAmount, 2);

        return [
            'price' => $finalPrice,
            'profit' => $effectiveProfit,
            'discount_percent' => $discountPercent,
            'discount_amount' => round($discountAmount, 2),
            'is_dynamic' => true,
        ];
    }

    /**
     * Harga & profit efektif per unit untuk service + custom price (boleh null).
     *
     * @return array{price: float, profit: float, discount_percent: float, discount_amount: float, is_dynamic: bool}
     */
    public function effectiveForService(Service $service, ?CustomPrice $customPrice): array
    {
        $servicePrice = (float) $service->price;

        if ($customPrice === null) {
            return [
                'price' => $servicePrice,
                'profit' => (float) $service->profit,
                'discount_percent' => 0.0,
                'discount_amount' => 0.0,
                'is_dynamic' => false,
            ];
        }

        return $this->effective(
            $servicePrice,
            (float) $service->profit,
            (float) $customPrice->price,
            (float) $customPrice->profit,
        );
    }

    /**
     * Harga & profit total untuk quantity dengan scaling CI:
     * max == 1 -> qty * nilai; selain itu qty * (nilai / 1000).
     *
     * @return array{0: float, 1: float} [price, profit]
     */
    public function forQuantity(Service $service, int $quantity, ?CustomPrice $customPrice): array
    {
        $effective = $this->effectiveForService($service, $customPrice);
        $price = $effective['price'];
        $profit = $effective['profit'];

        if ((int) $service->max === 1) {
            return [$quantity * $price, $quantity * $profit];
        }

        return [$quantity * ($price / 1000), $quantity * ($profit / 1000)];
    }
}
