<?php

declare(strict_types=1);

namespace ChatGPTContext\Command;

use ChatGPTContext\Config\CategoryLoader;
use ChatGPTContext\Config\CategoryManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'category', description: 'Manage categories: list, rename, describe, edit, add, remove')]
final class CategoryCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('subcommand', InputArgument::REQUIRED, 'Action: list|rename|describe|edit|add|remove')
            ->addArgument('slug',  InputArgument::OPTIONAL, 'Category slug (or old slug for rename)')
            ->addArgument('value', InputArgument::OPTIONAL, 'New value: new slug for rename, description text for describe')
            ->addOption('output',     'o',  InputOption::VALUE_REQUIRED, 'Output directory (for rename file updates)', './output')
            ->addOption('categories', null, InputOption::VALUE_REQUIRED, 'Override path to categories.json')
            ->setHelp(<<<'HELP'
            Subcommands:

              list                          Show all categories
              rename <old-slug> <new-slug>  Rename slug in categories.json, state, and output files
              describe <slug> "<text>"      Replace a category's description
              edit <slug>                   Interactively edit name, description, and keywords
              add [<slug> [<name>]]         Add a new category (prompts for missing fields)
              remove <slug>                 Remove a category (warns if conversations use it)
            HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io        = new SymfonyStyle($input, $output);
        $config    = require __DIR__ . '/../../config/config.php';
        $catPath   = $input->getOption('categories') ?? $config['categories_file'];
        $outputDir = $input->getOption('output');
        $statePath = rtrim($outputDir, '/') . '/.ctx-state.json';

        return match ($input->getArgument('subcommand')) {
            'list'     => $this->runList($io, $catPath),
            'rename'   => $this->runRename($io, $catPath, $statePath, $outputDir, $input),
            'describe' => $this->runDescribe($io, $catPath, $input),
            'edit'     => $this->runEdit($io, $catPath, $input),
            'add'      => $this->runAdd($io, $catPath, $input),
            'remove'   => $this->runRemove($io, $catPath, $statePath, $input),
            default    => $this->unknownSub($io, $input->getArgument('subcommand')),
        };
    }

    // -----------------------------------------------------------------------

    private function runList(SymfonyStyle $io, string $catPath): int
    {
        if (!CategoryLoader::exists($catPath)) {
            $io->warning('No categories.json found. Run `./bin/ctx explore --free --apply` to create one.');
            return Command::SUCCESS;
        }

        $categories = CategoryLoader::load($catPath);

        if (empty($categories)) {
            $io->text('categories.json is empty.');
            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($categories as $cat) {
            $rows[] = [
                $cat['slug'],
                $cat['name'],
                $cat['description'] !== '' ? mb_strimwidth($cat['description'], 0, 60, '…') : '—',
                !empty($cat['keywords']) ? mb_strimwidth(implode(', ', $cat['keywords']), 0, 40, '…') : '—',
            ];
        }

        $io->table(['Slug', 'Name', 'Description', 'Keywords'], $rows);
        $io->text(sprintf('%d %s', count($categories), count($categories) === 1 ? 'category' : 'categories'));

        return Command::SUCCESS;
    }

    private function runRename(
        SymfonyStyle $io,
        string $catPath,
        string $statePath,
        string $outputDir,
        InputInterface $input,
    ): int {
        $oldSlug = $input->getArgument('slug');
        $newSlug = $input->getArgument('value');

        if ($oldSlug === null || $newSlug === null) {
            $io->error('Usage: category rename <old-slug> <new-slug>');
            return Command::FAILURE;
        }

        if (!CategoryLoader::exists($catPath)) {
            $io->error('No categories.json found.');
            return Command::FAILURE;
        }

        if (!$io->confirm("Rename '{$oldSlug}' → '{$newSlug}'? This updates categories.json, state, and any output files.", false)) {
            $io->text('Aborted.');
            return Command::SUCCESS;
        }

        try {
            $result = CategoryManager::rename($catPath, $statePath, $outputDir, $oldSlug, $newSlug);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->success("Renamed '{$oldSlug}' → '{$newSlug}'");
        $io->definitionList(
            ['State entries updated' => (string) $result['state_entries']],
            ['Output files renamed'  => !empty($result['files_renamed'])
                ? implode(', ', $result['files_renamed'])
                : 'none'],
        );

        return Command::SUCCESS;
    }

    private function runDescribe(SymfonyStyle $io, string $catPath, InputInterface $input): int
    {
        $slug = $input->getArgument('slug');

        if ($slug === null) {
            $io->error('Usage: category describe <slug> "<new description>"');
            return Command::FAILURE;
        }

        if (!CategoryLoader::exists($catPath)) {
            $io->error('No categories.json found.');
            return Command::FAILURE;
        }

        $desc = $input->getArgument('value') ?? $io->ask("New description for '{$slug}'");

        if ($desc === null || trim($desc) === '') {
            $io->text('Aborted — empty description not saved.');
            return Command::SUCCESS;
        }

        try {
            CategoryManager::updateField($catPath, $slug, 'description', trim($desc));
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->success("Description updated for '{$slug}'.");
        return Command::SUCCESS;
    }

    private function runEdit(SymfonyStyle $io, string $catPath, InputInterface $input): int
    {
        $slug = $input->getArgument('slug');

        if ($slug === null) {
            $io->error('Usage: category edit <slug>');
            return Command::FAILURE;
        }

        if (!CategoryLoader::exists($catPath)) {
            $io->error('No categories.json found.');
            return Command::FAILURE;
        }

        $categories = CategoryLoader::load($catPath);
        $cat = null;
        foreach ($categories as $c) {
            if ($c['slug'] === $slug) {
                $cat = $c;
                break;
            }
        }

        if ($cat === null) {
            $io->error("Category '{$slug}' not found.");
            return Command::FAILURE;
        }

        $io->section("Editing: {$slug}");
        $io->definitionList(
            ['slug'        => $cat['slug']],
            ['name'        => $cat['name']],
            ['description' => $cat['description'] ?: '(empty)'],
            ['keywords'    => !empty($cat['keywords']) ? implode(', ', $cat['keywords']) : '(none)'],
        );

        $menuChoices = ['1 — Edit name', '2 — Edit description', '3 — Edit keywords', 's — Save and exit', 'q — Discard and exit'];
        $changed = false;

        while (true) {
            $choice = $io->choice('Action', $menuChoices, 's — Save and exit');
            $key = $choice[0];

            if ($key === 'q') {
                $io->text('Discarded — no changes saved.');
                return Command::SUCCESS;
            }

            if ($key === 's') {
                break;
            }

            if ($key === '1') {
                $name = $io->ask('New name', $cat['name']);
                if ($name !== null && trim($name) !== '') {
                    $cat['name'] = trim($name);
                    $changed = true;
                }
            } elseif ($key === '2') {
                $desc = $io->ask('New description', $cat['description']);
                if ($desc !== null) {
                    $cat['description'] = trim($desc);
                    $changed = true;
                }
            } elseif ($key === '3') {
                $kw = $io->ask('Keywords (comma-separated)', implode(', ', $cat['keywords'] ?? []));
                if ($kw !== null) {
                    $cat['keywords'] = array_values(array_filter(array_map('trim', explode(',', $kw))));
                    $changed = true;
                }
            }
        }

        if (!$changed) {
            $io->text('No changes made.');
            return Command::SUCCESS;
        }

        try {
            CategoryManager::updateField($catPath, $slug, 'name', $cat['name']);
            CategoryManager::updateField($catPath, $slug, 'description', $cat['description']);
            CategoryManager::updateField($catPath, $slug, 'keywords', $cat['keywords']);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->success("Category '{$slug}' updated.");
        return Command::SUCCESS;
    }

    private function runAdd(SymfonyStyle $io, string $catPath, InputInterface $input): int
    {
        $slug = $input->getArgument('slug');
        $name = $input->getArgument('value');

        if ($slug === null) {
            $slug = trim((string) $io->ask('Slug (lowercase kebab-case)'));
            if ($slug === '') {
                $io->text('Aborted.');
                return Command::SUCCESS;
            }
        }

        if (!CategoryLoader::isValidSlug($slug)) {
            $io->error("Invalid slug '{$slug}' — slugs must be lowercase kebab-case (letters, digits, hyphens only).");
            return Command::FAILURE;
        }

        if (CategoryLoader::exists($catPath)) {
            $existing = array_column(CategoryLoader::load($catPath), 'slug');
            if (in_array($slug, $existing, true)) {
                $io->error("Category '{$slug}' already exists. Use `category edit {$slug}` to modify it.");
                return Command::FAILURE;
            }
        }

        if ($name === null) {
            $name = trim((string) $io->ask('Name'));
            if ($name === '') {
                $io->text('Aborted.');
                return Command::SUCCESS;
            }
        }

        $desc  = trim((string) $io->ask('Description (optional, press enter to skip)', ''));
        $kwRaw = trim((string) $io->ask('Keywords, comma-separated (optional)', ''));
        $keywords = $kwRaw !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $kwRaw))))
            : [];

        try {
            CategoryLoader::save($catPath, [[
                'slug'        => $slug,
                'name'        => $name,
                'description' => $desc,
                'keywords'    => $keywords,
            ]]);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->success("Category '{$slug}' added.");
        return Command::SUCCESS;
    }

    private function runRemove(
        SymfonyStyle $io,
        string $catPath,
        string $statePath,
        InputInterface $input,
    ): int {
        $slug = $input->getArgument('slug');

        if ($slug === null) {
            $io->error('Usage: category remove <slug>');
            return Command::FAILURE;
        }

        if (!CategoryLoader::exists($catPath)) {
            $io->error('No categories.json found.');
            return Command::FAILURE;
        }

        // Warn if any categorised conversations still reference this slug
        $usageCount = 0;
        if (file_exists($statePath)) {
            $raw = file_get_contents($statePath);
            if ($raw !== false) {
                $state = json_decode($raw, true) ?? [];
                foreach ($state['categorised'] ?? [] as $entry) {
                    if (in_array($slug, $entry['categories'] ?? [], true)) {
                        $usageCount++;
                    }
                }
            }
        }

        if ($usageCount > 0) {
            $io->warning(
                "{$usageCount} conversation(s) in state are categorised under '{$slug}'. " .
                'Removing the category does not remove those state entries — they will still reference the old slug.'
            );
        }

        if (!$io->confirm("Remove category '{$slug}' from categories.json?", false)) {
            $io->text('Aborted.');
            return Command::SUCCESS;
        }

        try {
            CategoryManager::remove($catPath, $slug);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->success("Category '{$slug}' removed.");
        return Command::SUCCESS;
    }

    private function unknownSub(SymfonyStyle $io, string $sub): int
    {
        $io->error("Unknown subcommand '{$sub}'. Available: list, rename, describe, edit, add, remove");
        return Command::FAILURE;
    }
}
