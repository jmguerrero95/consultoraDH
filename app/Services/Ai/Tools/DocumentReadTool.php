<?php

declare(strict_types=1);

namespace App\Services\Ai\Tools;

use App\Domain\Ai\AiToolRejected;
use App\Models\ClientDocument;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\IOFactory;
use Smalot\PdfParser\Parser;

/**
 * Reads a specific document the user is authorized to access.
 *
 * Reuses A05's document authorization and private storage.
 * No direct filesystem path exposure - returns content as text or indicates binary.
 */
final class DocumentReadTool extends AbstractAiTool
{
    public function name(): string
    {
        return 'document_read';
    }

    public function description(): string
    {
        return 'Lee el contenido de un documento específico. Solo documentos que el usuario puede leer según sus permisos. Devuelve texto extraído o metadatos para binarios.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'document_id' => [
                    'type' => 'integer',
                    'description' => 'Identificador del documento a leer.',
                ],
                'extract_text' => [
                    'type' => 'boolean',
                    'description' => 'Intentar extraer texto del documento (PDF, DOCX, TXT, MD).',
                    'default' => true,
                ],
            ],
            'required' => ['document_id'],
        ];
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function validate(array $arguments): array
    {
        $documentId = $this->requireId($arguments, 'document_id');
        $extractText = $arguments['extract_text'] ?? true;

        return [
            'document_id' => $documentId,
            'extract_text' => (bool) $extractText,
        ];
    }

    public function describe(array $arguments): string
    {
        return "Leer documento ID: {$arguments['document_id']}";
    }

    public function execute(array $arguments, User $user): array
    {
        $this->authorize($user, 'documents.view');

        $document = ClientDocument::query()
            ->with(['client', 'documentType'])
            ->find($arguments['document_id']);

        if ($document === null) {
            throw new AiToolRejected('Documento no encontrado.');
        }

        // Check visibility permissions
        if ($user->account_type === 'client') {
            if ((int) $document->client_id !== (int) ($user->client_id ?? 0)) {
                throw new AiToolRejected('No tiene acceso a este documento.');
            }
            if ($document->visibility->value !== 'client') {
                throw new AiToolRejected('Este documento no está disponible para cuentas de portal.');
            }
        }

        $disk = Storage::disk('documents');
        $path = $document->stored_path;

        if (! $disk->exists($path)) {
            throw new AiToolRejected('El archivo del documento no existe en almacenamiento.');
        }

        $content = '';
        $extracted = false;

        if ($arguments['extract_text']) {
            $content = $this->extractText($disk, $path, $document->mime_type);
            $extracted = $content !== '';
        }

        return [
            'document_id' => (int) $document->id,
            'client_id' => (int) $document->client_id,
            'client_name' => $document->client?->fullName(),
            'document_type_id' => (int) $document->document_type_id,
            'document_type_name' => $document->documentType?->name,
            'title' => $document->title,
            'description' => $document->description,
            'original_name' => $document->original_name,
            'mime_type' => $document->mime_type,
            'size_bytes' => (int) $document->size_bytes,
            'visibility' => $document->visibility->value,
            'review_status' => $document->review_status->value,
            'text_extracted' => $extracted,
            'content' => $extracted ? $content : null,
            'content_preview' => $extracted ? Str::limit($content, 2000) : null,
        ];
    }

    private const MAX_CONTENT_CHARS = 20_000;

    private function extractText(Filesystem $disk, string $path, string $mimeType): string
    {
        $tempPath = $disk->path($path);
        $downloadedTemp = null;

        if (! file_exists($tempPath)) {
            // For remote disks, download to an isolated temp file and remove it in finally.
            $downloadedTemp = tempnam(sys_get_temp_dir(), 'cdh-docread-');

            if ($downloadedTemp === false) {
                return '';
            }

            file_put_contents($downloadedTemp, $disk->get($path));
            $tempPath = $downloadedTemp;
        }

        try {
            $raw = match (true) {
                $mimeType === 'text/plain' || $mimeType === 'text/markdown' => file_get_contents($tempPath) ?: '',
                $mimeType === 'application/pdf' => $this->extractPdfText($tempPath),
                $mimeType === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => $this->extractDocxText($tempPath),
                $mimeType === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => $this->extractXlsxText($tempPath),
                $mimeType === 'text/csv' => file_get_contents($tempPath) ?: '',
                default => '',
            };

            return mb_strlen($raw) > self::MAX_CONTENT_CHARS
                ? mb_substr($raw, 0, self::MAX_CONTENT_CHARS).'… [truncado]'
                : $raw;
        } finally {
            if ($downloadedTemp !== null) {
                @unlink($downloadedTemp);
            }
        }
    }

    private function extractPdfText(string $path): string
    {
        try {
            $parser = new Parser;
            $pdf = $parser->parseFile($path);

            return $pdf->getText() ?: '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function extractDocxText(string $path): string
    {
        try {
            $phpWord = IOFactory::load($path);
            $text = '';
            foreach ($phpWord->getSections() as $section) {
                $text .= $this->extractPhpWordElements($section->getElements());
            }

            return $text;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param  iterable<object>  $elements
     */
    private function extractPhpWordElements(iterable $elements): string
    {
        $out = '';

        foreach ($elements as $element) {
            if ($element instanceof Table) {
                foreach ($element->getRows() as $row) {
                    $cells = [];
                    foreach ($row->getCells() as $cell) {
                        $cellText = trim(preg_replace('/\s+/', ' ', $this->extractPhpWordElements($cell->getElements())) ?? '');
                        if ($cellText !== '') {
                            $cells[] = $cellText;
                        }
                    }
                    if ($cells !== []) {
                        $out .= implode(' | ', $cells)."\n";
                    }
                }
            } elseif (method_exists($element, 'getElements')) {
                $nested = trim($this->extractPhpWordElements($element->getElements()));
                if ($nested !== '') {
                    $out .= $nested."\n";
                }
            } elseif (method_exists($element, 'getText')) {
                $val = $element->getText();
                if (is_string($val) && $val !== '') {
                    $out .= $val."\n";
                }
            }
        }

        return $out;
    }

    private function extractXlsxText(string $path): string
    {
        try {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $text = '';
            foreach ($spreadsheet->getAllSheets() as $sheet) {
                $maxRow = min($sheet->getHighestRow(), 1000);
                foreach ($sheet->getRowIterator(1, $maxRow) as $row) {
                    $cellIterator = $row->getCellIterator();
                    $cellIterator->setIterateOnlyExistingCells(true);
                    $rowText = [];
                    foreach ($cellIterator as $cell) {
                        $val = $cell->getValue();
                        if ($val !== null && $val !== '') {
                            $rowText[] = (string) $val;
                        }
                    }
                    if ($rowText !== []) {
                        $text .= implode("\t", $rowText)."\n";
                    }
                    if (mb_strlen($text) >= self::MAX_CONTENT_CHARS) {
                        break 2;
                    }
                }
            }
            $spreadsheet->disconnectWorksheets();

            return $text;
        } catch (\Throwable) {
            return '';
        }
    }
}
