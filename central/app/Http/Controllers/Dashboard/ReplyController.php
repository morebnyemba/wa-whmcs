<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\ReplyRejected;
use App\Domain\Conversations\ReplyService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * POST /conversations/{id}/messages (§6.4, §8.1): admin reply. Session auth + CSRF, ConversationPolicy
 * 'reply'. The window, opt-out and template rules are enforced in ReplyService, never only in the UI.
 *
 * Body: type=text, text | type=template, template_id, params{} | type=media, file, caption (Later flag).
 * JSON: 201 {message, uuid, wamid, status} accepted by Meta; 202 the same when it is persisted and queued;
 * 4xx {error: {code, message}, ...details}. Without JSON (no-JS form) it redirects back to the thread.
 */
class ReplyController extends Controller
{
    public function __invoke(Request $request, Conversation $conversation, ReplyService $replies): JsonResponse|RedirectResponse
    {
        Gate::authorize('reply', $conversation);
        /** @var Admin $admin */
        $admin = $request->user();

        $validator = Validator::make($request->all(), [
            'type' => ['required', 'string', 'in:text,template,media'],
            'text' => ['required_if:type,text', 'nullable', 'string', 'max:'.ReplyService::TEXT_MAX],
            'template_id' => ['required_if:type,template', 'nullable', 'integer', 'min:1'],
            'params' => ['nullable', 'array', 'max:50'],
            'params.*' => ['nullable', 'string', 'max:'.ReplyService::PARAM_MAX],
            'file' => ['required_if:type,media', 'nullable', 'file'],
            'caption' => ['nullable', 'string', 'max:'.ReplyService::CAPTION_MAX],
        ]);
        if ($validator->fails()) {
            return $this->reject($request, $conversation, new ReplyRejected('invalid_request', (string) $validator->errors()->first()),
                ['errors' => $validator->errors()->toArray()]);
        }
        $data = $validator->validated();
        $conversation->loadMissing(['whatsappNumber', 'waContact']);

        try {
            $result = match ($data['type']) {
                'text' => $replies->sendText($admin, $conversation, (string) $data['text']),
                'template' => $replies->sendTemplate($admin, $conversation, (int) $data['template_id'], (array) ($data['params'] ?? [])),
                'media' => $replies->sendMedia($admin, $conversation, $request->file('file'), $data['caption'] ?? null),
            };
        } catch (ReplyRejected $e) {
            return $this->reject($request, $conversation, $e);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $result['row'],
                'uuid' => $result['message']->uuid,
                'wamid' => $result['message']->wamid,
                'status' => $result['message']->status,
            ], $result['http']);
        }

        return redirect()->route('conversations.show', $conversation->id)
            ->with('status', $result['http'] === 201 ? 'Message sent.' : 'Message queued; it will be sent shortly.');
    }

    /** @param  array<string, mixed>  $extra */
    private function reject(Request $request, Conversation $conversation, ReplyRejected $e, array $extra = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]] + $e->details + $extra, $e->status);
        }

        return redirect()->route('conversations.show', $conversation->id)
            ->withErrors(['reply' => $e->getMessage()])
            ->withInput($request->except('file'));
    }
}
