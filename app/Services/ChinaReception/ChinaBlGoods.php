<?php

namespace App\Services\ChinaReception;

/** Mercadería del BL: un producto por línea, «NOMBRE | HS CODE». */
final class ChinaBlGoods
{
    private const MIN_PRODUCTS = 3;

    /** El HS code va al final de la línea: mínimo 4 dígitos, acepta puntos. */
    private const LINE = '/^(.*?)[\s|·:-]*(?:HS\s*(?:CODE)?\s*:?\s*)?(\d{4}[\d.]*)$/iu';

    /** @return array<int, array{name: string, hs_code: string|null}> */
    public static function parse(?string $text): array
    {
        $goods = [];
        foreach (preg_split('/\R/u', (string) $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $found = preg_match(self::LINE, $line, $match) === 1 && $match[1] !== '';
            $goods[] = $found ? ['name' => trim($match[1]), 'hs_code' => $match[2]] : ['name' => $line, 'hs_code' => null];
        }

        return $goods;
    }

    /**
     * @return array{consignee: string|null, goods: array<int, array{name: string, hs_code: string|null}>, ready: bool, missing: array<int, string>}
     */
    public static function summary(?string $consignee, ?string $text): array
    {
        $consignee = trim((string) $consignee) ?: null;
        $goods = self::parse($text);
        $withoutCode = count(array_filter($goods, fn (array $good): bool => $good['hs_code'] === null));
        $missing = array_keys(array_filter([
            'consignee' => $consignee === null,
            'goods' => count($goods) < self::MIN_PRODUCTS,
            'hs_codes' => $withoutCode > 0,
        ]));

        return ['consignee' => $consignee, 'goods' => $goods, 'ready' => $missing === [], 'missing' => $missing];
    }
}
