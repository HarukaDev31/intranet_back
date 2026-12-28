<?php

namespace App\Services\Auth;

use App\Models\BaseDatos\Clientes\Cliente;
use App\Models\CargaConsolidada\Cotizacion;
use App\Models\User;
use App\Support\Organizacion\OrganizacionPortalUrls;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * «Ver como cliente»: un usuario interno abre el portal con la cuenta de un cliente, desde Entregas (Coordinación)
 * o desde la base de datos de clientes.
 * La intranet recibe un link con un código de un solo uso; el portal lo canjea por una sesión corta de
 * solo lectura (JWTExternalMiddleware rechaza cualquier escritura con este token).
 */
class ImpersonacionClienteService
{
    /** Claim del JWT: ID del usuario interno que está viendo la cuenta. */
    public const CLAIM = 'impersonated_by';

    public const MINUTOS_SESION = 30;

    private const SEGUNDOS_CODIGO = 60;

    private const MAX_CUENTAS = 10;

    /**
     * @return array{user: User|null, error: string|null, cuentas: Collection<int, User>}
     */
    public function cuentaDeCotizacion(Cotizacion $cotizacion, ?int $idElegida = null): array
    {
        return $this->cuentaDeContacto($cotizacion, $idElegida);
    }

    /**
     * @return array{user: User|null, error: string|null, cuentas: Collection<int, User>}
     */
    public function cuentaDeCliente(Cliente $cliente, ?int $idElegida = null): array
    {
        return $this->cuentaDeContacto($cliente, $idElegida);
    }

    /**
     * Cuenta del portal del contacto. Solo coincidencias exactas (correo, luego documento, luego teléfono) y dentro
     * de su organización: si hay más de una cuenta se devuelven todas para que el usuario interno elija.
     * La cuenta elegida solo vale si está entre las del contacto: nunca se abre un ID cualquiera.
     *
     * @param Cotizacion|Cliente $contacto
     * @return array{user: User|null, error: string|null, cuentas: Collection<int, User>}
     */
    private function cuentaDeContacto(Model $contacto, ?int $idElegida): array
    {
        $orgId = OrganizacionPortalUrls::orgIdFromParent($contacto);
        $correo = trim((string) $contacto->getAttribute('correo'));
        $documento = trim((string) $contacto->getAttribute('documento'));
        $telefono = self::telefono($contacto->getAttribute('telefono'));

        $busquedas = [];
        if ($correo !== '') {
            $busquedas[] = fn () => $this->usuarios($orgId)->where('email', $correo)->orderBy('id')->limit(self::MAX_CUENTAS)->get();
        }
        if ($documento !== '') {
            $busquedas[] = fn () => $this->usuarios($orgId)->where('dni', $documento)->orderBy('id')->limit(self::MAX_CUENTAS)->get();
        }
        if (strlen($telefono) >= 8) {
            $busquedas[] = fn () => $this->usuarios($orgId)
                ->where(function ($q) use ($telefono) {
                    foreach (['whatsapp', 'phone'] as $columna) {
                        $q->orWhereRaw(
                            "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$columna}, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '') LIKE ?",
                            ['%'.$telefono]
                        );
                    }
                })
                ->get()
                ->filter(fn (User $user) => in_array($telefono, [self::telefono($user->getAttribute('whatsapp')), self::telefono($user->getAttribute('phone'))], true))
                ->values();
        }

        foreach ($busquedas as $buscar) {
            /** @var Collection<int, User> $usuarios */
            $usuarios = $buscar();
            if ($usuarios->isEmpty()) {
                continue;
            }
            if ($idElegida !== null) {
                $elegida = $usuarios->first(fn (User $user) => (int) $user->getKey() === $idElegida);

                return ['user' => $elegida, 'error' => $elegida === null ? 'CUENTA_NO_VALIDA' : null, 'cuentas' => $usuarios];
            }

            return $usuarios->count() === 1
                ? ['user' => $usuarios->first(), 'error' => null, 'cuentas' => $usuarios]
                : ['user' => null, 'error' => 'CUENTA_AMBIGUA', 'cuentas' => $usuarios];
        }

        return ['user' => null, 'error' => 'SIN_CUENTA', 'cuentas' => new Collection()];
    }

    /**
     * Datos para distinguir las cuentas de un mismo cliente en el selector.
     *
     * @param Collection<int, User> $cuentas
     * @return list<array{id: int, email: string, creada: string|null, cotizaciones: int}>
     */
    public function resumenCuentas(Collection $cuentas): array
    {
        $correos = $cuentas->map(fn (User $user) => trim((string) $user->getAttribute('email')))->filter()->unique()->values()->all();
        $porCorreo = [];
        $primera = $cuentas->first();
        if ($correos !== [] && $primera instanceof User) {
            $filas = DB::table('contenedor_consolidado_cotizacion')
                ->where('organizacion_id', OrganizacionPortalUrls::orgIdFromParent($primera))
                ->whereIn('correo', $correos)
                ->whereNull('deleted_at')
                ->selectRaw('correo, COUNT(*) as total')
                ->groupBy('correo')
                ->get();
            foreach ($filas as $fila) {
                $llave = mb_strtolower(trim((string) $fila->correo));
                $porCorreo[$llave] = ($porCorreo[$llave] ?? 0) + (int) $fila->total;
            }
        }

        $resumen = [];
        foreach ($cuentas as $user) {
            $creada = $user->getAttribute('created_at');
            $resumen[] = [
                'id' => (int) $user->getKey(),
                'email' => trim((string) $user->getAttribute('email')),
                'creada' => $creada === null ? null : Carbon::parse($creada)->format('d/m/Y'),
                'cotizaciones' => $porCorreo[self::correo($user)] ?? 0,
            ];
        }

        return $resumen;
    }

    /**
     * Link al portal con un código de un solo uso. El código va en el fragmento: no llega a logs ni al Referer.
     *
     * @param array<string, int> $origen desde dónde se abrió, para el log (id_cotizacion o id_cliente)
     */
    public function crearLink(User $cliente, int $idUsuarioInterno, array $origen, ?string $ip): string
    {
        $orgId = OrganizacionPortalUrls::orgIdFromParent($cliente);
        $codigo = Str::random(64);
        Cache::put(self::llave($codigo), [
            'user_id' => (int) $cliente->getKey(),
            'organizacion_id' => $orgId,
            'impersonated_by' => $idUsuarioInterno,
        ], self::SEGUNDOS_CODIGO);

        Log::info('Ver como cliente: link generado', [
            'usuario_interno' => $idUsuarioInterno,
            'user_id' => (int) $cliente->getKey(),
            'ip' => $ip,
        ] + $origen);

        return OrganizacionPortalUrls::urlClientes($orgId).'/ver-como-cliente#codigo='.$codigo;
    }

    /**
     * Canjea el código (una sola vez) por una sesión del cliente.
     *
     * @return array{user: User, token: string, expires_in: int}|null
     */
    public function canjear(string $codigo, int $orgId, ?string $ip): ?array
    {
        $datos = $codigo === '' ? null : Cache::pull(self::llave($codigo));
        if (! is_array($datos) || (int) $datos['organizacion_id'] !== $orgId) {
            return null;
        }

        $user = User::query()->find($datos['user_id']);
        if (! $user instanceof User) {
            return null;
        }

        Log::info('Ver como cliente: sesión iniciada', [
            'usuario_interno' => $datos['impersonated_by'],
            'user_id' => (int) $user->getKey(),
            'ip' => $ip,
        ]);

        return [
            'user' => $user,
            'token' => $this->token($user, (int) $datos['impersonated_by']),
            'expires_in' => self::MINUTOS_SESION * 60,
        ];
    }

    private function token(User $user, int $idUsuarioInterno): string
    {
        /** @var \Tymon\JWTAuth\JWTAuth $jwt */
        $jwt = app('tymon.jwt.auth');
        $factory = $jwt->factory();
        $ttl = $factory->getTTL();
        try {
            $factory->setTTL(self::MINUTOS_SESION);

            return $jwt->customClaims([self::CLAIM => $idUsuarioInterno])->fromUser($user);
        } finally {
            // El factory es compartido: sin esto, el siguiente token del proceso heredaría el claim y la duración.
            $factory->setTTL($ttl);
            $factory->customClaims([])->emptyClaims();
            $jwt->customClaims([]);
        }
    }

    private function usuarios(int $orgId)
    {
        return User::query()->where(function ($q) use ($orgId) {
            $q->where('organizacion_id', $orgId);
            if ($orgId === OrganizacionPortalUrls::ADMIN_ORG) {
                // Cuentas antiguas sin organización: el login las trata como Probusiness.
                $q->orWhereNull('organizacion_id')->orWhere('organizacion_id', 0);
            }
        });
    }

    private static function correo(User $user): string
    {
        return mb_strtolower(trim((string) $user->getAttribute('email')));
    }

    /** Solo dígitos, sin el prefijo de Perú. */
    private static function telefono(mixed $valor): string
    {
        $digitos = (string) preg_replace('/\D+/', '', (string) $valor);

        return strlen($digitos) === 11 && str_starts_with($digitos, '51') ? substr($digitos, 2) : $digitos;
    }

    private static function llave(string $codigo): string
    {
        return 'ver-como-cliente:'.hash('sha256', $codigo);
    }
}
