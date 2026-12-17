<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\ConversationPolicy;
use App\Domain\Conversations\ConversationService;
use App\Domain\Conversations\Media;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * GET /media/{id}: streams a stored media file from outside the docroot (§8.1). Authorized through the
 * message's conversation (ConversationPolicy::view). Only images, audio, video and PDF are shown inline;
 * everything else downloads. The response carries a sandbox CSP so a file can never run script here.
 */
class MediaController extends Controller
{
    private const INLINE = '#^(image/(jpeg|png|gif|webp)|audio/[\w.+-]+|video/[\w.+-]+|application/pdf)$#';

    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/aac' => 'aac',
        'audio/mp4' => 'm4a', 'video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'text/plain' => 'txt',
    ];

    public function __invoke(Media $media): BinaryFileResponse
    {
        $conversation = $media->message?->conversation;
        abort_if($conversation === null, 404);
        Gate::authorize('view', $conversation);
        // Q-11: a file attached to another installation's message is not shown (404, so its existence is not confirmed).
        abort_unless(ConversationPolicy::messageVisibleTo(request()->user(), $media->message), 404);

        $path = ConversationService::mediaFilePath($media);
        abort_if($path === null, 404);

        $mime = strtolower(trim(explode(';', (string) $media->mime_type)[0]));
        if (! preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime)) {
            $mime = 'application/octet-stream';
        }
        $name = 'media-'.$media->id.'.'.(self::EXTENSIONS[$mime] ?? 'bin');
        $disposition = preg_match(self::INLINE, $mime) === 1 ? 'inline' : 'attachment';

        $response = response()->file($path, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=3600',
            'Content-Security-Policy' => 'sandbox',
        ]);
        $response->setContentDisposition($disposition, $name);

        return $response;
    }
}
