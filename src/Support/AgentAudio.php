<?php

namespace Packstub\Agents\Support;

use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use LengthException;
use Throwable;

/**
 * A recording decoded by the package's own ffmpeg to a 16 kHz mono 16-bit WAV in the temp folder. The caller removes
 * the file with forget(); decode() removes it itself when it throws.
 */
final class AgentAudio
{
    /** 16 kHz × 2 bytes × mono. */
    private const BYTES_PER_SECOND = 32000;

    private function __construct(public readonly string $path, public readonly float $seconds) {}

    /**
     * @throws InvalidArgumentException when ffmpeg cannot read the source as sound
     * @throws LengthException when the sound is longer than $maxSeconds
     */
    public static function decode(string $source, int $maxSeconds): self
    {
        $out = sys_get_temp_dir().'/agent-dictation-'.bin2hex(random_bytes(12)).'.wav';
        touch($out);
        chmod($out, 0600);

        try {
            $result = Process::timeout(20)->run([
                (string) config('packstub-agents.dictation.ffmpeg'),
                '-v', 'error', '-y', '-threads', '1', '-protocol_whitelist', 'file', '-i', $source,
                '-map', '0:a:0', '-ac', '1', '-ar', '16000', '-c:a', 'pcm_s16le',
                '-fs', (string) (($maxSeconds + 1) * self::BYTES_PER_SECOND), '-f', 'wav', $out,
            ]);
            $seconds = $result->successful() ? self::seconds($out) : 0.0;
        } catch (Throwable) {
            self::forget($out);

            throw new InvalidArgumentException('The recording cannot be read as sound.');
        }

        if ($seconds <= 0) {
            self::forget($out);

            throw new InvalidArgumentException('The recording cannot be read as sound.');
        }

        if ($seconds > $maxSeconds) {
            self::forget($out);

            throw new LengthException("The recording is longer than {$maxSeconds} seconds.");
        }

        return new self($out, $seconds);
    }

    public static function forget(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** The bytes after the 'data' chunk header, as seconds. */
    private static function seconds(string $path): float
    {
        $head = (string) file_get_contents($path, false, null, 0, 4096);
        $at = strpos($head, 'data', 12);

        if ($at === false) {
            return 0.0;
        }

        return max(0, (int) filesize($path) - $at - 8) / self::BYTES_PER_SECOND;
    }
}
