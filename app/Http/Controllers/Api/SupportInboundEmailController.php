<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Support\Events\SupportConversationCreated;
use App\Http\Controllers\Concerns\NormalizesPagination;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\SupportConversation;
use App\Models\SupportInboundEmail;
use App\Models\SupportMessage;
use App\Models\SupportQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportInboundEmailController extends Controller
{
    use NormalizesPagination;

    public function index(Request $request): JsonResponse
    {
        $query = SupportInboundEmail::query()
            ->with(['linkedConversation.client', 'linker', 'discarder'])
            ->where('status', 'quarantined')
            ->orderByDesc('created_at');

        if ($request->filled('search')) {
            $needle = addcslashes(trim((string) $request->input('search')), '%_\\');
            $query->where(function ($q) use ($needle) {
                $q->where('from_address', 'ilike', '%'.$needle.'%')
                    ->orWhere('to_address', 'ilike', '%'.$needle.'%')
                    ->orWhere('subject', 'ilike', '%'.$needle.'%');
            });
        }

        $emails = $query->paginate($this->perPage($request, 25));

        return response()->json($emails);
    }

    public function link(Request $request, SupportInboundEmail $email): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => 'required|integer|exists:clients,id',
            'subject' => 'required|string|max:255',
            'queue_id' => 'nullable|integer|exists:support_queues,id',
        ]);

        if (! $email->isQuarantined()) {
            return response()->json(['message' => 'Este correo ya fue procesado'], 409);
        }

        $client = Client::find($validated['client_id']);

        return DB::transaction(function () use ($email, $client, $validated, $request) {
            $lockedEmail = SupportInboundEmail::query()
                ->whereKey($email->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedEmail->isQuarantined()) {
                return response()->json(['message' => 'Este correo ya fue procesado'], 409);
            }

            $queueId = $validated['queue_id'] ?? null;
            if ($queueId === null) {
                $defaultQueue = SupportQueue::where('is_default', true)->where('active', true)->first();
                if ($defaultQueue === null) {
                    return response()->json([
                        'message' => 'No hay una cola por defecto configurada. Elija una cola.',
                        'code' => 'no_default_queue',
                    ], 409);
                }
                $queueId = $defaultQueue->id;
            }

            // Create conversation bound to a real queue so it appears in the inbox
            $conversation = SupportConversation::create([
                'client_id' => $client->id,
                'queue_id' => $queueId,
                'subject' => $validated['subject'],
                'status' => 'waiting_staff',
                'priority' => 'normal',
                'origin_channel' => 'email',
                'created_by_user_id' => $request->user()->id,
            ]);

            // Create the message from the inbound email
            $message = SupportMessage::create([
                'conversation_id' => $conversation->id,
                'author_user_id' => null,
                'sender_kind' => 'external',
                'message_kind' => 'message',
                'channel' => 'email',
                'body_text' => $lockedEmail->body_text,
                'client_visible' => true,
                'external_message_id' => $lockedEmail->external_message_id,
                'ingress_fingerprint' => $lockedEmail->ingress_fingerprint,
                'email_from' => $lockedEmail->from_address,
                'email_to' => $lockedEmail->to_address,
            ]);

            $conversation->update([
                'last_message_id' => $message->id,
                'last_message_at' => $message->created_at ?? now(),
            ]);

            $lockedEmail->status = 'linked';
            $lockedEmail->linked_conversation_id = $conversation->id;
            $lockedEmail->linked_by = $request->user()->id;
            $lockedEmail->linked_at = now();
            $lockedEmail->save();

            DB::afterCommit(function () use ($conversation, $request): void {
                event(new SupportConversationCreated($conversation->fresh(['client', 'queue', 'assignee']), $request->user()));
            });

            return response()->json($conversation->fresh(['client', 'queue']));
        });
    }

    public function discard(Request $request, SupportInboundEmail $email): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        if (! $email->isQuarantined()) {
            return response()->json(['message' => 'Este correo ya fue procesado'], 409);
        }

        $email->update([
            'status' => 'discarded',
            'reason' => $validated['reason'],
            'discarded_by' => $request->user()->id,
            'discarded_at' => now(),
        ]);

        return response()->json($email);
    }
}
