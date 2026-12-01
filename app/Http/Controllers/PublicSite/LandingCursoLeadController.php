<?php

namespace App\Http\Controllers\PublicSite;

use App\Http\Controllers\Controller;
use App\Services\Landing\LandingCursoLeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class LandingCursoLeadController extends Controller
{
    /** @var LandingCursoLeadService */
    protected $landingCursoLeadService;

    public function __construct(LandingCursoLeadService $landingCursoLeadService)
    {
        $this->landingCursoLeadService = $landingCursoLeadService;
    }

    /**
     * Lead desde landing curso (probusiness_curso_landing).
     * Protegido con middleware landing.curso.form_token (Bearer).
     */
    public function store(Request $request): JsonResponse
    {
        Log::info('LandingCursoLeadController: request recibida', [
            'ip' => $request->ip(),
            'codigo_campana' => $request->input('codigo_campana'),
            'form_source' => $request->input('form_source'),
        ]);

        $validator = Validator::make($request->all(), [
            'nombre' => ['required', 'string', 'max:255'],
            'whatsapp' => ['required', 'string', 'max:64'],
            // CFG-26-0061: la landing de CI ya no pide correo ni experiencia (la web pública sí los envía).
            'email' => ['nullable', 'email', 'max:255'],
            'experiencia_importando' => ['nullable', 'string', 'in:si,no,poca'],
            'codigo_campana' => ['nullable', 'string', 'max:64'],
            'form_source' => ['nullable', 'string', 'max:64', 'in:landing_curso_v2,probusiness_pe'],
        ]);

        if ($validator->fails()) {
            Log::warning('LandingCursoLeadController: validación fallida', [
                'errors' => $validator->errors()->toArray(),
            ]);
            return response()->json([
                'message' => 'Datos no válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $lead = $this->landingCursoLeadService->store(
            $validator->validated(),
            $request
        );

        Log::info('LandingCursoLeadController: lead registrado', [
            'lead_id' => $lead->id,
        ]);

        return response()->json([
            'message' => 'Registro recibido. Un asesor te contactará pronto.',
            'id' => $lead->id,
        ], 201);
    }
}
