<?php

declare(strict_types=1);

namespace ChatGPTContext\Config;

/**
 * Immutable value object capturing a full wizard-configured run profile.
 * Saved to / loaded from <output>/.auto-profile.json so the wizard only runs once.
 */
final class AutoProfile
{
    /** @param list<string> $stages */
    public function __construct(
        public readonly array  $stages              = ['parse', 'explore', 'categorise', 'export', 'enhance'],
        public readonly string $exploreModel        = '',
        public readonly int    $exploreBatchSize    = 5,
        public readonly int    $exploreMaxChars     = 600,
        public readonly int    $exploreMaxTokens    = 2048,
        public readonly bool   $exploreFree         = false,
        public readonly string $categoriseModel     = '',
        public readonly int    $categoriseMaxTokens = 2048,
        public readonly string $enhanceModel        = '',
        public readonly int    $enhanceBatchSize    = 3,
        public readonly int    $enhanceMaxTokens    = 4096,
        public readonly bool   $autoApply           = false,
        public readonly bool   $yes                 = false,
    ) {}

    public static function load(string $path): ?self
    {
        if (!file_exists($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        try {
            $d = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return new self(
            stages:              $d['stages']               ?? ['parse', 'explore', 'categorise', 'export', 'enhance'],
            exploreModel:        $d['explore_model']        ?? '',
            exploreBatchSize:    $d['explore_batch_size']   ?? 5,
            exploreMaxChars:     $d['explore_max_chars']    ?? 600,
            exploreMaxTokens:    $d['explore_max_tokens']   ?? 2048,
            exploreFree:         $d['explore_free']         ?? false,
            categoriseModel:     $d['categorise_model']     ?? '',
            categoriseMaxTokens: $d['categorise_max_tokens'] ?? 2048,
            enhanceModel:        $d['enhance_model']        ?? '',
            enhanceBatchSize:    $d['enhance_batch_size']   ?? 3,
            enhanceMaxTokens:    $d['enhance_max_tokens']   ?? 4096,
            autoApply:           $d['auto_apply']           ?? false,
            yes:                 $d['yes']                  ?? false,
        );
    }

    public function save(string $path): void
    {
        $data = [
            'stages'               => $this->stages,
            'explore_model'        => $this->exploreModel,
            'explore_batch_size'   => $this->exploreBatchSize,
            'explore_max_chars'    => $this->exploreMaxChars,
            'explore_max_tokens'   => $this->exploreMaxTokens,
            'explore_free'         => $this->exploreFree,
            'categorise_model'     => $this->categoriseModel,
            'categorise_max_tokens' => $this->categoriseMaxTokens,
            'enhance_model'        => $this->enhanceModel,
            'enhance_batch_size'   => $this->enhanceBatchSize,
            'enhance_max_tokens'   => $this->enhanceMaxTokens,
            'auto_apply'           => $this->autoApply,
            'yes'                  => $this->yes,
        ];

        file_put_contents(
            $path,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }

    public function hasStage(string $stage): bool
    {
        return in_array($stage, $this->stages, true);
    }

    /** Named-argument array for reconstructing with overrides: new AutoProfile(...$p->toArray(), key: value) */
    public function toArray(): array
    {
        return [
            'stages'             => $this->stages,
            'exploreModel'       => $this->exploreModel,
            'exploreBatchSize'   => $this->exploreBatchSize,
            'exploreMaxChars'    => $this->exploreMaxChars,
            'exploreMaxTokens'   => $this->exploreMaxTokens,
            'exploreFree'        => $this->exploreFree,
            'categoriseModel'    => $this->categoriseModel,
            'categoriseMaxTokens' => $this->categoriseMaxTokens,
            'enhanceModel'       => $this->enhanceModel,
            'enhanceBatchSize'   => $this->enhanceBatchSize,
            'enhanceMaxTokens'   => $this->enhanceMaxTokens,
            'autoApply'          => $this->autoApply,
            'yes'                => $this->yes,
        ];
    }
}
