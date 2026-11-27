<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\NormalizesPagination;
use App\Http\Controllers\Controller;
use App\Models\SupportConversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportInboxController extends Controller
{
    use NormalizesPagination;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = SupportConversation::query()
            ->with(['client', 'queue', 'assignee', 'lastMessage', 'slaEvents']);

        if (! $user->hasPermissionTo('support.view_all')) {
            $query->where(function ($scope) use ($user) {
                $scope->whereHas('queue.members', function ($mq) use ($user) {
                    $mq->where('user_id', $user->id);
                })->orWhere('assigned_to_user_id', $user->id);
            });
        }

        // Filters (guard numeric IDs before querying PostgreSQL bigint columns)
        if ($request->filled('queue')) {
            $queueFilter = (string) $request->input('queue');
            if (! ctype_digit($queueFilter)) {
                return response()->json(['message' => 'El filtro de cola debe ser numérico.'], 422);
            }
            $query->where('queue_id', (int) $queueFilter);
        }

        if ($request->filled('assigned_to_me') && $request->boolean('assigned_to_me')) {
            $query->where('assigned_to_user_id', $user->id);
        }

        if ($request->filled('unassigned') && $request->boolean('unassigned')) {
            $query->whereNull('assigned_to_user_id');
        }

        if ($request->filled('assignee')) {
            $assigneeFilter = (string) $request->input('assignee');
            if (! ctype_digit($assigneeFilter)) {
                return response()->json(['message' => 'El filtro de asignado debe ser numérico.'], 422);
            }
            $query->where('assigned_to_user_id', (int) $assigneeFilter);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->input('priority'));
        }

        if ($request->filled('sla_state')) {
            $slaState = (string) $request->input('sla_state');
            if (in_array($slaState, ['warning', 'breach'], true)) {
                $query->whereHas('slaEvents', function ($q) use ($slaState) {
                    $q->where('level', $slaState);
                });
            } elseif ($slaState === 'ok') {
                $query->whereDoesntHave('slaEvents');
            }
        }

        if ($request->filled('unread') && $request->boolean('unread')) {
            $query->whereHas('messages', function ($msg) {
                $msg->where('client_visible', true);
            })->where(function ($unreadQuery) use ($user) {
                $unreadQuery->whereDoesntHave('readStates', function ($q) use ($user) {
                    $q->where('user_id', $user->id);
                })->orWhereHas('readStates', function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                        ->where(function ($sub) {
                            $sub->whereNull('last_read_message_id')
                                ->orWhereHas('conversation.messages', function ($msg) {
                                    $msg->where('id', '>', $msg->getModel()->getConnection()->raw('support_read_states.last_read_message_id'))
                                        ->where('client_visible', true);
                                });
                        });
                });
            });
        }

        if ($request->filled('client_search')) {
            $needle = addcslashes(trim((string) $request->input('client_search')), '%_\\');
            $query->whereHas('client', function ($q) use ($needle) {
                $q->where('document_number', 'ilike', '%'.$needle.'%')
                    ->orWhere('first_names', 'ilike', '%'.$needle.'%')
                    ->orWhere('last_names', 'ilike', '%'.$needle.'%');
            });
        }

        /*
         * Most recent activity first — and a conversation with no messages goes to the
         * **bottom**, not the top.
         *
         * PostgreSQL sorts NULLs first under `DESC` (and last under `ASC`), which is the
         * opposite of what an inbox wants: three conversations that had never been answered
         * outranked the one with a message from a minute ago. `NULLS LAST` states the intent
         * that the default was hiding.
         *
         * The tie-break on `id` is not cosmetic. Two conversations can share a
         * `last_message_at` to the microsecond, and without a deterministic second key
         * PostgreSQL is free to return them in a different order on every page load, so
         * paging through the inbox could show the same row twice and skip another.
         */
        $conversations = $query->orderByRaw('last_message_at DESC NULLS LAST')
            ->orderByDesc('id')
            ->paginate($this->perPage($request, 25));

        return response()->json($conversations);
    }
}
