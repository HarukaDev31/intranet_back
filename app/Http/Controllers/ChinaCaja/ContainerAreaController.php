<?php

namespace App\Http\Controllers\ChinaCaja;

use App\Http\Controllers\ChinaBilling\RespondsChinaBilling;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChinaCaja\SaveContainerBlRequest;
use App\Http\Resources\ChinaCaja\ChinaCajaResource;
use App\Services\ChinaCaja\ContainerAreaAuthorization;
use App\Services\ChinaCaja\ContainerAreaPendingService;
use App\Services\ChinaCaja\ContainerAreaRules;
use App\Services\ChinaCaja\ContainerAreaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/** CFG-26-0074: columna y panel Etapas de Ventas e Importaciones. */
class ContainerAreaController extends Controller
{
    use RespondsChinaBilling;

    public function __construct(
        private readonly ContainerAreaAuthorization $authorization,
        private readonly ContainerAreaService $stages,
        private readonly ContainerAreaPendingService $pending,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $actor = $this->authorization->actor($request->user());

            return ChinaCajaResource::collection($this->stages->rows($actor['organization_ids']))
                ->additional(['success' => true, 'area' => $actor['area']])->response();
        });
    }

    public function pending(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $actor = $this->authorization->actor($request->user());

            return ChinaCajaResource::collection($this->pending->list($actor))
                ->additional(['success' => true, 'sections' => ContainerAreaPendingService::sections($actor['area'])])->response();
        });
    }

    public function seeTypeChange(Request $request, int $id): JsonResponse
    {
        return $this->responder(function () use ($request, $id) {
            $actor = $this->authorization->actor($request->user());
            $this->authorization->requireArea($actor, ContainerAreaRules::AREA_SALES);

            return $this->ok(new ChinaCajaResource($this->stages->seeTypeChange($id, $actor)));
        });
    }

    public function requestReservation(Request $request, int $id): JsonResponse
    {
        return $this->responder(function () use ($request, $id) {
            $actor = $this->authorization->actor($request->user());
            $this->authorization->requireArea($actor, ContainerAreaRules::AREA_SALES);
            $data = $request->validate(['container_type' => ['required', Rule::in(ContainerAreaRules::REQUEST_TYPES)]]);

            return $this->ok(new ChinaCajaResource($this->stages->requestReservation($id, $data['container_type'], $actor)));
        });
    }

    public function saveBl(SaveContainerBlRequest $request, int $id): JsonResponse
    {
        return $this->responder(function () use ($request, $id) {
            $actor = $this->authorization->actor($request->user());
            $this->authorization->requireArea($actor, ContainerAreaRules::AREA_IMPORTS);

            return $this->ok(new ChinaCajaResource($this->stages->saveBl($id, $request->bl(), $actor)));
        });
    }

    public function saveReport(Request $request, int $id): JsonResponse
    {
        return $this->responder(function () use ($request, $id) {
            $actor = $this->authorization->actor($request->user());
            $this->authorization->requireArea($actor, ContainerAreaRules::AREA_SALES);
            $request->validate(['report' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:20480']], ['report.mimes' => 'El informe debe ser Word o PDF.']);
            /** @var UploadedFile $file */
            $file = $request->file('report');

            return $this->ok(new ChinaCajaResource($this->stages->saveReport($id, $file, $actor)));
        });
    }
}
