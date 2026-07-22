<?php

declare(strict_types=1);

namespace ChatGPTContext\Config;

/**
 * Mutating operations on categories.json and related artefacts.
 *
 * CategoryLoader handles the JSON read/write primitives; this class handles
 * higher-level operations that touch multiple files atomically.
 */
final class CategoryManager
{
    /**
     * Rename a slug in categories.json, .ctx-state.json, and output files.
     *
     * @return array{categories_updated: bool, state_entries: int, files_renamed: list<string>}
     * @throws \RuntimeException on validation failure, slug conflicts, or write errors.
     */
    public static function rename(
        string $categoriesPath,
        string $statePath,
        string $outputDir,
        string $oldSlug,
        string $newSlug,
    ): array {
        if (!CategoryLoader::isValidSlug($newSlug)) {
            throw new \RuntimeException(
                "Invalid new slug '{$newSlug}' — slugs must be lowercase kebab-case (letters, digits, hyphens only)."
            );
        }

        $categories = CategoryLoader::load($categoriesPath);
        $existingSlugs = array_column($categories, 'slug');

        if (!in_array($oldSlug, $existingSlugs, true)) {
            throw new \RuntimeException("Category '{$oldSlug}' not found in {$categoriesPath}.");
        }
        if (in_array($newSlug, $existingSlugs, true)) {
            throw new \RuntimeException("Category '{$newSlug}' already exists — choose a different slug.");
        }

        // 1. Update categories.json
        foreach ($categories as &$cat) {
            if ($cat['slug'] === $oldSlug) {
                $cat['slug'] = $newSlug;
                break;
            }
        }
        unset($cat);

        $json = json_encode($categories, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($categoriesPath, $json) === false) {
            throw new \RuntimeException("Failed to write {$categoriesPath}");
        }

        // 2. Update .ctx-state.json (every conversation's categories array)
        $stateEntries = 0;
        if (file_exists($statePath)) {
            $raw = file_get_contents($statePath);
            if ($raw !== false) {
                $state = json_decode($raw, true) ?? [];
                foreach ($state['categorised'] ?? [] as &$entry) {
                    if (isset($entry['categories']) && in_array($oldSlug, $entry['categories'], true)) {
                        $entry['categories'] = array_map(
                            fn($s) => $s === $oldSlug ? $newSlug : $s,
                            $entry['categories'],
                        );
                        $stateEntries++;
                    }
                }
                unset($entry);
                file_put_contents(
                    $statePath,
                    json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                );
            }
        }

        // 3. Rename output files
        $renamedFiles = [];
        $dir = rtrim($outputDir, '/');

        foreach ([
            "{$dir}/{$oldSlug}.json"                => "{$dir}/{$newSlug}.json",
            "{$dir}/{$oldSlug}.md"                  => "{$dir}/{$newSlug}.md",
            "{$dir}/context-{$oldSlug}.md"          => "{$dir}/context-{$newSlug}.md",
            "{$dir}/enhanced-context-{$oldSlug}.md" => "{$dir}/enhanced-context-{$newSlug}.md",
        ] as $from => $to) {
            if (file_exists($from) && rename($from, $to)) {
                $renamedFiles[] = basename($from) . ' → ' . basename($to);
            }
        }

        return [
            'categories_updated' => true,
            'state_entries'      => $stateEntries,
            'files_renamed'      => $renamedFiles,
        ];
    }

    /**
     * Update a single field on a category entry (name, description, or keywords).
     *
     * @throws \RuntimeException if slug not found or write fails.
     */
    public static function updateField(string $categoriesPath, string $slug, string $field, mixed $value): void
    {
        $categories = CategoryLoader::load($categoriesPath);
        $found = false;

        foreach ($categories as &$cat) {
            if ($cat['slug'] === $slug) {
                $cat[$field] = $value;
                $found = true;
                break;
            }
        }
        unset($cat);

        if (!$found) {
            throw new \RuntimeException("Category '{$slug}' not found in {$categoriesPath}.");
        }

        $json = json_encode($categories, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($categoriesPath, $json) === false) {
            throw new \RuntimeException("Failed to write {$categoriesPath}");
        }
    }

    /**
     * Remove a category from categories.json.
     *
     * @throws \RuntimeException if slug not found or write fails.
     */
    public static function remove(string $categoriesPath, string $slug): void
    {
        $categories = CategoryLoader::load($categoriesPath);
        $filtered   = array_values(array_filter($categories, fn($c) => $c['slug'] !== $slug));

        if (count($filtered) === count($categories)) {
            throw new \RuntimeException("Category '{$slug}' not found in {$categoriesPath}.");
        }

        $json = json_encode($filtered, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($categoriesPath, $json) === false) {
            throw new \RuntimeException("Failed to write {$categoriesPath}");
        }
    }
}
