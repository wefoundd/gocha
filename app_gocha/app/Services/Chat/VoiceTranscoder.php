<?php

namespace App\Services\Chat;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Browsers other than Safari record voice notes as Opus in WebM or Ogg, which
 * iPhones cannot play. This converts them to AAC in MPEG-4 (.m4a) with ffmpeg,
 * the same format the phones record.
 *
 * ffmpeg is optional: when it is missing, disabled, too slow or fails, the
 * caller keeps the original recording, which still plays on Android and web.
 */
class VoiceTranscoder
{
    /**
     * @return string|null path of a temporary .m4a file the caller must delete, or null to keep the original
     */
    public function toM4a(string $sourcePath): ?string
    {
        if (! config('gocha.voice.transcode', true)) {
            return null;
        }

        $base = tempnam(sys_get_temp_dir(), 'gocha-voice-');
        if ($base === false) {
            return null;
        }
        // tempnam() made an empty file to reserve the name; ffmpeg needs the extension.
        @unlink($base);
        $target = $base.'.m4a';

        try {
            $process = new Process([
                (string) config('gocha.voice.ffmpeg_path', 'ffmpeg'),
                '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
                '-i', $sourcePath,
                '-vn', '-ac', '1', '-ar', '44100', '-c:a', 'aac', '-b:a', '64k',
                '-movflags', '+faststart',
                $target,
            ]);
            $process->setTimeout((float) config('gocha.voice.transcode_timeout_seconds', 20));
            $process->run();

            if ($process->isSuccessful() && is_file($target) && filesize($target) > 0) {
                return $target;
            }

            Log::warning('gocha.chat.voice_transcode_failed', [
                'exit_code' => $process->getExitCode(),
                'error' => mb_substr(trim($process->getErrorOutput()), 0, 300),
            ]);
        } catch (Throwable $e) {
            // ffmpeg not installed, proc_open disabled, or the time limit was hit.
            Log::warning('gocha.chat.voice_transcode_unavailable', ['error' => $e->getMessage()]);
        }

        @unlink($target);

        return null;
    }
}
