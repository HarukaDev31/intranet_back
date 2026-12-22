<?php

namespace App\Services\PagoProveedor;

use App\Exceptions\PagoProveedorException;
use App\Models\PagoProveedor\PagoProveedorCambioCarga;

/**
 * Imagen «Detalle del cambio de valor de carga» para el cliente (Adenda N.° 2, CV-04), según la maqueta.
 */
class PagoProveedorCambioCargaImagen
{
    private const WIDTH = 760;
    private const SCALE = 2;
    private const LEFT = 36;
    private const COL_BEFORE = 520;
    private const COL_AFTER = 724;

    /** @var \GdImage */
    private $image;

    /** @var array<string, int> */
    private array $colors = [];

    public function png(PagoProveedorCambioCarga $change, string $client, string $supplier): string
    {
        if (!function_exists('imagettftext')) {
            throw new PagoProveedorException('El servidor no puede generar la imagen del detalle (falta GD con FreeType).');
        }
        $detail = is_array($change->detalle_json) ? $change->detalle_json : [];
        $rows = is_array($detail['filas'] ?? null) ? $detail['filas'] : [];
        $total = $rows !== [] ? array_pop($rows) : null;
        $card = $this->card($change, $detail);
        $cardHeight = $card['chips'] !== [] ? 132 : 100;

        $height = 76 + 100 + 34 + array_sum(array_map(fn (array $row) => $this->rowHeight($row), $rows)) + 42 + 30 + $cardHeight + 36;
        $this->image = imagecreatetruecolor(self::WIDTH * self::SCALE, $height * self::SCALE);
        $this->colors = [];
        $this->box(0, 0, self::WIDTH, $height, '#FFFFFF');
        $this->box(0, 0, self::WIDTH, 76, '#F97316');
        $this->text('Detalle del cambio de valor de carga', self::LEFT, 38, 21, '#FFFFFF', true);
        $this->text('ProBusiness · Pago a proveedor', self::LEFT, 60, 13, '#FFF4EC');

        $y = 100;
        $installment = $change->kind === PagoProveedorCambioCarga::KIND_INSTALLMENT;
        $this->pair('Cliente', $client, self::LEFT, $y);
        $this->pair('Proveedor', $supplier, 400, $y);
        $y += 24;
        $this->pair($installment ? 'Pago' : 'Pago al proveedor', $installment ? '2 cuotas' : '2 partes', self::LEFT, $y);
        $this->pair('Fecha', (string) optional($change->created_at)->timezone('America/Lima')->format('d/m/Y'), 400, $y);
        $y += 24;
        $symbol = $change->moneda === 'RMB' ? '¥' : '$';
        $x = self::LEFT + $this->text('Valor de carga: ', self::LEFT, $y, 13, '#1F2937', true);
        $before = $symbol.$this->money((float) $change->valor_antes);
        $width = $this->text($before, $x, $y, 13, '#6B7280');
        $this->box($x, $y - 5, $width, 1, '#6B7280');
        $x += $width;
        $x += $this->text('  →  ', $x, $y, 13, '#6B7280');
        $this->text($symbol.$this->money((float) $change->valor_nuevo), $x, $y, 13, '#1F2937', true);

        $y += 22;
        $this->box(0, $y, self::WIDTH, 1, '#F1F5F9');
        $y += 24;
        $this->text('ANTES', self::COL_BEFORE, $y, 11, '#6B7280', true, true);
        $this->text('AHORA', self::COL_AFTER, $y, 11, '#6B7280', true, true);
        $y += 10;
        foreach ($rows as $row) {
            $height = $this->rowHeight($row);
            $this->row($row, $y, $installment);
            $y += $height;
        }

        $this->box(0, $y, self::WIDTH, 42, '#F9FAFB');
        $this->box(0, $y, self::WIDTH, 1, '#F1F5F9');
        if ($total !== null) {
            $this->text((string) $total['label'], self::LEFT, $y + 27, 14, '#1F2937', true);
            $this->text('$'.$this->money((float) $total['antes']), self::COL_BEFORE, $y + 27, 14, '#1F2937', true, true);
            $this->text('$'.$this->money((float) $total['ahora']), self::COL_AFTER, $y + 27, 14, '#1F2937', true, true);
        }
        $y += 60;

        $this->box(22, $y, self::WIDTH - 44, $cardHeight, '#FFF4EC');
        $this->text(mb_strtoupper($card['title']), self::LEFT + 4, $y + 26, 12, '#C2410C', true);
        $this->text($card['amount'], self::LEFT + 4, $y + 62, 30, '#C2410C', true);
        $noteY = $y + 86;
        if ($card['chips'] !== []) {
            $x = self::LEFT + 4;
            foreach ($card['chips'] as $chip) {
                $width = $this->measure($chip, 12, true) + 22;
                $this->box($x, $y + 74, $width, 24, '#FFFFFF');
                $this->text($chip, $x + 11, $y + 91, 12, '#374151', true);
                $x += $width + 8;
            }
            $noteY = $y + 118;
        }
        $this->text($card['note'], self::LEFT + 4, $noteY, 12, '#6B7280');
        $this->text('ProBusiness · Pro Mundo Comex S.A.C.', self::LEFT, $y + $cardHeight + 26, 11, '#9CA3AF');

        ob_start();
        imagepng($this->image);
        imagedestroy($this->image);

        return (string) ob_get_clean();
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return array{title: string, amount: string, note: string, chips: array<int, string>}
     */
    private function card(PagoProveedorCambioCarga $change, array $detail): array
    {
        $amount = '$'.$this->money(abs((float) $change->monto));
        if ($change->kind === PagoProveedorCambioCarga::KIND_INSTALLMENT) {
            return $change->resultado === PagoProveedorCambioCargaCalculo::RESULT_CANCEL
                ? ['title' => 'Cuota 2', 'amount' => 'No aplica', 'note' => 'Tu pedido sigue su curso sin pagos pendientes con nosotros.', 'chips' => []]
                : ['title' => 'Total cuota 2 (actualizado)', 'amount' => $amount, 'note' => $change->moneda === 'RMB' ? 'Importe aproximado: el tipo de cambio se confirma el día del cobro.' : '', 'chips' => []];
        }
        $chips = [];
        foreach (['Carga' => (float) ($detail['diff_carga'] ?? 0), 'Comisiones' => (float) ($detail['diff_bancaria'] ?? 0) + (float) ($detail['diff_admin'] ?? 0)] as $label => $diff) {
            if (abs($diff) > 0.005) {
                $chips[] = $label.' '.($diff > 0 ? '+' : '−').'$'.$this->money(abs($diff));
            }
        }

        return match ($change->resultado) {
            PagoProveedorCambioCargaCalculo::RESULT_COLLECT => ['title' => 'Diferencia a depositar', 'amount' => $amount, 'note' => 'Validaremos tu depósito y realizaremos el segundo pago a tu proveedor.', 'chips' => $chips],
            PagoProveedorCambioCargaCalculo::RESULT_CANCEL => ['title' => 'Diferencia a tu favor', 'amount' => $amount, 'note' => 'No se realizará el segundo pago a tu proveedor.', 'chips' => $chips],
            default => ['title' => 'Diferencia a tu favor (aprox.)', 'amount' => $amount, 'note' => 'El importe exacto se confirma con el tipo de cambio del pago a tu proveedor.', 'chips' => $chips],
        };
    }

    /** @param  array<string, mixed>  $row */
    private function rowHeight(array $row): int
    {
        $commissions = str_contains((string) ($row['label'] ?? ''), 'omisiones') && empty($row['gris']);
        $rate = !empty($row['rmb']) && (!empty($row['antes_tc']) || !empty($row['ahora_tc']));

        return 41 + ($rate ? 19 : 0) + ($commissions ? 30 : 0) + (!$rate && !$commissions && !empty($row['sub']) ? 12 : 0);
    }

    /** @param  array<string, mixed>  $row */
    private function row(array $row, int $y, bool $installment): void
    {
        $this->box(0, $y, self::WIDTH, 1, '#F1F5F9');
        $grey = !empty($row['gris']);
        $commissions = str_contains((string) $row['label'], 'omisiones');
        $main = $grey ? '#6B7280' : '#1F2937';
        $this->text((string) $row['label'], self::LEFT, $y + 23, 13, $main);
        if (!empty($row['sub']) && !($commissions && !$grey)) {
            $this->text((string) $row['sub'], self::LEFT, $y + 40, 11, '#9CA3AF');
        }
        foreach (['antes' => self::COL_BEFORE, 'ahora' => self::COL_AFTER] as $side => $x) {
            $rmb = !empty($row['rmb']);
            $value = ($rmb ? '¥' : '$').$this->money((float) $row[$side]);
            if ($row[$side.'_pct'] !== null) {
                $value .= ' · '.$row[$side.'_pct'].' %';
            }
            $color = $installment && $side === 'ahora' && !$grey ? '#C2410C' : $main;
            $this->text($value, $x, $y + 23, 13, $color, true, true);
            if ($rmb && !empty($row[$side.'_tc'])) {
                $this->text('÷ '.$row[$side.'_tc'].' = $'.$this->money((float) $row[$side.'_usd']), $x, $y + 42, 12, $main, false, true);
            }
        }
        // Desglose de las comisiones de «Ahora», en dos líneas como la maqueta.
        if ($commissions && !$grey) {
            foreach (array_slice(explode(' · ', (string) $row['sub']), 0, 2) as $i => $line) {
                $this->text($line, self::COL_AFTER, $y + 40 + $i * 15, 11, '#9CA3AF', false, true);
            }
        }
    }

    private function pair(string $label, string $value, int $x, int $y): void
    {
        $width = $this->text($label.': ', $x, $y, 13, '#1F2937', true);
        $max = ($x < 400 ? 390 : self::COL_AFTER) - $x - $width;
        while (mb_strlen($value) > 1 && $this->measure($value, 13, false) > $max) {
            $value = rtrim(mb_substr($value, 0, -2)).'…';
        }
        $this->text($value, $x + $width, $y, 13, '#374151');
    }

    private function font(bool $bold): string
    {
        return base_path('vendor/dompdf/dompdf/lib/fonts/'.($bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf'));
    }

    private function measure(string $text, int $size, bool $bold): int
    {
        $box = imagettfbbox($size * self::SCALE * 0.75, 0, $this->font($bold), $text);

        return $box === false ? 0 : (int) ceil(($box[2] - $box[0]) / self::SCALE);
    }

    private function text(string $text, int $x, int $y, int $size, string $color, bool $bold = false, bool $alignRight = false): int
    {
        $width = $this->measure($text, $size, $bold);
        if ($text !== '') {
            imagettftext($this->image, $size * self::SCALE * 0.75, 0, ($alignRight ? $x - $width : $x) * self::SCALE, $y * self::SCALE, $this->color($color), $this->font($bold), $text);
        }

        return $width;
    }

    private function box(int $x, int $y, int $width, int $height, string $color): void
    {
        imagefilledrectangle($this->image, $x * self::SCALE, $y * self::SCALE, ($x + $width) * self::SCALE - 1, ($y + $height) * self::SCALE - 1, $this->color($color));
    }

    private function color(string $hex): int
    {
        if (!isset($this->colors[$hex])) {
            [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
            $this->colors[$hex] = (int) imagecolorallocate($this->image, (int) $r, (int) $g, (int) $b);
        }

        return $this->colors[$hex];
    }

    private function money(float $value): string
    {
        return number_format($value, 2, '.', ',');
    }
}
