<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Http\Controllers\RecordingReviewController;
use App\Models\ClearcutJob;
use App\Services\ClearcutFiles;
use Clearcut\Video\ClearcutClient;
use Clearcut\Video\Data\BatchRequest;
use Clearcut\Video\Exceptions\ClearcutRequestException;
use Clearcut\Video\Exceptions\ClearcutUnavailableException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Psr\Log\LoggerInterface;

/**
 * EXAMPLE — published into app/Jobs/ by clearcut:install.
 *
 * Processes newly saved recordings with the settings in `clearcut.auto`, with
 * no one at the panel. Dispatch it once the recordings are saved:
 *
 *     AutoProcessRecordings::dispatch($recordingIds)->afterCommit();
 *
 * Starts go through the controller, as clearcut:process does, so the checks
 * are the panel's. Recordings are grouped by the brand each is marked with,
 * and a group larger than one batch takes is split; the service queues the
 * batches behind each other.
 *
 * A recording anyone has already started work on is left alone: what someone
 * chose in the panel wins over the defaults here. A service that cannot be
 * reached is tried again later rather than dropping the run, for
 * `retry_hours`; past that the recordings stay as saved, with a warning.
 */
class AutoProcessRecordings implements ShouldQueue
{
    use Queueable;

    /** A retry is a new dispatch of the recordings not yet started. */
    public int $tries = 1;

    /** The first run of each recording copies it to the private disk. */
    public int $timeout = 900;

    /** Unix time after which an unreachable service is given up on. */
    public int $giveUpAt;

    /** @param  list<int|string>  $recordingIds */
    public function __construct(public array $recordingIds, ?int $giveUpAt = null)
    {
        $this->giveUpAt = $giveUpAt ?? time() + max(0, (int) config('clearcut.auto.retry_hours', 24)) * 3600;

        if (filled(config('clearcut.auto.queue'))) {
            $this->onQueue(config('clearcut.auto.queue'));
        }
    }

    public function handle(RecordingReviewController $controller, ClearcutFiles $files, ClearcutClient $clearcut): void
    {
        if (! config('clearcut.auto.enabled')) {
            return;
        }

        $recordings = $this->untouched($files);
        if ($recordings->isEmpty()) {
            $this->log()->info('clearcut.auto_skipped', ['recordings' => count($this->recordingIds), 'reason' => 'none_untouched']);

            return;
        }

        $base = $this->baseSettings();
        $brands = $base['mark_type'] !== 'none' ? $this->brands($clearcut) : [];
        if ($brands === null) {
            // The brands could not be listed: the service is down, and starting
            // would fail the same way.
            $this->retryLater($recordings);

            return;
        }

        // One batch carries one set of settings, so one brand.
        $groups = $recordings->groupBy(fn (Model $r) => (string) $this->brandFor($r, $base['mark_type'], $brands));

        $pending = $groups->map(fn (Collection $group) => $group->chunk(BatchRequest::MAX_RECORDINGS))
            // A numeric slug comes back from the keys as an int.
            ->flatMap(fn (Collection $chunks, $brand) => $chunks->map(fn (Collection $chunk) => [(string) $brand, $chunk->values()]))
            ->values();

        foreach ($pending as $i => [$brand, $chunk]) {
            $settings = $this->settingsWith($base, $brand, $chunk);
            if ($settings === null) {
                continue;
            }
            if ($this->start($controller, $chunk, $settings) === 503) {
                $this->retryLater($pending->slice($i)->flatMap(fn (array $p) => $p[1]));

                return;
            }
        }
    }

    /**
     * The recordings that still exist and have no clearcut row at all —
     * neither run, nor refused, nor reviewed.
     *
     * @return Collection<int, Model>
     */
    protected function untouched(ClearcutFiles $files): Collection
    {
        $recordings = $files->model()::findMany($this->recordingIds);
        if ($recordings->isEmpty()) {
            return $recordings;
        }

        $touched = ClearcutJob::query()
            ->where('subject_type', $recordings->first()->getMorphClass())
            ->whereIn('subject_id', $recordings->map(fn (Model $r) => $r->getKey()))
            ->pluck('subject_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        return $recordings->reject(fn (Model $r) => in_array((string) $r->getKey(), $touched, true))->values();
    }

    /**
     * The settings every recording shares; the brand is chosen per recording.
     *
     * @return array<string, mixed>
     */
    protected function baseSettings(): array
    {
        $auto = (array) config('clearcut.auto', []);

        return [
            'mode' => $auto['mode'] ?? 'auto',
            'profile' => $auto['profile'] ?? 'balanced',
            'redaction_style' => $auto['redaction_style'] ?? 'blur',
            'mark_type' => $auto['mark_type'] ?? 'none',
            'mark_size' => $auto['mark_size'] ?? 'large',
            'mark_speed' => (float) ($auto['mark_speed'] ?? 1.0),
            'speedups' => self::list($auto['speedups'] ?? ''),
            // Empty is dropped below, which is "cover everything".
            'categories' => self::list($auto['categories'] ?? ''),
            'output_destination' => $auto['output_destination'] ?? 's3',
        ];
    }

    /**
     * The brand this recording is marked with: the one its `brand_attribute`
     * names, when the service has it with that mark; else `brand`, on the
     * same condition; else none.
     *
     * @param  array<string, list<string>>  $brands  slug => mark types it can draw
     */
    protected function brandFor(Model $recording, string $markType, array $brands): ?string
    {
        if ($markType === 'none') {
            return null;
        }

        $attribute = config('clearcut.auto.brand_attribute');
        $candidates = [
            filled($attribute) ? data_get($recording, (string) $attribute) : null,
            config('clearcut.auto.brand'),
        ];

        foreach ($candidates as $slug) {
            if (is_string($slug) && $slug !== '' && in_array($markType, $brands[$slug] ?? [], true)) {
                return $slug;
            }
        }

        return null;
    }

    /**
     * The panel's settings for one batch, or null when there is nothing to do.
     *
     * @param  array<string, mixed>  $base
     * @param  Collection<int, Model>  $recordings
     * @return array<string, mixed>|null
     */
    private function settingsWith(array $base, string $brand, Collection $recordings): ?array
    {
        $settings = $base + ['brand' => $brand];

        if ($settings['mark_type'] !== 'none' && $brand === '') {
            // Redaction is what protects the people in the recording; a missing
            // brand is no reason to leave their data showing.
            $this->log()->warning('clearcut.auto_no_brand', [
                'recordings' => $recordings->map(fn (Model $r) => $r->getKey())->all(),
                'mark_type' => $settings['mark_type'],
            ]);
            $settings['mark_type'] = 'none';
        }

        if ($settings['mode'] === 'none' && $settings['mark_type'] === 'none') {
            $this->log()->warning('clearcut.auto_skipped', ['recordings' => $recordings->count(), 'reason' => 'nothing_to_do']);

            return null;
        }

        return array_filter($settings, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * Each brand the service has, with the marks it can draw; null when the
     * service cannot be reached.
     *
     * @return array<string, list<string>>|null
     */
    private function brands(ClearcutClient $clearcut): ?array
    {
        try {
            $brands = [];
            foreach ($clearcut->brands() as $brand) {
                $brands[$brand->slug] = $brand->availableMarkTypes();
            }

            return $brands;
        } catch (ClearcutUnavailableException) {
            return null;
        } catch (ClearcutRequestException $e) {
            // Listed as none: each recording then runs without a mark, and says so.
            $this->log()->warning('clearcut.auto_brands_unavailable', ['status' => $e->status]);

            return [];
        }
    }

    /**
     * Start one batch (or one recording) as the panel would. The HTTP status
     * the controller answered with.
     *
     * @param  Collection<int, Model>  $recordings
     * @param  array<string, mixed>  $settings
     */
    private function start(RecordingReviewController $controller, Collection $recordings, array $settings): int
    {
        $ids = $recordings->map(fn (Model $r) => $r->getKey())->values()->all();

        try {
            /** @var JsonResponse $response */
            $response = count($ids) === 1
                ? $controller->process(Request::create('/', 'POST', $settings), (string) $ids[0])
                : $controller->startBatch(Request::create('/', 'POST', $settings + ['video_ids' => $ids, 'kind' => 'process']));
        } catch (ValidationException $e) {
            // The configuration is wrong; trying again would fail the same way.
            $this->log()->error('clearcut.auto_invalid', ['recordings' => $ids, 'fields' => array_keys($e->errors())]);

            return 422;
        }

        $status = $response->getStatusCode();
        $data = (array) $response->getData(true);

        if ($status < 400) {
            $this->log()->info('clearcut.auto_start', [
                'recordings' => $ids,
                'batch' => $data['batch_id'] ?? null,
                'job_row' => $data['id'] ?? null,
                'brand' => $settings['brand'] ?? null,
            ]);
        } elseif ($status !== 503) {
            // Left unprocessed: the recordings stay as saved, so this must show.
            $this->log()->warning('clearcut.auto_refused', ['recordings' => $ids, 'status' => $status, 'message' => $data['message'] ?? null]);
        }

        return $status;
    }

    /** @param  Collection<int, Model>  $recordings */
    private function retryLater(Collection $recordings): void
    {
        $ids = $recordings->map(fn (Model $r) => $r->getKey())->values()->all();

        if (time() >= $this->giveUpAt) {
            $this->log()->warning('clearcut.auto_gave_up', ['recordings' => $ids, 'reason' => 'service_unreachable']);

            return;
        }

        $minutes = max(1, (int) config('clearcut.auto.retry_minutes', 10));
        static::dispatch($ids, $this->giveUpAt)->delay(now()->addMinutes($minutes));
        $this->log()->warning('clearcut.auto_retry', ['recordings' => $ids, 'reason' => 'service_unreachable', 'in_minutes' => $minutes]);
    }

    /** @return list<string> */
    private static function list(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(fn ($s) => trim((string) $s), $items), fn ($s) => $s !== ''));
    }

    private function log(): LoggerInterface
    {
        return Log::channel(config('clearcut.log_channel'));
    }
}
