<?php

namespace App\Domain\Conversations;

use App\Domain\Webhooks\MediaFetcher;

/**
 * How a media row shows in the inbox (0.2.7). One place decides:
 * - kind: image | audio | video | document. Images, audio and video play inline only when browsers can play
 *   the format (WhatsApp voice notes are audio/ogg, which Chrome, Edge, Firefox and current Safari play);
 *   anything else (AMR audio, 3GP video, office files) becomes a document card with a download link.
 * - a readable status line for files that are not stored yet (downloading, failed, too large).
 * - the download name: the sender's document name, cleaned, with an extension that matches the stored type.
 * Sender-given names are display data only: they never reach the file system (MediaFetcher names files).
 */
class MediaPresenter
{
    public const INLINE_IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public const INLINE_AUDIO = ['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/wav', 'audio/webm'];

    public const INLINE_VIDEO = ['video/mp4', 'video/webm'];

    public const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/aac' => 'aac',
        'audio/mp4' => 'm4a', 'audio/amr' => 'amr', 'audio/wav' => 'wav', 'audio/webm' => 'weba',
        'video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'video/webm' => 'webm', 'text/plain' => 'txt',
        'text/csv' => 'csv', 'application/zip' => 'zip',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    private const TYPE_LABELS = [
        'application/pdf' => 'PDF', 'text/plain' => 'Text', 'text/csv' => 'CSV', 'application/zip' => 'ZIP',
        'application/msword' => 'Word', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'Word',
        'application/vnd.ms-excel' => 'Excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'Excel',
        'application/vnd.ms-powerpoint' => 'PowerPoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'PowerPoint',
    ];

    /**
     * @return array{id: int, kind: string, label: string, mime_type: ?string, filename: string, size: ?string, type_label: string, status: string, note: ?string, url: ?string, download_url: ?string, retry_url: ?string}
     */
    public static function row(Media $media, ?string $messageType = null, ?string $direction = null): array
    {
        $mime = self::mime($media->mime_type);
        $kind = self::kind($mime, $messageType);
        $stored = $media->status === 'stored';
        $label = match ($kind) {
            'image' => $messageType === 'sticker' ? 'sticker' : 'image',
            'audio' => $messageType === 'audio' || $mime === 'audio/ogg' ? 'voice message' : 'audio file',
            'video' => 'video',
            default => 'document',
        };
        $canRetry = $direction !== 'out' && (string) $media->meta_media_id !== ''
            && (in_array($media->status, ['failed', 'expired'], true)
                || ($media->status === 'pending' && (int) $media->attempts >= MediaFetcher::MAX_ATTEMPTS));

        return [
            'id' => (int) $media->id,
            'kind' => $kind,
            'label' => $label,
            'mime_type' => $mime,
            'filename' => self::downloadName($media),
            'size' => self::size($media->file_size === null ? null : (int) $media->file_size),
            'type_label' => self::typeLabel($mime),
            'status' => (string) $media->status,
            'note' => $stored ? null : self::note((string) $media->status, $label, (int) $media->attempts, $canRetry),
            'url' => $stored ? route('media.show', $media->id) : null,
            'download_url' => $stored ? route('media.show', ['media' => $media->id, 'download' => 1]) : null,
            'retry_url' => $canRetry ? route('media.retry', $media->id) : null,
        ];
    }

    /** image | audio | video | document: what the browser can show inline. */
    public static function kind(?string $mime, ?string $messageType = null): string
    {
        if ($mime === null) {
            return match ($messageType) {
                'image', 'sticker' => 'image',
                default => 'document',
            };
        }
        if (in_array($mime, self::INLINE_IMAGES, true)) {
            return 'image';
        }
        if (in_array($mime, self::INLINE_AUDIO, true)) {
            return 'audio';
        }
        if (in_array($mime, self::INLINE_VIDEO, true)) {
            return 'video';
        }

        return 'document';
    }

    /** Lower-case type/subtype without parameters (audio/ogg; codecs=opus -> audio/ogg), or null. */
    public static function mime(?string $mime): ?string
    {
        $mime = strtolower(trim(explode(';', (string) $mime)[0]));

        return preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime) === 1 ? $mime : null;
    }

    /**
     * A sender's file name made safe to show and to offer as a download name: no path, no control or
     * bidi characters, at most 150 characters. Null when nothing useful is left.
     */
    public static function cleanFilename(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}"<>|:*?]+/u', '', $name) ?? '';
        $name = trim($name, " .\t");
        if ($name === '') {
            return null;
        }

        return mb_substr($name, 0, 150);
    }

    /** Download name: the cleaned sender name with an extension matching the stored type, else media-N.ext. */
    public static function downloadName(Media $media): string
    {
        $ext = self::EXTENSIONS[self::mime($media->mime_type) ?? ''] ?? 'bin';
        $name = self::cleanFilename($media->filename);
        if ($name === null) {
            return 'media-'.$media->id.'.'.$ext;
        }
        $current = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($current !== $ext && ! ($ext === 'jpg' && $current === 'jpeg')) {
            $name .= '.'.$ext;
        }

        return $name;
    }

    public static function size(?int $bytes): ?string
    {
        if ($bytes === null || $bytes < 0) {
            return null;
        }
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1024 * 1024) {
            return intdiv($bytes + 512, 1024).' KB';
        }
        $tenths = intdiv($bytes * 10 + 524288, 1048576);

        return intdiv($tenths, 10).'.'.($tenths % 10).' MB';
    }

    public static function typeLabel(?string $mime): string
    {
        if ($mime === null) {
            return 'File';
        }

        return self::TYPE_LABELS[$mime] ?? strtoupper(self::EXTENSIONS[$mime] ?? explode('/', $mime)[1]);
    }

    private static function note(string $status, string $label, int $attempts, bool $canRetry): string
    {
        return match ($status) {
            'pending' => $canRetry ? 'This '.$label.' could not be downloaded yet.' : 'Downloading this '.$label.'…',
            'too_large' => 'This '.$label.' is larger than '.intdiv(MediaFetcher::maxBytes(), 1048576).' MB, so it was not downloaded. Ask the customer to send a smaller file.',
            'expired' => 'This '.$label.' is no longer available from WhatsApp.',
            default => 'This '.$label.' could not be downloaded'.($attempts > 0 ? ' after '.$attempts.' '.($attempts === 1 ? 'try' : 'tries') : '').'.',
        };
    }
}
