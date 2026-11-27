<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Models\AiArtifact;
use App\Models\ClientDocument;
use App\Models\User;
use App\Services\Integrations\IntegrationConfig;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Delivers one authorized private document to a bound chat.
 *
 * ## The file, not a link
 *
 * The bot uploads the bytes with Telegram's `sendDocument`. It never returns a
 * URL, a storage path or a signed link: a permanent URL is a capability that
 * outlives the chat, and `stored_path` is internal metadata. The filename the
 * person sees is the original name, and the bytes are read from the private
 * `documents` disk on the server.
 *
 * ## Authorization is checked on the concrete file
 *
 * A generic "you may read documents" is not enough here. Before sending, this
 * service re-checks the employee's permission, that the document is not
 * archived, that the private file exists and that it fits Telegram's upload
 * limit. The caller's earlier query is not the authorization.
 */
final class TelegramDocumentDeliveryService
{
    /** Telegram's documented bot upload limit. */
    private const MAX_BYTES = 50 * 1024 * 1024;

    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly IntegrationConfig $integrations,
    ) {}

    /**
     * @param  callable|null  $beforeExternalEffect  invoked once, after every
     *                                               local check and before the
     *                                               sendDocument request
     */
    public function deliver(
        string $chatId,
        User $user,
        ClientDocument $document,
        ?callable $beforeExternalEffect = null,
    ): TelegramQueryResult {
        if ($user->cannot('documents.view')) {
            return new TelegramQueryResult('⛔ Su cuenta no tiene permiso para entregar documentos.');
        }

        if ($user->account_type !== 'staff') {
            return new TelegramQueryResult('⛔ Solo una cuenta de personal puede recibir documentos privados.');
        }

        if ($document->archived_at !== null) {
            return new TelegramQueryResult('⛔ Ese documento está archivado y no se puede entregar.');
        }

        $token = $this->integrations->telegramBotToken();

        if (! is_string($token) || $token === '') {
            return new TelegramQueryResult('⚠️ No hay un token de Telegram configurado para entregar el documento.');
        }

        $disk = Storage::disk('documents');

        if (! is_string($document->stored_path)
            || $document->stored_path === ''
            || ! $disk->exists($document->stored_path)) {
            return new TelegramQueryResult('⚠️ El archivo del documento no está disponible.');
        }

        try {
            $size = (int) $disk->size($document->stored_path);

            if ($size <= 0) {
                return new TelegramQueryResult('⚠️ El archivo del documento está vacío.');
            }

            if ($size > self::MAX_BYTES) {
                return new TelegramQueryResult('⚠️ El documento supera el límite de 50 MB de Telegram.');
            }

            // A stream, not `get()`: a 50 MB document does not need to be copied
            // into PHP memory before the upload starts. Http::attach() accepts a
            // resource and reads it while the request body is written.
            $bytes = $disk->readStream($document->stored_path);

            if ($bytes === false || $bytes === null) {
                throw new \RuntimeException('No se pudo abrir el archivo del documento.');
            }
        } catch (\Throwable $e) {
            Log::error('Telegram document could not be read', [
                'document_id' => $document->id,
                'error' => $e->getMessage(),
            ]);

            return new TelegramQueryResult('⚠️ No se pudo leer el archivo del documento.');
        }

        $filename = $this->filename($document);

        // The stream is closed no matter where this block stops. That includes
        // the durable marker callback: it is not an HTTP call, so its failure
        // propagates as-is (the external effect never started and the update
        // stays recoverable), but the handle must not leak because of it.
        try {
            // Durable marker before the call: the caller writes it to PostgreSQL
            // in its own statement, so a crash during upload cannot be replayed.
            if ($beforeExternalEffect !== null) {
                $beforeExternalEffect();
            }

            try {
                $response = Http::timeout(60)
                    ->attach('document', $bytes, $filename, [
                        'Content-Type' => $document->mime_type ?: 'application/octet-stream',
                    ])
                    ->post("https://api.telegram.org/bot{$token}/sendDocument", [
                        'chat_id' => $chatId,
                        'caption' => mb_substr($document->title, 0, 200),
                    ]);
            } catch (\Throwable $e) {
                Log::error('Telegram sendDocument failed', [
                    'document_id' => $document->id,
                    'error_class' => $e::class,
                ]);

                throw new TelegramExternalEffectFailed('Telegram sendDocument transport failed', 0, $e);
            }
        } finally {
            // Http has already read the stream into the request body by now.
            if (is_resource($bytes)) {
                fclose($bytes);
            }
        }

        if (! $response->successful()) {
            Log::warning('Telegram sendDocument rejected', [
                'document_id' => $document->id,
                'status' => $response->status(),
            ]);

            throw new TelegramExternalEffectFailed('Telegram sendDocument was rejected.');
        }

        $this->audit->record(AuditAction::DocumentDelivered, $user, [
            'document_id' => (int) $document->id,
            'client_id' => (int) $document->client_id,
            'chat_id' => $chatId,
            'channel' => 'telegram',
        ], null, $document);

        return new TelegramQueryResult(
            "📎 Documento entregado: {$document->title}\n"
            .'Archivo: '.$filename,
        );
    }

    /**
     * Deliver a private AI-generated artifact (PDF/XLSX/DOCX) owned by the bound
     * staff user directly to their Telegram chat.
     */
    public function deliverArtifact(
        string $chatId,
        User $user,
        AiArtifact $artifact,
        ?callable $beforeExternalEffect = null,
    ): bool {
        if ($user->account_type !== 'staff' || ! $artifact->isAccessibleBy($user) || $artifact->isExpired()) {
            return false;
        }

        $token = $this->integrations->telegramBotToken();

        if (! is_string($token) || $token === '') {
            return false;
        }

        $disk = Storage::disk('local');
        $path = (string) $artifact->storage_path;

        if ($path === '' || ! $disk->exists($path)) {
            return false;
        }

        try {
            $size = (int) $disk->size($path);

            if ($size <= 0 || $size > self::MAX_BYTES) {
                return false;
            }

            $stream = $disk->readStream($path);

            if (! is_resource($stream)) {
                return false;
            }
        } catch (\Throwable $e) {
            Log::warning('Telegram AI artifact could not be read', [
                'artifact_id' => $artifact->id,
                'error_class' => $e::class,
            ]);

            return false;
        }

        $filename = basename((string) $artifact->display_filename);
        $filename = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', $filename) ?? $filename);

        if ($filename === '') {
            $filename = 'archivo-ia-'.$artifact->id;
        }

        try {
            if ($beforeExternalEffect !== null) {
                $beforeExternalEffect();
            }

            $response = Http::timeout(60)
                ->attach('document', $stream, $filename, [
                    'Content-Type' => $artifact->mime_type ?: 'application/octet-stream',
                ])
                ->post("https://api.telegram.org/bot{$token}/sendDocument", [
                    'chat_id' => $chatId,
                    'caption' => '📎 '.mb_substr($filename, 0, 180),
                ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('Telegram AI artifact sendDocument failed', [
                'artifact_id' => $artifact->id,
                'error_class' => $e::class,
            ]);

            return false;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function filename(ClientDocument $document): string
    {
        $name = basename((string) $document->original_name);
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', $name) ?? $name;
        $name = trim($name);

        return $name === '' ? 'documento-'.$document->id : mb_substr($name, 0, 180);
    }
}
