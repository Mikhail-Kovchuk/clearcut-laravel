<?php

declare(strict_types=1);

namespace Clearcut\Video\Data;

/**
 * One detected region and its verdict.
 *
 * Coordinates are in the OUTPUT frame's pixels, which is not always the
 * source's — the service may downscale before drawing. `AnalysisProposal::$frame`
 * carries the geometry these are measured against, and a UI that scales boxes
 * against the source size instead will misplace every one of them.
 */
final class ProposedRegion
{
    public const UNDECIDED = 'undecided';

    public const KEPT = 'kept';

    public const DROPPED = 'dropped';

    /**
     * @param  string  $source  which layer proposed it: fixed | ocr | ai | manual
     * @param  string  $reason  what it matched: a pattern name, a label, or an AI verdict
     * @param  float|null  $t0  seconds; null on both bounds means the whole recording
     * @param  array{x: int, y: int, w: int, h: int, t0: float|null, t1: float|null}|null  $original
     *                                                                                             the box as detected, once a reviewer has changed it
     * @param  list<array{x: int, y: int, w: int, h: int, t0: float, t1: float}>  $segments
     *                                                                                             where a field that scrolled was over each stretch of
     *                                                                                             time; x/y/w/h are then only their outline
     * @param  string|null  $category  what it belongs to (JobRequest::CATEGORIES); null when no category names it
     * @param  bool  $setAside  found in a category the analysis was not asked to cover: proposed dropped,
     *                          and covered only if a reviewer keeps it
     */
    public function __construct(
        public readonly string $name,
        public readonly int $x,
        public readonly int $y,
        public readonly int $w,
        public readonly int $h,
        public readonly string $decision = self::UNDECIDED,
        public readonly string $source = 'ocr',
        public readonly string $reason = '',
        public readonly ?float $t0 = null,
        public readonly ?float $t1 = null,
        public readonly ?array $original = null,
        public readonly array $segments = [],
        public readonly ?string $category = null,
        public readonly bool $setAside = false,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: (string) ($data['name'] ?? ''),
            x: (int) ($data['x'] ?? 0),
            y: (int) ($data['y'] ?? 0),
            w: (int) ($data['w'] ?? 0),
            h: (int) ($data['h'] ?? 0),
            decision: (string) ($data['decision'] ?? self::UNDECIDED),
            source: (string) ($data['source'] ?? 'ocr'),
            reason: (string) ($data['reason'] ?? ''),
            t0: isset($data['t0']) ? (float) $data['t0'] : null,
            t1: isset($data['t1']) ? (float) $data['t1'] : null,
            original: is_array($data['original'] ?? null) ? $data['original'] : null,
            segments: array_values(array_map(
                static fn (array $s): array => [
                    'x' => (int) $s['x'], 'y' => (int) $s['y'],
                    'w' => (int) $s['w'], 'h' => (int) $s['h'],
                    't0' => (float) $s['t0'], 't1' => (float) $s['t1'],
                ],
                array_filter($data['segments'] ?? [], 'is_array'),
            )),
            category: isset($data['category']) ? (string) $data['category'] : null,
            setAside: (bool) ($data['set_aside'] ?? false),
        );
    }

    /**
     * Whether a reviewer reshaped or retimed a box detection proposed.
     */
    public function edited(): bool
    {
        return $this->original !== null;
    }

    /**
     * Whether a reviewer drew this box rather than detection finding it.
     */
    public function drawnByReviewer(): bool
    {
        return $this->source === 'manual';
    }

    /**
     * Whether the field moved — scrolled with its page — while it was covered.
     *
     * Such a region is drawn as its segments. Its x/y/w/h span every position
     * the field took, so a screen drawing that outline shows a box far larger
     * than anything that is covered.
     */
    public function moves(): bool
    {
        return $this->segments !== [];
    }

    public function undecided(): bool
    {
        return $this->decision === self::UNDECIDED;
    }

    public function kept(): bool
    {
        return $this->decision === self::KEPT;
    }

    /**
     * Whether this region is on screen for the whole recording.
     *
     * Fixed regions — a status-bar clock — always are, and the service omits
     * their time bounds so the filter graph can skip a per-frame check.
     */
    public function alwaysVisible(): bool
    {
        return $this->t0 === null && $this->t1 === null;
    }
}
