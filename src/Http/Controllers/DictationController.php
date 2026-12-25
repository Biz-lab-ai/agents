<?php

namespace Packstub\Agents\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Ai\Transcription;
use LengthException;
use Packstub\Agents\Exceptions\AgentProviderFailure;
use Packstub\Agents\Facades\Agents;
use Packstub\Agents\Support\AgentAudio;
use Packstub\Agents\Support\AgentBudget;
use Packstub\Agents\Support\AgentModels;
use Packstub\Agents\Support\AgentSideCalls;
use Throwable;
use UnexpectedValueException;

/**
 * The microphone button's endpoint. It refuses: switched off (404), the assistant off, the budget spent or no priced
 * speech-to-text model (403), a bad upload or key (422). Otherwise it decodes the recording with the package's own
 * ffmpeg, recognizes it with the catalog's speech-to-text model and answers {"text"}.
 */
class DictationController
{
    private const TIMEOUT = 120;

    private const RETRY_AFTER_CAP = 10;

    public const MAX_STEPS = 3;

    // Laravel\Ai\Gateway\...\HandlesFailoverErrors tries each call twice and caps Retry-After at 10 s: the whole chain can run this long.
    private const STALE_PENDING_SECONDS = self::MAX_STEPS * (2 * self::TIMEOUT + self::RETRY_AFTER_CAP) + 50;

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless((bool) config('packstub-agents.dictation.enabled'), 404);

        if (! AgentModels::enabled()) {
            return $this->refuse('off', AgentModels::unavailable() ?? __(':name is switched off.', ['name' => Agents::name()]));
        }

        if (($refusal = AgentBudget::refusal()) !== null) {
            return $this->refuse('budget', $refusal);
        }

        if (($chain = AgentModels::speechToTextChain())['rows'] === []) {
            return $this->refuse('model', __('No speech-to-text model is available.'));
        }

        Validator::validate(
            ['audio' => $request->file('audio'), 'idempotency_key' => $request->header('Idempotency-Key')],
            [
                'audio' => ['required', 'file', 'max:25600', 'mimetypes:audio/webm,video/webm,audio/mp4,video/mp4,audio/ogg,video/ogg,application/ogg'],
                'idempotency_key' => ['required', 'uuid'],
            ],
        );

        $user = $request->user() ?? abort(403);
        $tenant = Agents::tenant()?->getKey();
        $tenant = $tenant === null ? null : (string) $tenant;
        $row = ['tenant' => $tenant ?? '', 'participant_type' => $user->getMorphClass(), 'participant_id' => $user->getKey(), 'idempotency_key' => (string) $request->header('Idempotency-Key')];
        $textKey = 'packstub-agents-dictation:'.sha1(implode('|', $row));

        $upload = $request->file('audio');
        $hash = (string) hash_file('sha256', $upload->getRealPath());

        $audio = $this->admit($row, $hash, $textKey, $upload);

        if ($audio instanceof JsonResponse) {
            return $audio;
        }

        try {

            $response = Transcription::fromPath($audio->path)->timeout(self::TIMEOUT)->generate(provider: $chain['providers']);
            $name = $response->meta->provider ?? throw new UnexpectedValueException('The transcription response names no provider.');
            $used = $chain['rows'][$name];
            $text = (string) $response;

            Cache::put($textKey, $text, 600);
            DB::table('agent_dictations')->where($row)->update(['status' => 'done', 'updated_at' => now()]);
        } catch (Throwable $e) {
            report(AgentProviderFailure::from($e));
            DB::table('agent_dictations')->where($row)->update(['status' => 'failed', 'updated_at' => now()]);

            return $this->unrecognized();
        } finally {
            AgentAudio::forget($audio->path);
        }

        AgentSideCalls::transcribed($tenant, $user, $name, $used->model, $audio->seconds, (float) $used->price_per_minute);

        return new JsonResponse(['text' => $text]);
    }

    /**
     * Branches of one dictation key (blueprint 5.3): another file under the key is refused, a fresh row is repeated, a stale
     * pending one is taken over (charged only when it never was), a new key is charged and inserted. Returns the decoded
     * recording to recognize, or the answer. A budget refusal or a lost compare-and-set re-reads the key once more.
     *
     * @param  array<string, mixed>  $row
     */
    private function admit(array $row, string $hash, string $textKey, UploadedFile $upload, bool $again = false): JsonResponse|AgentAudio
    {
        $seen = DB::table('agent_dictations')->where($row)->first(['status', 'updated_at', 'seconds', 'audio_sha256']);

        if ($seen !== null && $seen->audio_sha256 !== null && $seen->audio_sha256 !== $hash) {
            return $this->mismatch();
        }

        // A pending row older than any recognition (decode + the whole chain) was left by a killed worker: this request takes it over.
        $stale = $seen?->status === 'pending' && now()->subSeconds(self::STALE_PENDING_SECONDS)->gt($seen->updated_at);

        if ($seen !== null && ! $stale) {
            return $this->repeated($seen->status, $textKey);
        }

        if (($seen === null || $seen->seconds === null) && ($refusal = AgentBudget::dictationRefusal()) !== null) {
            return $again ? $this->refuse('budget', $refusal) : $this->admit($row, $hash, $textKey, $upload, true);
        }

        $audio = $this->decode($upload);

        try {
            if ($seen === null) {
                DB::table('agent_dictations')->insert($row + ['status' => 'pending', 'seconds' => round($audio->seconds, 3), 'audio_sha256' => $hash, 'created_at' => now(), 'updated_at' => now()]);

                return $audio;
            }

            // Compare-and-set on the old updated_at: of two requests taking over the same row only one wins.
            $take = DB::table('agent_dictations')->where($row)->where('status', 'pending')->where('updated_at', $seen->updated_at);
            $set = ['updated_at' => now()];

            if ($seen->seconds === null) {
                $set += ['seconds' => round($audio->seconds, 3), 'audio_sha256' => $hash];
                $take->whereNull('seconds');
            }

            if ($take->update($set) > 0) {
                return $audio;
            }
        } catch (UniqueConstraintViolationException) {
            // A concurrent request owns the key and may already have finished: answer from its row.
            AgentAudio::forget($audio->path);
            $winner = DB::table('agent_dictations')->where($row)->first(['status', 'audio_sha256']);

            return $winner?->audio_sha256 !== null && $winner->audio_sha256 !== $hash ? $this->mismatch() : $this->repeated((string) $winner?->status, $textKey);
        } catch (Throwable $e) {
            AgentAudio::forget($audio->path);

            throw $e;
        }

        AgentAudio::forget($audio->path);

        return $again ? $this->stillPending() : $this->admit($row, $hash, $textKey, $upload, true);
    }

    private function decode(UploadedFile $upload): AgentAudio
    {
        $maxSeconds = (int) config('packstub-agents.dictation.max_seconds', 120);

        try {
            return AgentAudio::decode($upload->getRealPath(), $maxSeconds);
        } catch (LengthException) {
            throw ValidationException::withMessages(['audio' => __('The recording is longer than :seconds seconds.', ['seconds' => $maxSeconds])]);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['audio' => __('The recording cannot be read as sound.')]);
        }
    }

    private function mismatch(): JsonResponse
    {
        return new JsonResponse(['reason' => 'mismatch', 'message' => __('This request key was already used for another recording.')], 422);
    }

    private function repeated(string $status, string $textKey): JsonResponse
    {
        return match ($status) {
            'pending' => $this->stillPending(),
            'failed' => $this->unrecognized(),
            default => ($text = Cache::get($textKey)) === null
                ? new JsonResponse(['message' => __('The recording was already recognized. Record it again.')], 410)
                : new JsonResponse(['text' => $text]),
        };
    }

    private function stillPending(): JsonResponse
    {
        return new JsonResponse(['message' => __('The recording is still being recognized.')], 409);
    }

    private function unrecognized(): JsonResponse
    {
        return new JsonResponse(['reason' => 'unknown', 'message' => __('The recording could not be recognized. Try again.')], 502);
    }

    private function refuse(string $reason, string $message): JsonResponse
    {
        return new JsonResponse(['reason' => $reason, 'message' => $message], 403);
    }
}
