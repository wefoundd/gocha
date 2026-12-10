<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VerificationSubmission;
use App\Services\Media\PrivateMedia;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Streams private media. Every route here sits behind `signed:relative`: the
 * URL itself is the permission, handed out only in payloads built for the
 * people allowed to see the file (chat participants, or admins for
 * verification documents). No auth header is needed, so voice playback,
 * <img> tags and Linking.openURL work unchanged in shipped builds.
 *
 * BinaryFileResponse answers Range requests, so audio and video can seek.
 */
class MediaController extends Controller
{
    public function __construct(private readonly PrivateMedia $media) {}

    public function chat(Request $request, string $path): BinaryFileResponse
    {
        abort_unless(PrivateMedia::isChatPath($path), 404);

        $download = $request->boolean('dl');
        $name = $download ? (string) $request->query('name', '') : '';

        return $this->stream($request, $path, $download, $name);
    }

    public function verification(Request $request, VerificationSubmission $verificationSubmission): BinaryFileResponse
    {
        $path = (string) $verificationSubmission->document_path;
        abort_unless(PrivateMedia::isVerificationPath($path), 404);

        return $this->stream($request, $path, false, '');
    }

    private function stream(Request $request, string $path, bool $download, string $name): BinaryFileResponse
    {
        $file = $this->media->resolve($path);
        abort_if($file === null, 404);

        $contentType = PrivateMedia::contentType($path);
        $inline = ! $download && PrivateMedia::canBeInline($contentType);
        $name = $this->fileName($name !== '' ? $name : basename($path));

        $response = new BinaryFileResponse($file, 200, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            // If the file is ever opened as a page, it can run nothing and load nothing.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Referrer-Policy' => 'no-referrer',
        ], false, null, false, true);

        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $name,
            $this->asciiFallback($name),
        ));

        // The URL changes when it expires, so caching it for its remaining life is safe.
        $expires = (int) $request->query('expires', 0);
        $maxAge = max(0, min(3600, $expires - time()));
        $response->setPrivate();
        $response->setMaxAge($maxAge);

        return $response;
    }

    /** Content-Disposition rejects slashes; the shown name never needs them. */
    private function fileName(string $name): string
    {
        $name = trim(str_replace(['/', '\\', "\0"], '_', $name));

        return $name !== '' ? $name : 'file';
    }

    private function asciiFallback(string $name): string
    {
        $fallback = (string) preg_replace('/[^\x20-\x7E]|[%"]/', '_', $name);

        return $fallback !== '' ? $fallback : 'file';
    }
}
