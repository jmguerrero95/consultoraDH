<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Documents\Actions\CancelDocumentRequest;
use App\Domain\Documents\Actions\DocumentNotApplicable;
use App\Domain\Documents\Actions\RequestDocument;
use App\Domain\Documents\Actions\ReviewDocumentRequest;
use App\Domain\Documents\DocumentFileStore;
use App\Domain\Documents\DocumentRequestStatus;
use App\Domain\Users\UserStatus;
use App\Http\Controllers\Concerns\StreamsPrivateFiles;
use App\Http\Controllers\Controller;
use App\Jobs\SendWebPushNotification;
use App\Models\ClientDocument;
use App\Models\ClientDocumentRequest;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DocumentController extends Controller
{
    use StreamsPrivateFiles;

    public function __construct(
        private readonly RequestDocument $requester,
        private readonly ReviewDocumentRequest $reviewer,
        private readonly CancelDocumentRequest $canceller,
        private readonly DocumentFileStore $files,
        private readonly AuditRecorder $audit,
    ) {}

    public function indexTypes(Request $request): JsonResponse
    {
        $types = DocumentType::query()->orderBy('name')->get();

        return response()->json([
            'data' => $types->map(fn (DocumentType $t): array => [
                'id' => (int) $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
                'description' => $t->description,
                'retention_days' => $t->retention_days,
                'client_visible_default' => (bool) $t->client_visible_default,
                'active' => (bool) $t->active,
            ])->all(),
        ]);
    }

    /**
     * Create a document type.
     *
     * ## Why `slug` is derived rather than demanded
     *
     * The form asked for a `slug` next to the name, and the button was disabled until both were
     * filled. A slug is a machine key, so making a person invent one is asking them for something
     * they cannot know: `Cédula de Ciudadanía` becomes `cedula-de-ciudadania` or
     * `cedula_ciudadania` or `c-c`, and whichever they guess becomes the permanent identifier in
     * URLs and stored records. The screen looked broken instead of merely fussy.
     *
     * So the slug is derived from the name — accent-stripped, lowercased, non-alphanumerics to
     * hyphens — and remains **overridable**: an administrator who needs a specific key still sends
     * one. Derivation happens server-side so it does not depend on which client is asking, and
     * `Str::slug()` with the `es` transliteration already exists in the project for exactly this.
     *
     * Uniqueness is still enforced, and a derived slug that collides is a 422 naming the field,
     * rather than a silent suffix.
     */
    public function storeType(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            // No longer `required`: derived from the name when it is absent.
            'slug' => ['nullable', 'string', 'max:120', 'unique:document_types,slug'],
            'description' => ['nullable', 'string'],
            'retention_days' => ['nullable', 'integer', 'min:1'],
            'client_visible_default' => ['boolean'],
            'active' => ['boolean'],
        ]);

        $data['slug'] = filled($data['slug'] ?? null)
            ? $data['slug']
            : Str::slug($data['name']);

        // The derived value is not covered by the rule above, because the validator ran before it
        // existed. Checking it here keeps the same 422 rather than surfacing a unique-constraint
        // violation as a 500.
        if (DocumentType::query()->where('slug', $data['slug'])->exists()) {
            throw ValidationException::withMessages([
                'slug' => 'Ese identificador ya existe. Escriba uno distinto o cambie el nombre.',
            ]);
        }

        $type = DocumentType::query()->create($data);

        $this->audit->record(AuditAction::DocumentTypeCreated, $request->user(), ['name' => $type->name], null, $type);

        return response()->json(['id' => (int) $type->id, 'slug' => $type->slug], 201);
    }

    public function indexRequests(Request $request): JsonResponse
    {
        $query = ClientDocumentRequest::query()->with(['client', 'documentType'])->orderByDesc('created_at');

        if ($request->filled('client_id')) {
            $query->where('client_id', $request->integer('client_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        $requests = $query->paginate(max(1, min($request->integer('per_page', 20), 100)));

        return response()->json([
            'data' => $requests->map(fn (ClientDocumentRequest $r): array => $this->presentRequest($r))->all(),
            'pagination' => [
                'current_page' => $requests->currentPage(),
                'last_page' => $requests->lastPage(),
                'per_page' => $requests->perPage(),
                'total' => $requests->total(),
            ],
        ]);
    }

    public function storeRequest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'document_type_id' => ['required', 'integer', 'exists:document_types,id'],
            'title' => ['required', 'string', 'max:200'],
            'instructions' => ['nullable', 'string'],
            'due_on' => ['nullable', 'date'],
        ]);

        $docRequest = ClientDocumentRequest::query()->create($data + [
            'status' => DocumentRequestStatus::Requested->value,
            'requested_by' => $request->user()->id,
            'requested_at' => now(),
        ]);

        $this->audit->record(AuditAction::DocumentRequestCreated, $request->user(), [
            'title' => $docRequest->title,
            'client_id' => $docRequest->client_id,
        ], null, $docRequest);

        $portalUserIds = User::query()
            ->where('account_type', 'client')
            ->where('client_id', $docRequest->client_id)
            ->where('status', UserStatus::Active->value)
            ->pluck('id');

        $dueHint = $docRequest->due_on ? 'Fecha límite: '.$docRequest->due_on->format('d/m/Y') : 'Puedes cargarlo desde tu portal.';

        foreach ($portalUserIds as $portalUserId) {
            SendWebPushNotification::dispatch(
                (int) $portalUserId,
                'Nueva solicitud de documento',
                "{$docRequest->title}\n{$dueHint}",
                [
                    'type' => 'document_requested',
                    'category' => 'documents',
                    'tag' => 'doc-request-'.(int) $docRequest->id,
                    'url' => '/portal/solicitudes',
                    'private_title' => 'Solicitud de documento · Consultora DH',
                    'private_body' => 'Tienes una nueva solicitud de documento pendiente en tu portal.',
                ],
            );
        }

        return response()->json($this->presentRequest($docRequest), 201);
    }

    public function markReceived(ClientDocumentRequest $documentRequest, Request $request): JsonResponse
    {
        try {
            $result = $this->requester->handle($documentRequest, $request->user());
        } catch (DocumentNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], 409);
        }

        return response()->json($this->presentRequest($result));
    }

    public function reviewRequest(ClientDocumentRequest $documentRequest, Request $request): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', 'in:approve,reject'],
            'note' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->reviewer->handle($documentRequest, $data['decision'], $data['note'] ?? null, $request->user());
        } catch (DocumentNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], 409);
        }

        return response()->json($this->presentRequest($result));
    }

    public function cancelRequest(ClientDocumentRequest $documentRequest, Request $request): JsonResponse
    {
        try {
            $result = $this->canceller->handle($documentRequest, $request->string('reason')->toString(), $request->user());
        } catch (DocumentNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], 409);
        }

        return response()->json($this->presentRequest($result));
    }

    public function indexDocuments(Request $request): JsonResponse
    {
        $query = ClientDocument::query()->with(['client', 'documentType'])->orderByDesc('created_at');

        if ($request->filled('client_id')) {
            $query->where('client_id', $request->integer('client_id'));
        }
        if ($request->filled('document_type_id')) {
            $query->where('document_type_id', $request->integer('document_type_id'));
        }
        if ($request->filled('review_status')) {
            $query->where('review_status', $request->string('review_status')->toString());
        }

        $documents = $query->paginate(max(1, min($request->integer('per_page', 20), 100)));

        return response()->json([
            'data' => $documents->map(fn (ClientDocument $d): array => $this->presentDocument($d))->all(),
            'pagination' => [
                'current_page' => $documents->currentPage(),
                'last_page' => $documents->lastPage(),
                'per_page' => $documents->perPage(),
                'total' => $documents->total(),
            ],
        ]);
    }

    public function uploadDocument(Request $request): JsonResponse
    {
        $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'document_type_id' => ['required', 'integer', 'exists:document_types,id'],
            'document_request_id' => ['nullable', 'integer', 'exists:client_document_requests,id'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'visibility' => ['required', 'string', 'in:internal,client'],
            'file' => ['required', 'file', 'max:10240'],
        ]);

        // §39/R1: a request may only be attached to a document that belongs to the same
        // client and the same document type. Without this, a staff member could file one
        // client's file against another client's request, and the two records would
        // disagree about whose document it is.
        if ($request->filled('document_request_id')) {
            $linked = ClientDocumentRequest::query()->find($request->integer('document_request_id'));

            $mismatch = null;

            if ($linked === null) {
                $mismatch = 'request_not_found';
            } elseif ((int) $linked->client_id !== $request->integer('client_id')) {
                $mismatch = 'request_client_mismatch';
            } elseif ((int) $linked->document_type_id !== $request->integer('document_type_id')) {
                $mismatch = 'request_type_mismatch';
            }

            if ($mismatch !== null) {
                return response()->json([
                    'message' => 'La solicitud indicada no corresponde con el cliente o el tipo de documento.',
                    'code' => $mismatch,
                ], 422);
            }
        }

        $upload = $request->file('file');

        try {
            $this->files->assertAllowed($upload);
        } catch (DocumentNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], 422);
        }

        $document = ClientDocument::query()->create([
            'client_id' => $request->integer('client_id'),
            'document_type_id' => $request->integer('document_type_id'),
            'document_request_id' => $request->input('document_request_id'),
            'title' => $request->string('title')->toString(),
            'description' => $request->input('description'),
            'visibility' => $request->string('visibility')->toString(),
            'review_status' => 'received',
        ]);

        try {
            $this->files->store($document, $upload, (int) $request->user()->id, false);
        } catch (\Throwable) {
            $document->delete();

            return response()->json(['message' => 'No se pudo guardar el documento.'], 500);
        }

        $this->audit->record(AuditAction::DocumentUploaded, $request->user(), [
            'title' => $document->title,
            'client_id' => $document->client_id,
        ], null, $document);

        return response()->json($this->presentDocument($document), 201);
    }

    public function downloadDocument(ClientDocument $document): StreamedResponse
    {
        $path = $this->files->absolutePath($document);

        if ($path === null) {
            abort(404);
        }

        return $this->streamPrivateFile($path, $document->original_name, [
            'Content-Type' => $document->mime_type,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRequest(ClientDocumentRequest $r): array
    {
        return [
            'id' => (int) $r->id,
            'client_id' => (int) $r->client_id,
            'client_name' => $r->client?->fullName(),
            'document_type_id' => (int) $r->document_type_id,
            'document_type_name' => $r->documentType?->name,
            'title' => $r->title,
            'instructions' => $r->instructions,
            'status' => $r->status->value,
            'status_label' => $r->status->label(),
            'due_on' => $r->due_on?->format('Y-m-d'),
            'requested_at' => $r->requested_at?->toIso8601String(),
            'received_at' => $r->received_at?->toIso8601String(),
            'reviewed_at' => $r->reviewed_at?->toIso8601String(),
            'approved_at' => $r->approved_at?->toIso8601String(),
            'decision_note' => $r->decision_note,
            'cancelled_at' => $r->cancelled_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDocument(ClientDocument $d): array
    {
        return [
            'id' => (int) $d->id,
            'client_id' => (int) $d->client_id,
            'client_name' => $d->client?->fullName(),
            'document_type_id' => (int) $d->document_type_id,
            'document_type_name' => $d->documentType?->name,
            // Which request this document answers, when it answers one. A reviewer sees
            // a document attached to a request and needs to be able to say so without
            // querying both tables.
            'document_request_id' => $d->document_request_id,
            'title' => $d->title,
            'description' => $d->description,
            'original_name' => $d->original_name,
            'mime_type' => $d->mime_type,
            'size_bytes' => (int) $d->size_bytes,
            'visibility' => $d->visibility->value,
            'review_status' => $d->review_status->value,
            'review_status_label' => $d->review_status->label(),
            'uploaded_via_portal' => (bool) $d->uploaded_via_portal,
            'retention_until' => $d->retention_until?->format('Y-m-d'),
            'archived_at' => $d->archived_at?->toIso8601String(),
            'created_at' => $d->created_at->toIso8601String(),
        ];
    }
}
