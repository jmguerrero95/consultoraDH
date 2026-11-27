<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Planillas\Actions\CancelSheet;
use App\Domain\Planillas\Actions\EditSheetHeader;
use App\Domain\Planillas\Actions\EditSheetLine;
use App\Domain\Planillas\Actions\MarkSheetPaid;
use App\Domain\Planillas\Actions\ReturnSheetToDraft;
use App\Domain\Planillas\Actions\SubmitSheet;
use App\Domain\Planillas\Actions\ValidateSheetToReady;
use App\Domain\Planillas\CandidateRoster;
use App\Domain\Planillas\ContributionSheetStatus;
use App\Domain\Planillas\CreateContributionSheet;
use App\Domain\Planillas\PlanillaExporter;
use App\Domain\Planillas\PlanillaFileStore;
use App\Domain\Planillas\PlanillaOperator;
use App\Domain\Planillas\PlanillaPdfExport;
use App\Domain\Planillas\PlanillaXlsxExport;
use App\Domain\Planillas\SheetNotApplicable;
use App\Http\Controllers\Concerns\StreamsPrivateFiles;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\ContributionSheet;
use App\Models\ContributionSheetFile;
use App\Models\ContributionSheetLine;
use App\Models\MonthlyPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class PlanillaController extends Controller
{
    use StreamsPrivateFiles;

    public const PERMISSION = 'planillas.view';

    public function __construct(
        private readonly CreateContributionSheet $creator,
        private readonly CandidateRoster $roster,
        private readonly ValidateSheetToReady $validator,
        private readonly SubmitSheet $submitter,
        private readonly MarkSheetPaid $marker,
        private readonly CancelSheet $canceller,
        private readonly ReturnSheetToDraft $returner,
        private readonly EditSheetLine $editLine,
        private readonly EditSheetHeader $editHeader,
        private readonly PlanillaExporter $exporter,
        private readonly PlanillaFileStore $files,
        private readonly PlanillaXlsxExport $xlsxExport,
        private readonly PlanillaPdfExport $pdfExport,
        private readonly AuditRecorder $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = ContributionSheet::query()
            ->with(['company', 'period'])
            ->orderByDesc('created_at');

        if ($request->filled('period_id')) {
            $query->where('monthly_period_id', $request->integer('period_id'));
        }
        if ($request->filled('company_id')) {
            $query->where('company_id', $request->integer('company_id'));
        }
        if ($request->filled('operator')) {
            $query->where('operator', $request->string('operator')->toString());
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($q) use ($search): void {
                $q->where('reference', 'ilike', '%'.$search.'%')
                    ->orWhere('sheet_number', 'ilike', '%'.$search.'%');
            });
        }

        $sheets = $query->paginate(max(1, min($request->integer('per_page', 20), 100)));

        return response()->json($this->exporter->listSummary($sheets->items()) + [
            'pagination' => [
                'current_page' => $sheets->currentPage(),
                'last_page' => $sheets->lastPage(),
                'per_page' => $sheets->perPage(),
                'total' => $sheets->total(),
            ],
        ]);
    }

    public function show(ContributionSheet $planilla): JsonResponse
    {
        return response()->json($this->exporter->summary($planilla));
    }

    public function preview(Request $request): JsonResponse
    {
        $period = MonthlyPeriod::query()->findOrFail($request->integer('period_id'));
        $company = Company::query()->findOrFail($request->integer('company_id'));

        return response()->json($this->creator->preview($period, $company));
    }

    public function store(Request $request): JsonResponse
    {
        $period = MonthlyPeriod::query()->findOrFail($request->integer('period_id'));
        $company = Company::query()->findOrFail($request->integer('company_id'));

        $operator = $request->string('operator')->toString();
        $operatorOtherName = $request->input('operator_other_name');
        $notes = $request->input('notes');
        $digest = $request->string('source_digest')->toString();

        try {
            $sheet = $this->creator->create($period, $company, $operator, $operatorOtherName, $notes, $digest, $request->user());
        } catch (SheetNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }

        return response()->json($this->exporter->summary($sheet), 201);
    }

    public function validate(ContributionSheet $planilla, Request $request): JsonResponse
    {
        try {
            $result = $this->validator->handle($planilla, $request->user());
        } catch (SheetNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }

        // The validator reads and writes under lock; the route-bound model is stale.
        // Refresh to return the authoritative persisted status.
        $planilla->refresh();

        return response()->json($result->toArray() + ['status' => $planilla->status->value]);
    }

    public function submit(ContributionSheet $planilla, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sheet_number' => ['nullable', 'string', 'max:100'],
            'reference' => ['nullable', 'string', 'max:100'],
            'submitted_on' => ['required', 'date'],
        ]);

        try {
            $sheet = $this->submitter->handle(
                $planilla,
                $validated['sheet_number'] ?? null,
                $validated['reference'] ?? null,
                $validated['submitted_on'],
                $request->user(),
            );
        } catch (SheetNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }

        return response()->json($this->exporter->summary($sheet));
    }

    public function markPaid(ContributionSheet $planilla, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'paid_on' => ['required', 'date'],
        ]);

        try {
            $sheet = $this->marker->handle($planilla, $validated['paid_on'], $request->user());
        } catch (SheetNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }

        return response()->json($this->exporter->summary($sheet));
    }

    public function cancel(ContributionSheet $planilla, Request $request): JsonResponse
    {
        try {
            $sheet = $this->canceller->handle($planilla, $request->string('reason')->toString(), $request->user());
        } catch (SheetNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }

        return response()->json($this->exporter->summary($sheet));
    }

    public function returnToDraft(ContributionSheet $planilla, Request $request): JsonResponse
    {
        try {
            $sheet = $this->returner->handle($planilla, $request->user());
        } catch (SheetNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }

        return response()->json($this->exporter->summary($sheet));
    }

    public function uploadFile(ContributionSheet $planilla, Request $request): JsonResponse
    {
        // A terminal planilla is history. Its files and its reason are kept, but
        // nothing new is written into it: attaching a receipt to a cancelled or paid
        // month would be editing a closed record. The screen no longer offers the
        // control; this is what actually refuses it.
        if ($planilla->status->isTerminal()) {
            return response()->json([
                'message' => 'Una planilla '.mb_strtolower($planilla->status->label()).' ya no admite comprobantes.',
                'code' => 'sheet_locked',
            ], 409);
        }

        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpeg,png'],
            'kind' => ['required', 'string', 'in:operator_pdf,payment_receipt,other'],
        ]);

        $upload = $request->file('file');
        $kind = $request->string('kind')->toString();

        try {
            $file = $this->files->store($planilla, $upload, $kind, (int) $request->user()->id);
        } catch (Throwable) {
            return response()->json(['message' => 'No se pudo guardar el archivo.'], 500);
        }

        $this->audit->record(AuditAction::ContributionSheetFileUploaded, $request->user(), [
            'kind' => $kind,
            'original_name' => $file->original_name,
        ], null, $planilla);

        return response()->json([
            'id' => (int) $file->id,
            'kind' => $file->kind,
            'original_name' => $file->original_name,
            'size_bytes' => (int) $file->size_bytes,
            'created_at' => $file->created_at->toIso8601String(),
        ], 201);
    }

    public function downloadFile(ContributionSheet $planilla, ContributionSheetFile $file): StreamedResponse
    {
        abort_unless($file->contribution_sheet_id === $planilla->id, 404);

        $path = $this->files->absolutePath($file);

        if ($path === null) {
            abort(404);
        }

        return $this->streamPrivateFile($path, $file->original_name, [
            'Content-Type' => $file->mime_type,
        ]);
    }

    public function exportXlsx(ContributionSheet $planilla): StreamedResponse
    {
        $path = $this->xlsxExport->generate($planilla);

        return $this->streamPrivateFile(
            $path,
            'planilla_'.$planilla->id.'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            deleteAfterSend: true,
        );
    }

    public function exportPdf(ContributionSheet $planilla): StreamedResponse
    {
        $path = $this->pdfExport->generate($planilla);

        return $this->streamPrivateFile(
            $path,
            'planilla_'.$planilla->id.'.pdf',
            ['Content-Type' => 'application/pdf'],
            deleteAfterSend: true,
        );
    }

    /**
     * §23 — edit one draft line's operational values.
     *
     * Each field is validated only when the caller actually sends it, so a request that
     * types the amount does not have to restate `included`, and one that excludes a
     * candidate does not have to restate the amount. `null` is a real value here — it
     * clears the amount — which is why presence is read from the raw input rather than
     * from the validated array, where a null would have been dropped.
     *
     * `included` is read with an explicit JSON-boolean comparison instead of the
     * `boolean` rule, because `boolean` also accepts `false` and `null` for the same
     * field, and the difference between them here is whether a line ends up included or
     * excluded with no reason.
     */
    public function updateLine(Request $request, ContributionSheet $planilla, ContributionSheetLine $line): JsonResponse
    {
        abort_unless($line->contribution_sheet_id === $planilla->id, 404);

        $rules = [];
        $changes = [];

        if ($request->has('liquidated_amount_cop')) {
            $rules['liquidated_amount_cop'] = ['nullable', 'integer', 'min:0'];
        }

        if ($request->has('included')) {
            $rules['included'] = ['boolean'];
        }

        if ($request->has('exclusion_reason')) {
            $rules['exclusion_reason'] = ['nullable', 'string', 'max:500'];
        }

        // §23: excluding somebody requires saying why, answered as input validation (422)
        // rather than as a state conflict — nothing about the sheet's state is wrong here,
        // the request simply omits a field it depends on.
        if (array_key_exists('included', $rules) && $this->toBool($request->input('included')) === false) {
            $rules['exclusion_reason'] = ['required', 'string', 'max:500'];
        }

        if ($rules === []) {
            return response()->json([
                'message' => 'No se envió ningún campo editable.',
                'code' => 'nothing_to_update',
            ], 422);
        }

        $validated = $request->validate($rules);

        foreach (array_keys($rules) as $field) {
            if ($field === 'included') {
                $changes['included'] = $this->toBool($request->input('included'));

                continue;
            }

            if (! array_key_exists($field, $validated)) {
                continue;
            }

            $changes[$field] = $field === 'liquidated_amount_cop'
                ? ($validated[$field] === null ? null : (int) $validated[$field])
                : $validated[$field];
        }

        try {
            $this->editLine->handle($line, $changes, $request->user());
        } catch (SheetNotApplicable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
            ], $e->reason === 'line_not_found' ? 404 : 409);
        }

        return response()->json($this->exporter->summary($planilla->refresh()));
    }

    /** §23 — operator, the name for "other", and the internal note, on a draft. */
    public function update(Request $request, ContributionSheet $planilla): JsonResponse
    {
        $data = $request->validate([
            'operator' => ['sometimes', 'string', 'in:simple,arus,other'],
            'operator_other_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->editHeader->handle($planilla, $data, $request->user());
        } catch (SheetNotApplicable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
            ], 409);
        }

        return response()->json($this->exporter->summary($planilla->refresh()));
    }

    /** `null` is false here, and only the JSON boolean `false` means "exclude". */
    private function toBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }

    public function vocabulary(): JsonResponse
    {
        return response()->json([
            'operators' => PlanillaOperator::options(),
            'statuses' => ContributionSheetStatus::options(),
        ]);
    }
}
