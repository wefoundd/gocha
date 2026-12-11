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
    /** Container formats this converts, as named by ChatUploadInspector (also ffmpeg's demuxer names). */
    public const INPUT_FORMATS = ['webm', 'ogg'];

    /**
     * The ffmpeg command line. The input format is forced and only local files
     * may be opened: ffmpeg otherwise guesses the format from the content, and
     * a crafted upload (for example a playlist) could make it read other files
     * on the server or fetch URLs. The only path written is $targetPath.
     *
     * @return list<string>
     */
    public function command(string $sourcePath, string $targetPath, string $format): array
    {
        return [
            (string) config('gocha.voice.ffmpeg_path', 'ffmpeg'),
            '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-protocol_whitelist', 'file',
            '-f', $format,
            '-i', $sourcePath,
            '-vn', '-sn', '-dn', '-ac', '1', '-ar', '44100', '-c:a', 'aac', '-b:a', '64k',
            '-movflags', '+faststart',
            '-f', 'ipod',
            $targetPath,
        ];
    }

    /**
     * The recording's length in seconds, measured with ffprobe (2-08: the
     * transcription cap must not trust the client's durationSec). Only local
     * files may be opened, as for ffmpeg. Null when ffprobe is missing or fails.
     */
    public function durationSeconds(string $path): ?float
    {
        try {
            $process = new Process([
                (string) config('gocha.voice.ffprobe_path', 'ffprobe'),
                '-v', 'error', '-protocol_whitelist', 'file',
                '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1',
                $path,
            ]);
            $process->setTimeout(10.0);
            $process->run();
            $value = trim($process->getOutput());

            return $process->isSuccessful() && is_numeric($value) && (float) $value > 0 ? (float) $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  string  $format  the container ChatUploadInspector detected: one of INPUT_FORMATS
     * @return string|null path of a temporary .m4a file the caller must delete, or null to keep the original
     */
    public function toM4a(string $sourcePath, string $format): ?string
    {
        if (! config('gocha.voice.transcode', true) || ! in_array($format, self::INPUT_FORMATS, true)) {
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
            $process = new Process($this->command($sourcePath, $target, $format));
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
