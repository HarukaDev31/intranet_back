<?php

namespace App\Services\CargaConsolidada;

use App\Models\CargaConsolidada\Contenedor;
use App\Services\Google\GoogleDriveSeguimientoConsolidadoService;
use App\Support\CargaConsolidada\SeguimientoDriveCellRowKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class SeguimientoConsolidadoDriveCellSyncService
{
    private const LOG_PREFIX = '[SeguimientoDriveCells]';

    /** @var GoogleDriveSeguimientoConsolidadoService */
    private $driveService;

    /** @var SeguimientoConsolidadoDriveCellRepository */
    private $repository;

    public function __construct(
        GoogleDriveSeguimientoConsolidadoService $driveService,
        SeguimientoConsolidadoDriveCellRepository $repository
    ) {
        $this->driveService = $driveService;
        $this->repository = $repository;
    }

    /**
     * Lee el Excel actual en Drive y actualiza celdas + historial en BD.
     *
     * @return array{success:bool, message?:string, cells_upserted?:int, cells_history?:int}
     */
    public function pullFromDrive(int $idContenedor, string $trigger = 'command', SeguimientoConsolidadoFlowContext $flow = null): array
    {
        $flowContext = $flow ? $flow->baseContext() : [
            'flow' => 'seguimiento_drive',
            'id_contenedor' => $idContenedor,
        ];

        Log::info(self::LOG_PREFIX . ' Pull iniciado', array_merge($flowContext, [
            'step' => 'pull_inicio',
            'trigger' => $trigger,
        ]));

        $contenedor = Contenedor::find($idContenedor);
        if (!$contenedor) {
            Log::warning(self::LOG_PREFIX . ' Pull omitido: consolidado no encontrado', array_merge($flowContext, [
                'step' => 'pull_omitido',
                'trigger' => $trigger,
                'reason' => 'consolidado_no_encontrado',
            ]));

            return ['success' => false, 'message' => 'Consolidado no encontrado'];
        }

        $fileId = trim((string) ($contenedor->excel_seguimiento_drive_file_id ?? ''));
        if ($fileId === '') {
            Log::warning(self::LOG_PREFIX . ' Pull omitido: sin file_id', array_merge($flowContext, [
                'step' => 'pull_omitido',
                'trigger' => $trigger,
                'reason' => 'sin excel_seguimiento_drive_file_id',
            ]));

            return ['success' => false, 'message' => 'Consolidado sin excel_seguimiento_drive_file_id'];
        }

        if (!$this->driveService->isConfigured()) {
            Log::warning(self::LOG_PREFIX . ' Pull omitido: Drive no configurado', array_merge($flowContext, [
                'step' => 'pull_omitido',
                'trigger' => $trigger,
                'reason' => 'drive_no_configurado',
            ]));

            return ['success' => false, 'message' => 'Google Drive no configurado'];
        }

        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('seg_drive_pull_') . '.xlsx';
        $snapshotId = $this->repository->createSnapshot(
            $idContenedor,
            $fileId,
            $contenedor->excel_seguimiento_file_name,
            $trigger
        );
        $startedAt = microtime(true);

        try {
            Log::info(self::LOG_PREFIX . ' Descargando Excel desde Drive', array_merge($flowContext, [
                'step' => 'pull_descarga_inicio',
                'trigger' => $trigger,
                'file_id' => $fileId,
                'snapshot_id' => $snapshotId,
            ]));

            if (!$this->driveService->downloadFileByIdToPath($fileId, $tmpPath)) {
                throw new \RuntimeException('No se pudo descargar el Excel desde Drive');
            }

            $spreadsheet = IOFactory::load($tmpPath);
            $cellsUpserted = 0;
            $cellsHistory = 0;

            $cotizacionesSheet = $spreadsheet->getSheetByName('Cotizaciones');
            if ($cotizacionesSheet !== null) {
                [$upserted, $history] = $this->syncCotizacionesSheet(
                    $cotizacionesSheet,
                    $idContenedor,
                    $snapshotId,
                    $trigger
                );
                $cellsUpserted += $upserted;
                $cellsHistory += $history;
            } else {
                Log::warning(self::LOG_PREFIX . ' Pull: hoja Cotizaciones no encontrada', array_merge($flowContext, [
                    'step' => 'pull_hoja_faltante',
                    'trigger' => $trigger,
                    'sheet' => 'Cotizaciones',
                ]));
            }

            $seguimientoSheet = $spreadsheet->getSheetByName('Seguimiento');
            if ($seguimientoSheet !== null) {
                [$upserted, $history] = $this->syncSeguimientoYiwuNotes(
                    $seguimientoSheet,
                    $idContenedor,
                    $snapshotId,
                    $trigger,
                    $fileId
                );
                $cellsUpserted += $upserted;
                $cellsHistory += $history;

                [$upserted, $history] = $this->syncSeguimientoContactarNotes(
                    $seguimientoSheet,
                    $idContenedor,
                    $snapshotId,
                    $trigger,
                    $fileId
                );
                $cellsUpserted += $upserted;
                $cellsHistory += $history;

                [$upserted, $history] = $this->syncSeguimientoUrgenciaNotes(
                    $seguimientoSheet,
                    $idContenedor,
                    $snapshotId,
                    $trigger,
                    $fileId
                );
                $cellsUpserted += $upserted;
                $cellsHistory += $history;

                [$upserted, $history] = $this->syncSeguimientoRecibirFechas(
                    $seguimientoSheet,
                    $idContenedor,
                    $snapshotId,
                    $trigger
                );
                $cellsUpserted += $upserted;
                $cellsHistory += $history;
            } else {
                Log::warning(self::LOG_PREFIX . ' Pull: hoja Seguimiento no encontrada', array_merge($flowContext, [
                    'step' => 'pull_hoja_faltante',
                    'trigger' => $trigger,
                    'sheet' => 'Seguimiento',
                ]));
            }

            $this->repository->finishSnapshot($snapshotId, $cellsUpserted, $cellsHistory, 'ok');

            Log::info(self::LOG_PREFIX . ' Pull completado', array_merge($flowContext, [
                'step' => 'pull_ok',
                'trigger' => $trigger,
                'cells_upserted' => $cellsUpserted,
                'cells_history' => $cellsHistory,
                'snapshot_id' => $snapshotId,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]));

            return [
                'success' => true,
                'cells_upserted' => $cellsUpserted,
                'cells_history' => $cellsHistory,
            ];
        } catch (\Throwable $e) {
            $this->repository->finishSnapshot($snapshotId, 0, 0, 'failed', $e->getMessage());

            Log::error(self::LOG_PREFIX . ' Pull fallido', array_merge($flowContext, [
                'step' => 'pull_fallido',
                'trigger' => $trigger,
                'snapshot_id' => $snapshotId,
                'error' => $e->getMessage(),
                'exception_class' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]));
            // Asegura alerta Slack aunque LOG_STACK_CHANNELS no incluya el canal slack.
            try {
                Log::channel('slack')->error(self::LOG_PREFIX . ' Pull fallido', [
                    'id_contenedor' => $idContenedor,
                    'trigger' => $trigger,
                    'error' => $e->getMessage(),
                    'file' => $e->getFile() . ':' . $e->getLine(),
                ]);
            } catch (\Throwable $slackError) {
                Log::warning(self::LOG_PREFIX . ' No se pudo notificar a Slack', [
                    'error' => $slackError->getMessage(),
                ]);
            }

            return ['success' => false, 'message' => $e->getMessage()];
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * @return array{changed:bool, cotizaciones_changed:bool, seguimiento_changed:bool}
     */
    public function applyManualCellsToLocalFile(int $idContenedor, string $localPath, SeguimientoConsolidadoFlowContext $flow = null): array
    {
        $flowContext = $flow ? $flow->baseContext() : [
            'flow' => 'seguimiento_drive',
            'id_contenedor' => $idContenedor,
        ];

        if (!is_file($localPath)) {
            Log::warning(self::LOG_PREFIX . ' Apply manual omitido: archivo inexistente', array_merge($flowContext, [
                'step' => 'apply_manual_omitido',
                'local_path' => $localPath,
            ]));

            return ['changed' => false, 'cotizaciones_changed' => false, 'seguimiento_changed' => false];
        }

        $spreadsheet = IOFactory::load($localPath);
        $cotizacionesChanged = false;
        $seguimientoChanged = false;

        $cotizacionesSheet = $spreadsheet->getSheetByName('Cotizaciones');
        if ($cotizacionesSheet !== null) {
            $cotizacionesChanged = $this->applyManualCotizacionesCells($cotizacionesSheet, $idContenedor);
        }

        $seguimientoSheet = $spreadsheet->getSheetByName('Seguimiento');
        if ($seguimientoSheet !== null) {
            $seguimientoChanged = $this->applyManualSeguimientoNotes($seguimientoSheet, $idContenedor);
        }

        $changed = $cotizacionesChanged || $seguimientoChanged;

        if (!$changed) {
            Log::info(self::LOG_PREFIX . ' Apply manual: sin cambios', array_merge($flowContext, [
                'step' => 'apply_manual_sin_cambios',
            ]));

            return [
                'changed' => false,
                'cotizaciones_changed' => false,
                'seguimiento_changed' => false,
            ];
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($localPath);

        Log::info(self::LOG_PREFIX . ' Apply manual: celdas escritas en archivo local', array_merge($flowContext, [
            'step' => 'apply_manual_ok',
            'cotizaciones_changed' => $cotizacionesChanged,
            'seguimiento_changed' => $seguimientoChanged,
        ]));

        return [
            'changed' => true,
            'cotizaciones_changed' => $cotizacionesChanged,
            'seguimiento_changed' => $seguimientoChanged,
        ];
    }

    /**
     * @return array{0:int,1:int}
     */
    private function syncCotizacionesSheet(
        Worksheet $sheet,
        int $idContenedor,
        int $snapshotId,
        string $trigger
    ): array {
        $config = (array) config('seguimiento_drive_cells.sheets.Cotizaciones', []);
        $columns = (array) ($config['columns'] ?? []);
        $startRow = (int) ($config['data_start_row'] ?? 2);
        $highestRow = (int) $sheet->getHighestDataRow();
        $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $preserveExtraColumns = (bool) ($config['preserve_extra_columns'] ?? true);
        $columnDefinitions = $this->buildCotizacionesColumnDefinitions($columns, $highestColumnIndex, $preserveExtraColumns);

        $upserted = 0;
        $history = 0;

        foreach ($columnDefinitions as $definition) {
            if (empty($definition['is_manual']) || (int) $definition['index'] <= 0) {
                continue;
            }

            $letter = (string) $definition['letter'];
            $value = $sheet->getCell($letter . '1')->getCalculatedValue();
            $result = $this->repository->upsertCell([
                'id_contenedor' => $idContenedor,
                'sheet_name' => 'Cotizaciones',
                'row_key' => '__header__',
                'column_key' => (string) $definition['column_key'],
                'id_cotizacion' => null,
                'id_proveedor' => null,
                'cell_ref' => $letter . '1',
                'row_number' => 1,
                'column_letter' => $letter,
                'cell_value' => $value,
                'is_manual' => true,
                'change_source' => $trigger,
                'snapshot_id' => $snapshotId,
            ]);

            $upserted++;
            if ($result['changed']) {
                $history++;
            }
        }

        for ($row = $startRow; $row <= $highestRow; $row++) {
            $nombre = trim((string) $sheet->getCell('D' . $row)->getCalculatedValue());
            $whatsapp = trim((string) $sheet->getCell('E' . $row)->getCalculatedValue());
            $codeSupplier = trim((string) $sheet->getCell('F' . $row)->getCalculatedValue());

            if ($nombre === '' && $whatsapp === '' && $codeSupplier === '') {
                continue;
            }

            $resolved = $this->resolveCotizacionesRow($idContenedor, $nombre, $whatsapp, $codeSupplier);
            if ($resolved === null) {
                continue;
            }

            foreach ($columnDefinitions as $definition) {
                $letter = (string) ($definition['letter'] ?? '');
                if ($letter === '') {
                    continue;
                }

                $cellRef = $letter . $row;
                $value = $sheet->getCell($cellRef)->getCalculatedValue();
                $result = $this->repository->upsertCell([
                    'id_contenedor' => $idContenedor,
                    'sheet_name' => 'Cotizaciones',
                    'row_key' => $resolved['row_key'],
                    'column_key' => (string) $definition['column_key'],
                    'id_cotizacion' => $resolved['id_cotizacion'],
                    'id_proveedor' => $resolved['id_proveedor'],
                    'cell_ref' => $cellRef,
                    'row_number' => $row,
                    'column_letter' => $letter,
                    'cell_value' => $value,
                    'is_manual' => (bool) ($definition['is_manual'] ?? false),
                    'change_source' => $trigger,
                    'snapshot_id' => $snapshotId,
                ]);

                $upserted++;
                if ($result['changed']) {
                    $history++;
                }
            }
        }

        return [$upserted, $history];
    }

    /**
     * @param array<string, array<string, mixed>> $configuredColumns
     * @return array<int, array{index:int,letter:string,column_key:string,is_manual:bool}>
     */
    private function buildCotizacionesColumnDefinitions(array $configuredColumns, int $highestColumnIndex, bool $preserveExtraColumns): array
    {
        $definitions = [];
        $configuredByLetter = [];
        $maxConfiguredIndex = 0;
        $minConfiguredIndex = PHP_INT_MAX;

        foreach ($configuredColumns as $columnKey => $columnConfig) {
            $letter = strtoupper((string) ($columnConfig['letter'] ?? ''));
            if ($letter === '') {
                continue;
            }

            $index = Coordinate::columnIndexFromString($letter);
            $maxConfiguredIndex = max($maxConfiguredIndex, $index);
            $minConfiguredIndex = min($minConfiguredIndex, $index);
            $configuredByLetter[$letter] = [
                'index' => $index,
                'letter' => $letter,
                'column_key' => (string) $columnKey,
                'is_manual' => (bool) ($columnConfig['is_manual'] ?? false),
            ];
        }

        $lastIndex = $preserveExtraColumns ? max($highestColumnIndex, $maxConfiguredIndex) : $maxConfiguredIndex;
        $firstIndex = $minConfiguredIndex === PHP_INT_MAX ? 1 : $minConfiguredIndex;
        for ($index = $firstIndex; $index <= $lastIndex; $index++) {
            $letter = Coordinate::stringFromColumnIndex($index);
            if (isset($configuredByLetter[$letter])) {
                $definitions[] = $configuredByLetter[$letter];
                continue;
            }

            // Cualquier columna no generada por el sistema se trata como manual.
            $definitions[] = [
                'index' => $index,
                'letter' => $letter,
                'column_key' => 'col_' . $letter,
                'is_manual' => true,
            ];
        }

        return $definitions;
    }

    private function applyManualCotizacionesCells(Worksheet $sheet, int $idContenedor): bool
    {
        $manualCells = $this->repository->manualCellsForSheet($idContenedor, 'Cotizaciones');
        if ($manualCells === []) {
            return false;
        }

        $rowMap = $this->buildCotizacionesRowMap($sheet, $idContenedor);
        $changed = false;

        foreach ($manualCells as $cell) {
            $value = $cell->cell_value;
            if ($value === null) {
                continue;
            }

            $rowKey = (string) $cell->row_key;
            $rowNumber = $rowKey === '__header__'
                ? 1
                : ($rowMap[$rowKey] ?? null);

            if ($rowNumber === null) {
                continue;
            }

            $columnLetter = strtoupper((string) $cell->column_letter);
            if ($columnLetter === '') {
                continue;
            }

            $cellRef = $columnLetter . $rowNumber;
            if ((string) $sheet->getCell($cellRef)->getValue() === (string) $value) {
                continue;
            }

            $sheet->setCellValue($cellRef, $value);
            $changed = true;
        }

        return $changed;
    }

    /**
     * @return array<string, int>
     */
    private function buildCotizacionesRowMap(Worksheet $sheet, int $idContenedor): array
    {
        $config = (array) config('seguimiento_drive_cells.sheets.Cotizaciones', []);
        $startRow = (int) ($config['data_start_row'] ?? 2);
        $highestRow = (int) $sheet->getHighestDataRow();
        $map = [];

        for ($row = $startRow; $row <= $highestRow; $row++) {
            $nombre = trim((string) $sheet->getCell('D' . $row)->getCalculatedValue());
            $whatsapp = trim((string) $sheet->getCell('E' . $row)->getCalculatedValue());
            $codeSupplier = trim((string) $sheet->getCell('F' . $row)->getCalculatedValue());

            if ($nombre === '' && $whatsapp === '' && $codeSupplier === '') {
                continue;
            }

            $resolved = $this->resolveCotizacionesRow($idContenedor, $nombre, $whatsapp, $codeSupplier);
            if ($resolved !== null) {
                $map[$resolved['row_key']] = $row;
            }
        }

        return $map;
    }

    /**
     * @return array{0:int,1:int}
     */
    private function syncSeguimientoYiwuNotes(
        Worksheet $sheet,
        int $idContenedor,
        int $snapshotId,
        string $trigger,
        string $fileId = ''
    ): array {
        $config = (array) config('seguimiento_drive_cells.sheets.Seguimiento.yiwu', []);
        $startCol = (int) ($config['start_col'] ?? 2);
        $noteColIndex = $startCol + (int) data_get($config, 'columns.yiwu_notas.index', 10);
        $codeColIndex = $startCol + (int) data_get($config, 'columns.code_supplier', 3);
        $clienteColIndex = $startCol + (int) data_get($config, 'columns.cliente', 2);

        $highestRow = (int) $sheet->getHighestDataRow();
        $upserted = 0;
        $history = 0;

        for ($row = 1; $row <= $highestRow; $row++) {
            $consLabel = trim((string) $sheet->getCell(Coordinate::stringFromColumnIndex($startCol) . $row)->getCalculatedValue());
            if ($consLabel !== '' && stripos($consLabel, 'TOTAL EN YIWU') !== false) {
                continue;
            }

            $codeSupplier = trim((string) $this->cellDisplayValue($sheet, $codeColIndex, $row));
            $note = trim((string) $this->cellDisplayValue($sheet, $noteColIndex, $row));
            $cliente = trim((string) $this->cellDisplayValue($sheet, $clienteColIndex, $row));

            if ($codeSupplier === '') {
                continue;
            }

            // Nota vacía: no borrar la guardada en BD (preservar entre syncs).
            if ($note === '') {
                continue;
            }

            $owner = $this->resolveNoteOwner($idContenedor, $fileId, function ($containerId) use ($codeSupplier, $cliente) {
                return $this->resolveProveedorByCodeAndCliente((int) $containerId, $codeSupplier, $cliente);
            });
            if ($owner === null) {
                continue;
            }

            $cellRef = Coordinate::stringFromColumnIndex($noteColIndex) . $row;
            $result = $this->repository->upsertCell([
                'id_contenedor' => $owner['id_contenedor'],
                'sheet_name' => 'Seguimiento',
                'row_key' => SeguimientoDriveCellRowKey::yiwuProveedor($owner['id_proveedor']),
                'column_key' => 'yiwu_notas',
                'id_cotizacion' => null,
                'id_proveedor' => $owner['id_proveedor'],
                'cell_ref' => $cellRef,
                'row_number' => $row,
                'column_letter' => Coordinate::stringFromColumnIndex($noteColIndex),
                'cell_value' => $note,
                'is_manual' => true,
                'change_source' => $trigger,
                'snapshot_id' => $snapshotId,
            ]);

            $upserted++;
            if ($result['changed']) {
                $history++;
            }
        }

        return [$upserted, $history];
    }

    /**
     * @return array{0:int,1:int}
     */
    private function syncSeguimientoContactarNotes(
        Worksheet $sheet,
        int $idContenedor,
        int $snapshotId,
        string $trigger,
        string $fileId = ''
    ): array {
        $config = (array) config('seguimiento_drive_cells.sheets.Seguimiento.contactar', []);
        $startCol = (int) ($config['start_col'] ?? 22);
        $noteColIndex = $startCol + (int) data_get($config, 'columns.note.index', 6);
        $codeColIndex = $startCol + (int) data_get($config, 'columns.code_supplier', 4);
        $clienteColIndex = $startCol + (int) data_get($config, 'columns.cliente', 2);

        $highestRow = (int) $sheet->getHighestDataRow();
        $upserted = 0;
        $history = 0;

        for ($row = 1; $row <= $highestRow; $row++) {
            $codeSupplier = trim((string) $this->cellDisplayValue($sheet, $codeColIndex, $row));
            $note = trim((string) $this->cellDisplayValue($sheet, $noteColIndex, $row));
            $cliente = trim((string) $this->cellDisplayValue($sheet, $clienteColIndex, $row));

            if ($codeSupplier === '' || $note === '') {
                continue;
            }

            $owner = $this->resolveNoteOwner($idContenedor, $fileId, function ($containerId) use ($codeSupplier, $cliente) {
                return $this->resolveProveedorByCodeAndCliente((int) $containerId, $codeSupplier, $cliente);
            });
            if ($owner === null) {
                continue;
            }

            $cellRef = Coordinate::stringFromColumnIndex($noteColIndex) . $row;
            $result = $this->repository->upsertCell([
                'id_contenedor' => $owner['id_contenedor'],
                'sheet_name' => 'Seguimiento',
                'row_key' => SeguimientoDriveCellRowKey::contactarProveedor($owner['id_proveedor']),
                'column_key' => 'note',
                'id_cotizacion' => null,
                'id_proveedor' => $owner['id_proveedor'],
                'cell_ref' => $cellRef,
                'row_number' => $row,
                'column_letter' => Coordinate::stringFromColumnIndex($noteColIndex),
                'cell_value' => $note,
                'is_manual' => true,
                'change_source' => $trigger,
                'snapshot_id' => $snapshotId,
            ]);

            $upserted++;
            if ($result['changed']) {
                $history++;
            }
        }

        return [$upserted, $history];
    }

    /**
     * @return array{0:int,1:int}
     */
    private function syncSeguimientoUrgenciaNotes(
        Worksheet $sheet,
        int $idContenedor,
        int $snapshotId,
        string $trigger,
        string $fileId = ''
    ): array {
        $config = (array) config('seguimiento_drive_cells.sheets.Seguimiento.urgencia', []);
        $startCol = (int) ($config['start_col'] ?? 30);
        $noteColIndex = $startCol + (int) data_get($config, 'columns.urgencia_notas.index', 7);
        $clienteColIndex = $startCol + (int) data_get($config, 'columns.cliente', 2);
        $cbmColIndex = $startCol + (int) data_get($config, 'columns.cbm', 3);
        $celularColIndex = $startCol + (int) data_get($config, 'columns.celular', 4);
        $motivoColIndex = $startCol + (int) data_get($config, 'columns.motivo', 5);

        $expectedItems = app(SeguimientoConsolidadoExcelService::class)->buildUrgenciaItems($idContenedor);
        $sheetRows = $this->collectUrgenciaSheetRows(
            $sheet,
            $startCol,
            $clienteColIndex,
            $cbmColIndex,
            $celularColIndex,
            $motivoColIndex,
            $noteColIndex
        );

        $upserted = 0;
        $history = 0;

        foreach ($sheetRows as $index => $rowData) {
            $note = trim((string) ($rowData['note'] ?? ''));
            if ($note === '') {
                continue;
            }

            $ownerId = $idContenedor;
            $idProveedor = $this->matchUrgenciaProveedorEnItems($expectedItems, $index, $rowData);
            if ($idProveedor === null) {
                $idProveedor = $this->resolveUrgenciaProveedor(
                    $idContenedor,
                    (string) ($rowData['cliente'] ?? ''),
                    (string) ($rowData['cbm'] ?? ''),
                    (string) ($rowData['celular'] ?? ''),
                    (string) ($rowData['motivo'] ?? '')
                );
            }

            if ($idProveedor === null) {
                $shared = $this->resolveProveedorOnSharedFile(
                    $idContenedor,
                    $fileId,
                    function ($containerId) use ($rowData) {
                        return $this->resolveUrgenciaProveedor(
                            (int) $containerId,
                            (string) ($rowData['cliente'] ?? ''),
                            (string) ($rowData['cbm'] ?? ''),
                            (string) ($rowData['celular'] ?? ''),
                            (string) ($rowData['motivo'] ?? '')
                        );
                    }
                );
                if ($shared !== null) {
                    $ownerId = $shared['id_contenedor'];
                    $idProveedor = $shared['id_proveedor'];
                }
            }

            if ($idProveedor === null) {
                Log::warning(self::LOG_PREFIX . ' Pull URGENCIA: no se resolvió proveedor para nota manual', [
                    'id_contenedor' => $idContenedor,
                    'trigger' => $trigger,
                    'row' => $rowData['row'] ?? null,
                    'cliente' => $rowData['cliente'] ?? '',
                    'cbm' => $rowData['cbm'] ?? '',
                ]);
                continue;
            }

            $idCotizacion = $this->cotizacionIdDeProveedor($expectedItems, $idProveedor);

            $row = (int) ($rowData['row'] ?? 0);
            $cellRef = Coordinate::stringFromColumnIndex($noteColIndex) . $row;
            $result = $this->repository->upsertCell([
                'id_contenedor' => $ownerId,
                'sheet_name' => 'Seguimiento',
                'row_key' => SeguimientoDriveCellRowKey::urgenciaProveedor($idProveedor),
                'column_key' => 'urgencia_notas',
                'id_cotizacion' => $idCotizacion,
                'id_proveedor' => $idProveedor,
                'cell_ref' => $cellRef,
                'row_number' => $row,
                'column_letter' => Coordinate::stringFromColumnIndex($noteColIndex),
                'cell_value' => $note,
                'is_manual' => true,
                'change_source' => $trigger,
                'snapshot_id' => $snapshotId,
            ]);

            $upserted++;
            if ($result['changed']) {
                $history++;
            }
        }

        return [$upserted, $history];
    }

    /**
     * Rastrea FECHA de CARGA POR RECIBIR en historial de celdas.
     * No escribe arrive_date: la columna se regenera desde BD (como CONTACTAR).
     *
     * @return array{0:int,1:int}
     */
    private function syncSeguimientoRecibirFechas(
        Worksheet $sheet,
        int $idContenedor,
        int $snapshotId,
        string $trigger
    ): array {
        $config = (array) config('seguimiento_drive_cells.sheets.Seguimiento.recibir', []);
        $startCol = (int) ($config['start_col'] ?? 14);
        $fechaColIndex = $startCol + (int) data_get($config, 'columns.fecha', 4);
        $codeColIndex = $startCol + (int) data_get($config, 'columns.code_supplier', 5);
        $clienteColIndex = $startCol + (int) data_get($config, 'columns.cliente', 2);

        $highestRow = (int) $sheet->getHighestDataRow();
        $upserted = 0;
        $history = 0;

        for ($row = 1; $row <= $highestRow; $row++) {
            $consLabel = trim((string) $sheet->getCell(Coordinate::stringFromColumnIndex($startCol) . $row)->getCalculatedValue());
            if ($consLabel !== '' && stripos($consLabel, 'TOTAL POR RECIBIR') !== false) {
                continue;
            }

            $codeSupplier = trim((string) $this->cellDisplayValue($sheet, $codeColIndex, $row));
            if ($codeSupplier === '') {
                continue;
            }

            $rawFecha = $this->cellDisplayValue($sheet, $fechaColIndex, $row);
            $fechaYmd = SeguimientoConsolidadoDateFormatter::parseCellToYmd($rawFecha);
            if ($fechaYmd === null) {
                continue;
            }

            $cliente = trim((string) $this->cellDisplayValue($sheet, $clienteColIndex, $row));
            $idProveedor = $this->resolveProveedorByCodeAndCliente($idContenedor, $codeSupplier, $cliente);
            if ($idProveedor === null) {
                continue;
            }

            $cellRef = Coordinate::stringFromColumnIndex($fechaColIndex) . $row;
            $result = $this->repository->upsertCell([
                'id_contenedor' => $idContenedor,
                'sheet_name' => 'Seguimiento',
                'row_key' => SeguimientoDriveCellRowKey::recibirProveedor($idProveedor),
                'column_key' => 'fecha',
                'id_cotizacion' => null,
                'id_proveedor' => $idProveedor,
                'cell_ref' => $cellRef,
                'row_number' => $row,
                'column_letter' => Coordinate::stringFromColumnIndex($fechaColIndex),
                'cell_value' => $fechaYmd,
                'is_manual' => false,
                'change_source' => $trigger,
                'snapshot_id' => $snapshotId,
            ]);

            $upserted++;
            if ($result['changed']) {
                $history++;
            }
        }

        return [$upserted, $history];
    }

    /**
     * Empareja la fila del Excel con un proveedor de este consolidado.
     * Si el cliente se repite, no basta el orden: hace falta el CBM.
     *
     * @param array<int, array<string, mixed>> $expectedItems
     * @param array<string, mixed> $rowData
     */
    private function matchUrgenciaProveedorEnItems(array $expectedItems, int $index, array $rowData): ?int
    {
        if (!isset($expectedItems[$index])) {
            return null;
        }

        $rowCliente = trim((string) ($rowData['cliente'] ?? ''));
        $expectedCliente = trim((string) ($expectedItems[$index]['cliente'] ?? ''));
        if ($rowCliente === '' || $expectedCliente === '' || strcasecmp($expectedCliente, $rowCliente) !== 0) {
            return null;
        }

        $sameName = 0;
        foreach ($expectedItems as $item) {
            $nombre = trim((string) ($item['cliente'] ?? ''));
            if ($nombre !== '' && strcasecmp($nombre, $rowCliente) === 0) {
                $sameName++;
            }
        }

        if ($sameName !== 1) {
            return null;
        }

        $candidate = (int) ($expectedItems[$index]['id_proveedor'] ?? 0);

        return $candidate > 0 ? $candidate : null;
    }

    /**
     * @param array<int, array<string, mixed>> $expectedItems
     */
    private function cotizacionIdDeProveedor(array $expectedItems, int $idProveedor): ?int
    {
        foreach ($expectedItems as $item) {
            if ((int) ($item['id_proveedor'] ?? 0) === $idProveedor) {
                $idCotizacion = (int) ($item['id_cotizacion'] ?? 0);

                return $idCotizacion > 0 ? $idCotizacion : null;
            }
        }

        $fromDb = DB::table('contenedor_consolidado_cotizacion_proveedores')
            ->where('id', $idProveedor)
            ->value('id_cotizacion');

        return $fromDb ? (int) $fromDb : null;
    }

    /**
     * Proveedor de este consolidado, o de otro que comparte el mismo Excel de Drive.
     *
     * @param callable(int):(?int) $resolve
     * @return array{id_contenedor:int,id_proveedor:int}|null
     */
    private function resolveNoteOwner(int $idContenedor, string $fileId, callable $resolve): ?array
    {
        $own = $resolve($idContenedor);
        if ($own !== null && (int) $own > 0) {
            return [
                'id_contenedor' => $idContenedor,
                'id_proveedor' => (int) $own,
            ];
        }

        return $this->resolveProveedorOnSharedFile($idContenedor, $fileId, $resolve);
    }

    /**
     * @param callable(int):(?int) $resolve
     * @return array{id_contenedor:int,id_proveedor:int}|null
     */
    private function resolveProveedorOnSharedFile(int $idContenedor, string $fileId, callable $resolve): ?array
    {
        $fileId = trim($fileId);
        if ($fileId === '') {
            return null;
        }

        $ids = DB::table('carga_consolidada_contenedor')
            ->where('excel_seguimiento_drive_file_id', $fileId)
            ->where('id', '!=', $idContenedor)
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $otherId) {
            $idProveedor = $resolve((int) $otherId);
            if ($idProveedor === null || (int) $idProveedor <= 0) {
                continue;
            }

            Log::info(self::LOG_PREFIX . ' Nota manual atribuida al consolidado dueño del proveedor', [
                'id_contenedor_excel' => $idContenedor,
                'id_contenedor_dueno' => (int) $otherId,
                'id_proveedor' => (int) $idProveedor,
            ]);

            return [
                'id_contenedor' => (int) $otherId,
                'id_proveedor' => (int) $idProveedor,
            ];
        }

        return null;
    }

    /**
     * @return int|null
     */
    private function resolveUrgenciaProveedor(
        int $idContenedor,
        string $cliente,
        string $cbm,
        string $celular = '',
        string $motivo = ''
    ): ?int {
        $id = $this->matchUrgenciaProveedor($idContenedor, $cliente, $cbm, $celular, $motivo);
        if ($id !== null || strtoupper(trim($motivo)) === '') {
            return $id;
        }

        // MOTIVO va en una celda fusionada: las filas siguientes muestran el estado de la primera.
        return $this->matchUrgenciaProveedor($idContenedor, $cliente, $cbm, $celular, '');
    }

    /**
     * @return int|null
     */
    private function matchUrgenciaProveedor(
        int $idContenedor,
        string $cliente,
        string $cbm,
        string $celular = '',
        string $motivo = ''
    ): ?int {
        $cliente = trim($cliente);
        if ($cliente === '') {
            return null;
        }

        $query = DB::table('contenedor_consolidado_cotizacion_proveedores as P')
            ->join('contenedor_consolidado_cotizacion as C', 'C.id', '=', 'P.id_cotizacion')
            ->where('P.id_contenedor', $idContenedor)
            ->whereNull('C.deleted_at')
            ->where('C.nombre', $cliente)
            ->whereIn('P.estados_proveedor', ['NC', 'WAIT', 'NP', 'WN', 'NR']);

        $motivo = strtoupper(trim($motivo));
        if ($motivo !== '') {
            $query->where('P.estados_proveedor', $motivo);
        }

        $cbmVal = $this->parseNumericCell($cbm);
        if ($cbmVal !== null) {
            $query->where(function ($q) use ($cbmVal) {
                $q->whereRaw('ROUND(COALESCE(P.cbm_total, 0), 2) = ?', [$cbmVal])
                    ->orWhereRaw('ROUND(COALESCE(P.cbm_total_china, 0), 2) = ?', [$cbmVal]);
            });
        }

        $celular = trim($celular);
        if ($celular !== '') {
            $normalized = preg_replace('/\s+/', '', $celular);
            $query->where(function ($q) use ($celular, $normalized) {
                $q->where('C.telefono', $celular)
                    ->orWhere('C.telefono', $normalized)
                    ->orWhereRaw('REPLACE(C.telefono, " ", "") = ?', [$normalized]);
            });
        }

        $matches = $query->orderBy('P.id')->pluck('P.id')->all();
        if (count($matches) === 1) {
            return (int) $matches[0];
        }

        if (count($matches) > 1 && $cbmVal === null) {
            return (int) $matches[0];
        }

        if ($cbmVal !== null || $motivo !== '' || $celular !== '') {
            return null;
        }

        $fallback = DB::table('contenedor_consolidado_cotizacion_proveedores as P')
            ->join('contenedor_consolidado_cotizacion as C', 'C.id', '=', 'P.id_cotizacion')
            ->where('P.id_contenedor', $idContenedor)
            ->whereNull('C.deleted_at')
            ->where('C.nombre', $cliente)
            ->whereIn('P.estados_proveedor', ['NC', 'WAIT', 'NP', 'WN', 'NR'])
            ->orderBy('P.id')
            ->value('P.id');

        return $fallback ? (int) $fallback : null;
    }

    /**
     * @return array<int, array{row:int, cliente:string, cbm:string, celular:string, motivo:string, note:string}>
     */
    private function collectUrgenciaSheetRows(
        Worksheet $sheet,
        int $startCol,
        int $clienteColIndex,
        int $cbmColIndex,
        int $celularColIndex,
        int $motivoColIndex,
        int $noteColIndex
    ): array {
        $highestRow = (int) $sheet->getHighestDataRow();
        $rows = [];

        for ($row = SeguimientoConsolidadoExcelService::SEGUIMIENTO_DATA_START_ROW; $row <= $highestRow; $row++) {
            $consLabel = trim((string) $sheet->getCell(Coordinate::stringFromColumnIndex($startCol) . $row)->getCalculatedValue());
            if ($consLabel !== '' && stripos($consLabel, 'TOTAL POR CONTACTAR') !== false) {
                break;
            }

            $cliente = trim((string) $this->cellDisplayValue($sheet, $clienteColIndex, $row));
            if ($cliente === '') {
                continue;
            }

            $rows[] = [
                'row' => $row,
                'cliente' => $cliente,
                'cbm' => trim((string) $this->cellDisplayValue($sheet, $cbmColIndex, $row)),
                'celular' => trim((string) $this->cellDisplayValue($sheet, $celularColIndex, $row)),
                'motivo' => trim((string) $this->cellDisplayValue($sheet, $motivoColIndex, $row)),
                'note' => trim((string) $this->cellDisplayValue($sheet, $noteColIndex, $row)),
            ];
        }

        return $rows;
    }

    private function parseNumericCell($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return round((float) $value, 2);
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        $text = str_replace(',', '.', preg_replace('/[^\d,.\-]/', '', $text) ?? '');

        return is_numeric($text) ? round((float) $text, 2) : null;
    }

    /**
     * @return array{id_cotizacion:int,id_proveedor:?int,row_key:string}|null
     */
    private function resolveCotizacionesRow(int $idContenedor, string $nombre, string $whatsapp, string $codeSupplier)
    {
        $query = DB::table('contenedor_consolidado_cotizacion')
            ->where('id_contenedor', $idContenedor)
            ->whereNull('deleted_at')
            ->where('nombre', $nombre);

        if ($whatsapp !== '') {
            $normalized = preg_replace('/\s+/', '', $whatsapp);
            $query->where(function ($q) use ($whatsapp, $normalized) {
                $q->where('telefono', $whatsapp)
                    ->orWhere('telefono', $normalized)
                    ->orWhereRaw('REPLACE(telefono, " ", "") = ?', [$normalized]);
            });
        }

        $cotizacion = $query->orderBy('id')->first();
        if (!$cotizacion) {
            return null;
        }

        $idCotizacion = (int) $cotizacion->id;
        $idProveedor = null;

        if ($codeSupplier !== '') {
            $proveedor = DB::table('contenedor_consolidado_cotizacion_proveedores')
                ->where('id_cotizacion', $idCotizacion)
                ->where('code_supplier', $codeSupplier)
                ->orderBy('id')
                ->first();

            if ($proveedor) {
                $idProveedor = (int) $proveedor->id;
            }
        }

        return [
            'id_cotizacion' => $idCotizacion,
            'id_proveedor' => $idProveedor,
            'row_key' => SeguimientoDriveCellRowKey::cotizaciones($idCotizacion, $idProveedor),
        ];
    }

    private function resolveProveedorByCodeAndCliente(int $idContenedor, string $codeSupplier, string $cliente): ?int
    {
        if ($cliente !== '') {
            $withCliente = DB::table('contenedor_consolidado_cotizacion_proveedores as P')
                ->join('contenedor_consolidado_cotizacion as C', 'C.id', '=', 'P.id_cotizacion')
                ->where('P.id_contenedor', $idContenedor)
                ->where('P.code_supplier', $codeSupplier)
                ->whereNull('C.deleted_at')
                ->where('C.nombre', $cliente)
                ->orderBy('P.id')
                ->first();

            if ($withCliente) {
                return (int) $withCliente->id;
            }
        }

        // Fallback: code en el consolidado (CLIENTE puede estar vacío por merge).
        $row = DB::table('contenedor_consolidado_cotizacion_proveedores as P')
            ->join('contenedor_consolidado_cotizacion as C', 'C.id', '=', 'P.id_cotizacion')
            ->where('P.id_contenedor', $idContenedor)
            ->where('P.code_supplier', $codeSupplier)
            ->whereNull('C.deleted_at')
            ->orderBy('P.id')
            ->first();

        return $row ? (int) $row->id : null;
    }

    /**
     * Reaplica notas manuales de Seguimiento (YIWU / CONTACTAR / URGENCIA) al Excel regenerado.
     */
    private function applyManualSeguimientoNotes(Worksheet $sheet, int $idContenedor): bool
    {
        $changed = false;
        $changed = $this->applyManualYiwuNotesFromDb($sheet, $idContenedor) || $changed;
        $changed = $this->applyManualContactarNotesFromDb($sheet, $idContenedor) || $changed;
        $changed = $this->applyManualUrgenciaNotesFromDb($sheet, $idContenedor) || $changed;

        return $changed;
    }

    private function applyManualYiwuNotesFromDb(Worksheet $sheet, int $idContenedor): bool
    {
        $notes = $this->repository->manualValuesByColumn($idContenedor, 'Seguimiento', 'yiwu_notas');
        if ($notes === []) {
            return false;
        }

        $config = (array) config('seguimiento_drive_cells.sheets.Seguimiento.yiwu', []);
        $startCol = (int) ($config['start_col'] ?? 2);
        $noteColIndex = $startCol + (int) data_get($config, 'columns.yiwu_notas.index', 10);
        $codeColIndex = $startCol + (int) data_get($config, 'columns.code_supplier', 3);
        $clienteColIndex = $startCol + (int) data_get($config, 'columns.cliente', 2);
        $highestRow = (int) $sheet->getHighestDataRow();
        $changed = false;

        for ($row = 1; $row <= $highestRow; $row++) {
            $codeSupplier = trim((string) $this->cellDisplayValue($sheet, $codeColIndex, $row));
            if ($codeSupplier === '') {
                continue;
            }

            $cliente = trim((string) $this->cellDisplayValue($sheet, $clienteColIndex, $row));
            $idProveedor = $this->resolveProveedorByCodeAndCliente($idContenedor, $codeSupplier, $cliente);
            if ($idProveedor === null) {
                continue;
            }

            $rowKey = SeguimientoDriveCellRowKey::yiwuProveedor($idProveedor);
            if (!isset($notes[$rowKey]) || $notes[$rowKey] === '') {
                continue;
            }

            $cellRef = Coordinate::stringFromColumnIndex($noteColIndex) . $row;
            $current = trim((string) $sheet->getCell($cellRef)->getValue());
            if ($current === $notes[$rowKey]) {
                continue;
            }

            $sheet->setCellValue($cellRef, $notes[$rowKey]);
            $changed = true;
        }

        return $changed;
    }

    private function applyManualContactarNotesFromDb(Worksheet $sheet, int $idContenedor): bool
    {
        $notes = $this->repository->manualValuesByColumn($idContenedor, 'Seguimiento', 'note');
        if ($notes === []) {
            return false;
        }

        $config = (array) config('seguimiento_drive_cells.sheets.Seguimiento.contactar', []);
        $startCol = (int) ($config['start_col'] ?? 22);
        $noteColIndex = $startCol + (int) data_get($config, 'columns.note.index', 6);
        $codeColIndex = $startCol + (int) data_get($config, 'columns.code_supplier', 4);
        $clienteColIndex = $startCol + (int) data_get($config, 'columns.cliente', 2);
        $highestRow = (int) $sheet->getHighestDataRow();
        $changed = false;

        for ($row = 1; $row <= $highestRow; $row++) {
            $codeSupplier = trim((string) $this->cellDisplayValue($sheet, $codeColIndex, $row));
            if ($codeSupplier === '') {
                continue;
            }

            $cliente = trim((string) $this->cellDisplayValue($sheet, $clienteColIndex, $row));
            $idProveedor = $this->resolveProveedorByCodeAndCliente($idContenedor, $codeSupplier, $cliente);
            if ($idProveedor === null) {
                continue;
            }

            $rowKey = SeguimientoDriveCellRowKey::contactarProveedor($idProveedor);
            if (!isset($notes[$rowKey]) || $notes[$rowKey] === '') {
                continue;
            }

            $cellRef = Coordinate::stringFromColumnIndex($noteColIndex) . $row;
            $current = trim((string) $sheet->getCell($cellRef)->getValue());
            if ($current === $notes[$rowKey]) {
                continue;
            }

            $sheet->setCellValue($cellRef, $notes[$rowKey]);
            $changed = true;
        }

        return $changed;
    }

    private function applyManualUrgenciaNotesFromDb(Worksheet $sheet, int $idContenedor): bool
    {
        $notes = $this->repository->manualValuesByColumn($idContenedor, 'Seguimiento', 'urgencia_notas');
        if ($notes === []) {
            return false;
        }

        $config = (array) config('seguimiento_drive_cells.sheets.Seguimiento.urgencia', []);
        $startCol = (int) ($config['start_col'] ?? 30);
        $noteColIndex = $startCol + (int) data_get($config, 'columns.urgencia_notas.index', 7);
        $items = app(SeguimientoConsolidadoExcelService::class)->buildUrgenciaItems($idContenedor);
        $changed = false;

        foreach ($items as $index => $item) {
            $idProveedor = (int) ($item['id_proveedor'] ?? 0);
            if ($idProveedor <= 0) {
                continue;
            }

            $rowKey = SeguimientoDriveCellRowKey::urgenciaProveedor($idProveedor);
            if (!isset($notes[$rowKey]) || $notes[$rowKey] === '') {
                continue;
            }

            $row = SeguimientoConsolidadoExcelService::SEGUIMIENTO_DATA_START_ROW + $index;
            $cellRef = Coordinate::stringFromColumnIndex($noteColIndex) . $row;
            $current = trim((string) $sheet->getCell($cellRef)->getValue());
            if ($current === $notes[$rowKey]) {
                continue;
            }

            $sheet->setCellValue($cellRef, $notes[$rowKey]);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Valor visible de celda (si está en merge, lee la celda master).
     *
     * @return mixed
     */
    private function cellDisplayValue(Worksheet $sheet, int $colIndex, int $row)
    {
        $cellRef = Coordinate::stringFromColumnIndex($colIndex) . $row;
        $cell = $sheet->getCell($cellRef);
        if ($cell->isInMergeRange()) {
            $mergeRange = $cell->getMergeRange();
            if (is_string($mergeRange) && $mergeRange !== '') {
                $boundaries = Coordinate::rangeBoundaries($mergeRange);
                // PhpSpreadsheet 1.30+ devuelve índice numérico de columna (ej. 21), no letra (U).
                $masterCol = $boundaries[0][0] ?? null;
                $masterRow = (int) ($boundaries[0][1] ?? 0);
                if ($masterCol !== null && $masterRow > 0) {
                    $masterColLetter = is_numeric($masterCol)
                        ? Coordinate::stringFromColumnIndex((int) $masterCol)
                        : (string) $masterCol;

                    return $sheet->getCell($masterColLetter . $masterRow)->getCalculatedValue();
                }
            }
        }

        return $cell->getCalculatedValue();
    }
}
