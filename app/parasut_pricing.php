<?php
declare(strict_types=1);

function parasut_sync_options(array $input): array
{
    $vat = $input['vat'] ?? 0; $unit = $input['unit'] ?? 'Adet';
    if (!is_int($vat) || !in_array($vat, [0, 1, 10, 20], true)) throw new InvalidArgumentException('Geçersiz KDV oranı.');
    if (!is_string($unit) || trim($unit) === '' || mb_strlen($unit) > 100 || preg_match('/[\x00-\x1F]/', $unit)) throw new InvalidArgumentException('Geçerli bir birim girin.');
    $discount = $input['discount'] ?? 0;
    if ((!is_int($discount) && !is_float($discount)) || !is_finite($discount) || $discount < 0 || $discount > 100 || round($discount, 2) != $discount) {
        throw new InvalidArgumentException('İndirim oranı 0 ile 100 arasında ve en fazla iki ondalık basamaklı olmalıdır.');
    }
    return ['vat'=>$vat, 'unit'=>trim($unit), 'discount'=>$discount];
}

// Excel marks its price as VAT inclusive. Only the API needs VAT removed.
function parasut_sale_price(float $price, float $discount, int $removeVat = 0): float
{
    return round($price * (100 - $discount) / (100 + $removeVat), 0, PHP_ROUND_HALF_UP);
}
