<?php

namespace App\Services\ChinaCaja;

use App\Exceptions\ChinaBillingException;
use App\Models\Usuario;

/** CFG-26-0074: Ventas = Cotizador, Importaciones = Coordinación. Ningún otro rol entra. */
class ContainerAreaAuthorization
{
    /** @return array{id: int, area: string, organization_ids: array<int, int>} */
    public function actor(Usuario $user): array
    {
        $area = self::areaOf((string) $user->getNombreGrupo());
        if ($area === null) {
            throw new ChinaBillingException('No tienes permiso para ver las etapas del contenedor.', 403);
        }

        return ['id' => (int) $user->getKey(), 'area' => $area, 'organization_ids' => $user->organizacionesPermitidas()];
    }

    /** @param  array{area: string}  $actor */
    public function requireArea(array $actor, string $area): void
    {
        if ($actor['area'] !== $area) {
            throw new ChinaBillingException($area === ContainerAreaRules::AREA_SALES
                ? 'Solo Ventas puede hacer este cambio.'
                : 'Solo Importaciones puede hacer este cambio.', 403);
        }
    }

    public static function areaOf(string $role): ?string
    {
        return match (Usuario::normalizarRol($role)) {
            Usuario::normalizarRol(Usuario::ROL_COTIZADOR) => ContainerAreaRules::AREA_SALES,
            Usuario::normalizarRol(Usuario::ROL_COORDINACION) => ContainerAreaRules::AREA_IMPORTS,
            default => null,
        };
    }
}
