<?php

declare(strict_types=1);

return [
    /*
     | Where the clearcut-video service listens.
     |
     | An internal address — a WireGuard peer, a private network host, or a
     | container name. The service must NOT be published to the internet: it
     | holds storage credentials and processes recordings full of personal
     | data, and the only thing in front of it is the shared token below.
     */
    'url' => env('CLEARCUT_URL', 'http://127.0.0.1:8000'),

    /*
     | The shared secret the service expects as a bearer token.
     |
     | Required even on a private network: it is nearly free, and it closes the
     | case where the service ends up reachable and takes orders from anyone.
     */
    'token' => env('CLEARCUT_TOKEN', ''),

    /*
     | Seconds to wait on a single HTTP call.
     |
     | This is NOT how long processing may take — every job route returns
     | immediately and is polled. Thirty seconds is generous for a call that
     | should answer in milliseconds.
     */
    'timeout' => (int) env('CLEARCUT_TIMEOUT', 30),

    /*
     | Transport retries per call.
     |
     | Covers a restarting service and transient network faults. Only the
     | transport is retried: a rejected request is a decision, not a blip, and
     | repeating it would fail the same way.
     */
    'retries' => (int) env('CLEARCUT_RETRIES', 2),

    /*
     | How often a polling job asks for a status update, in seconds.
     |
     | Detection alone runs at roughly 1.5x the recording's duration, so there
     | is nothing to gain from polling faster than this.
     */
    'poll_interval' => (int) env('CLEARCUT_POLL_INTERVAL', 10),

    /*
     | How long a job may run before the caller gives up on it, in seconds.
     |
     | A ceiling, not an expectation. Detection and encoding together run at a
     | few times the recording's length, so an hour covers a long recording
     | with room to spare — and a job still running after that has stopped
     | making progress.
     */
    'max_job_seconds' => (int) env('CLEARCUT_MAX_JOB_SECONDS', 3600),

    /*
     | The largest chunk of an upload this application relays, as 32MB, 4GB or
     | bytes.
     |
     | The body limit of THIS application's web server and PHP, not the
     | service's: the browser sends each chunk here first. The chunk actually
     | used is the smaller of this and what the service accepts. nginx allows
     | 1MB unless client_max_body_size is raised; PHP's post_max_size does not
     | apply, since a chunk is a raw PUT body, not a form.
     */
    'upload_chunk_limit' => env('CLEARCUT_UPLOAD_CHUNK_LIMIT', '8MB'),

    /*
     | Off refuses every new run; running ones and their results are untouched.
     */
    'enabled' => (bool) env('CLEARCUT_ENABLED', true),

    /*
     | Seconds between polls of WatchClearcutJob, the queued job that follows
     | a run with the page closed. At least 5.
     */
    'watch_interval' => (int) env('CLEARCUT_WATCH_INTERVAL', 30),

    /*
     | Log channel for the examples' lines; null is the default channel.
     */
    'log_channel' => env('CLEARCUT_LOG_CHANNEL'),

    /*
     | The application's recordings.
     |
     | model: the Eloquent model whose primary key the routes take as
     |        {recording} and `video_ids`.
     | disk:  where the recordings are, for playback.
     | path:  the attribute holding a recording's path on that disk.
     | source_key: the attribute the service reads from, when it is not
     |        `path` (an S3 key, say). Unused with replace_original on.
     */
    'recordings' => [
        'model' => 'App\\Models\\Recording',
        'disk' => env('CLEARCUT_RECORDINGS_DISK', 'public'),
        'path' => 'path',
        'source_key' => null,
    ],

    /*
     | Put the finished video in place of the recording.
     |
     | Off: the output stays where the service wrote it (`output_key`), and the
     | recording is untouched.
     |
     | On: before its first run `name.mp4` is copied to `name_org.mp4` on the
     | private disk, and the service reads only that copy. A finished encode is
     | checked against its audit and moved beside the recording as
     | `name_r.mp4` / `name_w.mp4` / `name_rw.mp4` (redacted, watermarked,
     | both); `path` points at it and the public original is deleted. Later
     | runs start from `_org` again, so nothing is processed twice.
     |
     | Needs local disks, the service on filesystem storage with
     | CLEARCUT_STORAGE_ROOT at the private disk's root, and a nullable string
     | column for `original_path` on the recordings table.
     |
     | delete_originals: ClearcutFiles::deleteOriginals() deletes the `_org`
     | copies, which the application calls when a recording is final (an order
     | closed, say). After that a recording can no longer be processed.
     */
    'replace_original' => [
        'enabled' => (bool) env('CLEARCUT_REPLACE_ORIGINAL', false),
        'private_disk' => env('CLEARCUT_PRIVATE_DISK', 'local'),
        'original_path' => 'original_path',
        // Attribute updated with the new file size; null leaves it alone.
        'size' => null,
        'delete_originals' => (bool) env('CLEARCUT_DELETE_ORIGINALS', false),
    ],

    /*
     | Days the service keeps a finished analysis for its review (7). Past them
     | it has deleted the regions, and a row still saying "awaiting review"
     | would offer a review that can only fail: such rows are closed with a
     | message to start again. Not longer than the service's own.
     */
    'review_days' => (int) env('CLEARCUT_REVIEW_DAYS', 7),

    /*
     | Processing new recordings with no one at the panel.
     |
     | The application dispatches AutoProcessRecordings once a recording is
     | saved; with `enabled` off that job does nothing, so the dispatch can
     | stay in the code on every install. A recording anyone has already
     | started work on is left alone.
     |
     | The settings are the panel's, under the same names:
     |   mode             none | fixed | auto | ai (ai adds the model to OCR)
     |   redaction_style  blur | solid | pixelate
     |   mark_type        none | logo | text
     |   profile          fast | balanced | thorough
     | `speedups` is a comma-separated list (see JobRequest::SPEEDUPS).
     | `categories` too (JobRequest::CATEGORIES): what detection covers.
     | Empty: everything it finds.
     |
     | The brand of the mark, per recording: `brand_attribute` names where the
     | recording keeps its brand's slug — an attribute or a dotted relation
     | path such as `order.customer.brand`; `brand` is used when that is empty
     | or names a brand the service lacks or that cannot draw `mark_type`.
     | With neither, the run redacts only and a warning is logged.
     |
     | `queue` sends the job to a queue of its own: its first run copies each
     | recording, which can keep a worker busy for a while. Empty: the default.
     |
     | `output_destination` must be `s3` (the service's storage) for
     | replace_original to put the result in place; `local` leaves it on the
     | service.
     |
     | A service that cannot be reached is tried again every `retry_minutes`
     | for `retry_hours`, then given up on with a warning; the recordings stay
     | as they were saved.
     */
    'auto' => [
        'enabled' => (bool) env('CLEARCUT_AUTO', false),
        'mode' => env('CLEARCUT_AUTO_MODE', 'auto'),
        'profile' => env('CLEARCUT_AUTO_PROFILE', 'balanced'),
        'redaction_style' => env('CLEARCUT_AUTO_STYLE', 'blur'),
        'mark_type' => env('CLEARCUT_AUTO_MARK', 'none'),
        'brand_attribute' => env('CLEARCUT_AUTO_BRAND_ATTRIBUTE'),
        'brand' => env('CLEARCUT_AUTO_BRAND'),
        'mark_size' => env('CLEARCUT_AUTO_MARK_SIZE', 'large'),
        'mark_speed' => (float) env('CLEARCUT_AUTO_MARK_SPEED', 1.0),
        'speedups' => env('CLEARCUT_AUTO_SPEEDUPS', ''),
        'categories' => env('CLEARCUT_AUTO_CATEGORIES', ''),
        'output_destination' => env('CLEARCUT_AUTO_OUTPUT', 's3'),
        'retry_minutes' => (int) env('CLEARCUT_AUTO_RETRY_MINUTES', 10),
        'retry_hours' => (int) env('CLEARCUT_AUTO_RETRY_HOURS', 24),
        'queue' => env('CLEARCUT_AUTO_QUEUE'),
    ],
];
