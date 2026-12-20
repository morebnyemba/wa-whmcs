<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\ConversationPolicy;
use App\Domain\Conversations\ConversationService;
use App\Domain\Conversations\Media;
use App\Domain\Conversations\MediaPresenter;
use App\Domain\Webhooks\MediaFetcher;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * GET /media/{id}: streams a stored media file from outside the docroot (§8.1). Authorized through the
 * message's conversation (ConversationPolicy::view). Images, browser-playable audio and video, and PDF are
 * shown inline; everything else, and any file with ?download=1, downloads under the sender's (cleaned)
 * document name. Range requests work (BinaryFileResponse), so audio and video can seek. The response
 * carries a sandbox CSP so a file can never run script here.
 *
 * POST /media/{id}/retry (0.2.7): downloads a failed inbound attachment again, now, through MediaFetcher.
 */
class MediaController extends Controller
{
    private const INLINE = '#^(image/(jpeg|png|gif|webp)|audio/[\w.+-]+|video/[\w.+-]+|application/pdf)$#';

    public function __invoke(Request $request, Media $media): BinaryFileResponse
    {
        $this->authorizeMedia($request, $media);

        $path = ConversationService::mediaFilePath($media);
        abort_if($path === null, 404);

        $mime = MediaPresenter::mime($media->mime_type) ?? 'application/octet-stream';
        $download = $request->boolean('download') || preg_match(self::INLINE, $mime) !== 1;

        $response = response()->file($path, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=3600',
            'Content-Security-Policy' => 'sandbox',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $name = MediaPresenter::downloadName($media);
        $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'media-'.$media->id;
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $download ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE,
            $name,
            $fallback,
        ));

        return $response;
    }

    public function retry(Request $request, Media $media, MediaFetcher $fetcher): JsonResponse|RedirectResponse
    {
        $this->authorizeMedia($request, $media);
        $message = $media->message;

        $before = MediaPresenter::row($media, $message->type, $message->direction);
        if ($before['retry_url'] === null) {
            return $this->retryResponse($request, $media, 'This attachment does not need downloading again.', 409);
        }

        $media->forceFill(['status' => 'pending', 'attempts' => 0])->save();
        $result = $fetcher->fetch($media->refresh());

        $text = match ($result) {
            'stored' => 'Attachment downloaded.',
            'too_large' => 'The attachment is too large to download.',
            'pending' => 'WhatsApp did not answer in time. The gateway will try again in a minute.',
            default => 'The attachment still could not be downloaded. WhatsApp may no longer have it.',
        };

        return $this->retryResponse($request, $media, $text, $result === 'stored' ? 200 : 422);
    }

    private function authorizeMedia(Request $request, Media $media): void
    {
        $conversation = $media->message?->conversation;
        abort_if($conversation === null, 404);
        Gate::authorize('view', $conversation);
        // Q-11: a file attached to another installation's message is not shown (404, so its existence is not confirmed).
        abort_unless(ConversationPolicy::messageVisibleTo($request->user(), $media->message), 404);
    }

    private function retryResponse(Request $request, Media $media, string $text, int $status): JsonResponse|RedirectResponse
    {
        $media->refresh();
        $message = $media->message;
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $text,
                'media' => MediaPresenter::row($media, $message->type, $message->direction),
            ], $status);
        }

        $redirect = redirect()->to(route('conversations.show', $message->conversation_id).'#thread');

        return $status === 200 ? $redirect->with('status', $text) : $redirect->withErrors(['media' => $text]);
    }
}
