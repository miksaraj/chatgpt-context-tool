<?php

declare(strict_types=1);

namespace ChatGPTContext\Config;

/**
 * Pure functions: given an Ollama model name, return recommended tuning params per pipeline stage.
 */
final class StageRecommender
{
    private const REASONING_PATTERNS = ['deepseek', 'r1', 'qwen', 'think'];

    public static function isReasoningModel(string $model): bool
    {
        $lower = strtolower($model);
        foreach (self::REASONING_PATTERNS as $p) {
            if (str_contains($lower, $p)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{batch_size: int, max_chars: int, max_tokens: int} */
    public static function exploreDefaults(string $model): array
    {
        return self::isReasoningModel($model)
            ? ['batch_size' => 3, 'max_chars' => 600, 'max_tokens' => 4096]
            : ['batch_size' => 5, 'max_chars' => 600, 'max_tokens' => 2048];
    }

    /** @return array{max_tokens: int} */
    public static function categoriseDefaults(string $model): array
    {
        return self::isReasoningModel($model)
            ? ['max_tokens' => 4096]
            : ['max_tokens' => 2048];
    }

    /** @return array{batch_size: int, max_tokens: int} */
    public static function enhanceDefaults(string $model): array
    {
        return self::isReasoningModel($model)
            ? ['batch_size' => 2, 'max_tokens' => 8192]
            : ['batch_size' => 3, 'max_tokens' => 4096];
    }

    public static function roleLabel(string $model): string
    {
        $lower = strtolower($model);
        if (str_contains($lower, 'deepseek') || str_contains($lower, 'r1')) {
            return 'best reasoning, slowest';
        }
        if (str_contains($lower, 'qwen')) {
            return 'good balance of speed/quality';
        }
        if (str_contains($lower, 'selene') || str_contains($lower, 'mini')) {
            return 'fastest, lighter quality';
        }
        return '';
    }
}
