<?php

namespace App\Models\PagoProveedor;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PagoProveedorCambioCarga extends Model
{
    public const KIND_PAYMENT = 'pago2';
    public const KIND_INSTALLMENT = 'cuota2';

    public const MOTIVO_AGREGO = 'agrego';
    public const MOTIVO_ELIMINO = 'elimino';
    public const MOTIVO_PRECIO = 'precio';
    public const MOTIVO_OTROS = 'otros';

    protected $table = 'pago_proveedor_cambios_carga';

    protected $fillable = [
        'request_id',
        'request_provider_id',
        'kind',
        'version',
        'valor_antes',
        'valor_nuevo',
        'moneda',
        'tipo_cambio',
        'tipo_cambio_confirmado',
        'motivo',
        'motivo_texto',
        'proforma_anterior_path',
        'proforma_anterior_nombre',
        'proforma_nueva_path',
        'proforma_nueva_nombre',
        'proforma_subida_nombre',
        'resultado',
        'monto',
        'reembolso_exacto',
        'detalle_json',
        'aviso_pendiente',
        'aviso_enviado',
        'aviso_plantilla',
        'aviso_exacto_pendiente',
        'user_id',
        'user_name',
    ];

    protected $casts = [
        'valor_antes' => 'float',
        'valor_nuevo' => 'float',
        'tipo_cambio' => 'float',
        'tipo_cambio_confirmado' => 'float',
        'monto' => 'float',
        'reembolso_exacto' => 'float',
        'detalle_json' => 'array',
        'aviso_pendiente' => 'boolean',
        'aviso_enviado' => 'boolean',
        'aviso_exacto_pendiente' => 'boolean',
        'version' => 'integer',
    ];

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(PagoProveedorSolicitudProveedor::class, 'request_provider_id');
    }

    public function motivoLabel(): string
    {
        return match ($this->motivo) {
            self::MOTIVO_AGREGO => 'Agregó '.('pro'.'ductos').' o unidades',
            self::MOTIVO_ELIMINO => 'Eliminó '.('pro'.'ductos').' o unidades',
            self::MOTIVO_PRECIO => 'El proveedor cambió el precio',
            self::MOTIVO_OTROS => 'Otros: '.trim((string) $this->motivo_texto),
            default => (string) $this->motivo,
        };
    }
}
