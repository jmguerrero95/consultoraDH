<?php

declare(strict_types=1);

namespace App\Domain\Documents\Actions;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Documents\DocumentRequestStatus;
use App\Domain\Users\UserStatus;
use App\Jobs\SendWebPushNotification;
use App\Models\ClientDocumentRequest;
use App\Models\User;

final class ReviewDocumentRequest
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function handle(ClientDocumentRequest $request, string $decision, ?string $note, User $actor): ClientDocumentRequest
    {
        if ($request->status !== DocumentRequestStatus::Received) {
            throw DocumentNotApplicable::wrongState($request->status->value, DocumentRequestStatus::Reviewed->value);
        }

        $newStatus = $decision === 'approve' ? DocumentRequestStatus::Approved : DocumentRequestStatus::Rejected;

        if ($newStatus === DocumentRequestStatus::Rejected && trim((string) $note) === '') {
            throw DocumentNotApplicable::missingReason();
        }

        $request->forceFill([
            'status' => $newStatus->value,
            'reviewed_at' => now(),
            'reviewed_by' => $actor->id,
            'decision_note' => $note,
            'approved_at' => $newStatus === DocumentRequestStatus::Approved ? now() : null,
        ])->save();

        $this->audit->record(
            $newStatus === DocumentRequestStatus::Approved ? AuditAction::DocumentRequestApproved : AuditAction::DocumentRequestRejected,
            $actor,
            ['decision' => $decision, 'note' => $note],
            null,
            $request,
        );

        $portalUserIds = User::query()
            ->where('account_type', 'client')
            ->where('client_id', $request->client_id)
            ->where('status', UserStatus::Active->value)
            ->pluck('id');

        $isApproved = $newStatus === DocumentRequestStatus::Approved;
        $pushTitle = $isApproved ? 'Documento aprobado' : 'Documento requiere corrección';
        $pushBody = $isApproved
            ? "Tu documento «{$request->title}» fue aprobado por el equipo."
            : "Tu documento «{$request->title}» requiere un nuevo envío. Toca para ver las indicaciones.";

        foreach ($portalUserIds as $portalUserId) {
            SendWebPushNotification::dispatch(
                (int) $portalUserId,
                $pushTitle,
                $pushBody,
                [
                    'type' => 'document_reviewed',
                    'category' => 'documents',
                    'tag' => 'doc-request-'.(int) $request->id,
                    'url' => '/portal/solicitudes',
                    'private_title' => 'Actualización de documento · Consultora DH',
                    'private_body' => 'Tu solicitud de documento fue revisada. Toca para consultar el estado.',
                ],
            );
        }

        return $request;
    }
}
