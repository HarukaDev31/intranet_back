<?php

namespace App\Models\ChinaReception;

use Illuminate\Database\Eloquent\Model;

/**
 * Documento del consolidado subido por China.
 *
 * @property int $id
 * @property int $container_id
 * @property string $kind
 * @property string $label
 * @property string $name
 * @property string $path
 * @property int $size
 * @property int|null $uploaded_by
 */
class ChinaContainerDocument extends Model
{
    public const PACKING_CHINA = 'packing_china';

    public const PACKING_REAL = 'packing_real';

    public const OTHER = 'other';

    protected $table = 'china_container_documents';

    protected $fillable = ['container_id', 'kind', 'label', 'name', 'path', 'size', 'uploaded_by'];

    protected $casts = ['container_id' => 'integer', 'size' => 'integer'];
}
