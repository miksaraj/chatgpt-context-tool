<?php

declare(strict_types=1);

namespace ChatGPTContext\Command;

use ChatGPTContext\Config\AutoProfile;
use ChatGPTContext\Config\StageRecommender;
use ChatGPTContext\Ollama\OllamaClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'auto',
    description: 'Wizard-configured pipeline runner: parse → explore → categorise → export → enhance',
)]
final class AutoRunCommand extends Command
{
    private const STAGES = ['parse', 'explore', 'categorise', 'export', 'enhance'];

    protected function configure(): void
    {
        $this
            ->addArgument('input', InputArgument::REQUIRED, 'Path to a conversations.json file, or a directory of *.json exports')
            ->addOption('output',       'o',  InputOption::VALUE_REQUIRED, 'Output directory', './output')
            ->addOption('host',         null, InputOption::VALUE_REQUIRED, 'Ollama host URL',  'http://localhost:11434')
            ->addOption('from',         null, InputOption::VALUE_REQUIRED, 'Start from stage: parse|explore|categorise|export|enhance')
            ->addOption('to',           null, InputOption::VALUE_REQUIRED, 'Stop after stage:  parse|explore|categorise|export|enhance')
            ->addOption('profile',      null, InputOption::VALUE_REQUIRED, 'Path to a saved run-profile JSON (skips wizard)')
            ->addOption('save-profile', null, InputOption::VALUE_NONE,     'Save wizard answers to <output>/.auto-profile.json')
            ->addOption('auto-apply',   null, InputOption::VALUE_NONE,     'Pass --apply to explore (interactive category review at that stage)')
            ->addOption('yes',          'y',  InputOption::VALUE_NONE,     'Auto-accept all interactive prompts (enhance state updates etc.)')
            ->addOption('reset',        null, InputOption::VALUE_NONE,     'Pass --reset to categorise and enhance (reprocess everything)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io        = new SymfonyStyle($input, $output);
        $inputPath = $input->getArgument('input');
        $outputDir = $input->getOption('output');
        $host      = $input->getOption('host');
        $autoApply = (bool) $input->getOption('auto-apply');
        $yes       = (bool) $input->getOption('yes');
        $reset     = (bool) $input->getOption('reset');

        $io->title('ctx Auto Runner');

        // --- Validate --from / --to ---
        $fromStage = $input->getOption('from');
        $toStage   = $input->getOption('to');

        if ($fromStage !== null && !in_array($fromStage, self::STAGES, true)) {
            $io->error("Unknown --from stage '{$fromStage}'. Valid: " . implode(', ', self::STAGES));
            return Command::FAILURE;
        }
        if ($toStage !== null && !in_array($toStage, self::STAGES, true)) {
            $io->error("Unknown --to stage '{$toStage}'. Valid: " . implode(', ', self::STAGES));
            return Command::FAILURE;
        }

        $fromIdx = $fromStage !== null ? (int) array_search($fromStage, self::STAGES, true) : 0;
        $toIdx   = $toStage   !== null ? (int) array_search($toStage,   self::STAGES, true) : count(self::STAGES) - 1;

        if ($fromIdx > $toIdx) {
            $io->error("--from '{$fromStage}' comes after --to '{$toStage}' in the pipeline.");
            return Command::FAILURE;
        }

        $activeStages = array_slice(self::STAGES, $fromIdx, $toIdx - $fromIdx + 1);

        // --- Load or create profile ---
        $defaultProfilePath = rtrim($outputDir, '/') . '/.auto-profile.json';
        $profilePath = $input->getOption('profile') ?? $defaultProfilePath;

        $profile = null;

        if (file_exists($profilePath)) {
            if ($input->getOption('profile')) {
                $profile = AutoProfile::load($profilePath);
                $io->note("Using profile: {$profilePath}");
            } else {
                if ($io->confirm('A saved run profile exists. Use it?', true)) {
                    $profile = AutoProfile::load($profilePath);
                    $io->note("Profile loaded from {$profilePath}");
                }
            }
        }

        if ($profile === null) {
            $profile = $this->runWizard($io, $host, $activeStages, $autoApply, $yes);
            if ($profile === null) {
                $io->text('Aborted.');
                return Command::SUCCESS;
            }

            if ($input->getOption('save-profile') || $io->confirm('Save this profile for future runs?', true)) {
                try {
                    if (!is_dir(dirname($profilePath))) {
                        mkdir(dirname($profilePath), 0755, true);
                    }
                    $profile->save($profilePath);
                    $io->note("Profile saved to {$profilePath}");
                } catch (\Throwable $e) {
                    $io->warning("Could not save profile: {$e->getMessage()}");
                }
            }
        }

        // CLI flags always win over profile values
        if ($autoApply || $yes) {
            $overrides = $profile->toArray();
            if ($autoApply) {
                $overrides['autoApply'] = true;
            }
            if ($yes) {
                $overrides['yes'] = true;
            }
            $profile = new AutoProfile(...$overrides);
        }

        // --- Run stages ---
        $total   = count($activeStages);
        $results = [];

        $io->newLine();
        foreach ($activeStages as $i => $stage) {
            $stepLabel = sprintf('[%d/%d] %-12s', $i + 1, $total, $stage);

            if (!$profile->hasStage($stage)) {
                $io->text("{$stepLabel} <fg=yellow>SKIPPED</> (not in profile)");
                $results[$stage] = 'skipped';
                continue;
            }

            $io->text("{$stepLabel} <fg=cyan>running…</>");

            $exitCode = $this->runStage($stage, $profile, $inputPath, $outputDir, $host, $reset, $output);

            if ($exitCode === Command::SUCCESS) {
                $io->text("{$stepLabel} <fg=green>✓ done</>");
                $results[$stage] = 'done';
            } else {
                $io->text("{$stepLabel} <fg=red>✗ failed</>");
                $results[$stage] = 'failed';

                if (!$io->confirm('Stage failed. Continue to the next stage anyway?', false)) {
                    break;
                }
            }
        }

        // --- Summary ---
        $io->newLine();
        $io->section('Run Summary');

        $rows = [];
        foreach ($results as $stage => $status) {
            $icon = match ($status) {
                'done'    => '✓',
                'failed'  => '✗',
                'skipped' => '–',
                default   => '?',
            };
            $rows[] = [$icon, $stage, $status];
        }
        $io->table(['', 'Stage', 'Status'], $rows);

        $failed = array_filter($results, fn($s) => $s === 'failed');
        if (!empty($failed)) {
            $io->warning('One or more stages failed. Re-run with --from=<stage> to retry from a specific point.');
            return Command::FAILURE;
        }

        $io->success('All stages completed.');
        return Command::SUCCESS;
    }

    // -----------------------------------------------------------------------
    // Wizard
    // -----------------------------------------------------------------------

    private function runWizard(
        SymfonyStyle $io,
        string $host,
        array $activeStages,
        bool $autoApply,
        bool $yes,
    ): ?AutoProfile {
        $io->section('Setup Wizard');

        // Screen 1: Stage selection
        $io->text('Select the stages to include in this run:');
        $selectedStages = $io->choice(
            'Stages',
            self::STAGES,
            implode(',', $activeStages),
            multiSelect: true,
        );

        if (empty($selectedStages)) {
            return null;
        }

        // Screen 2: Model selection
        $llmStages   = array_values(array_intersect(['explore', 'categorise', 'enhance'], $selectedStages));
        $stageModels = [];
        $isReasoning = [];

        if (!empty($llmStages)) {
            $ollama = new OllamaClient(host: $host);
            $models = $ollama->listModels();

            if (!empty($models)) {
                $io->section('Model Selection');

                $annotated = array_map(function (string $m) {
                    $label = StageRecommender::roleLabel($m);
                    return $label !== '' ? "{$m}  [{$label}]" : $m;
                }, $models);

                $rolePrefs = [
                    'explore'    => fn(string $m) => str_contains(strtolower($m), 'mini')
                                                  || str_contains(strtolower($m), 'selene'),
                    'categorise' => fn(string $m) => str_contains(strtolower($m), 'qwen')
                                                  || str_contains(strtolower($m), 'llama'),
                    'enhance'    => fn(string $m) => str_contains(strtolower($m), 'deepseek')
                                                  || str_contains(strtolower($m), 'r1'),
                ];

                foreach ($llmStages as $stage) {
                    $preferred     = array_values(array_filter($models, $rolePrefs[$stage] ?? fn() => false));
                    $defaultModel  = $preferred[0] ?? $models[0];

                    $chosen        = $io->choice(
                        "Model for {$stage}",
                        $annotated,
                        $defaultModel,
                    );
                    // Strip annotation to recover the bare model name
                    $stageModels[$stage] = explode('  [', $chosen)[0];
                    $isReasoning[$stage] = StageRecommender::isReasoningModel($stageModels[$stage]);
                }
            } else {
                $io->warning('No Ollama models found — LLM stages will use the default model from config.');
                foreach ($llmStages as $stage) {
                    $stageModels[$stage] = '';
                    $isReasoning[$stage] = false;
                }
            }
        }

        // Screen 3: Parameter tuning
        $io->section('Tuning Parameters');
        $io->text('Accept defaults by pressing Enter, or type a new value.');

        $exploreFree      = false;
        $exploreParams    = [];
        $categoriseParams = [];
        $enhanceParams    = [];

        if (in_array('explore', $selectedStages, true)) {
            $model = $stageModels['explore'] ?? '';
            $defs  = StageRecommender::exploreDefaults($model);

            if ($isReasoning['explore'] ?? false) {
                $io->note('Reasoning model detected for explore — conservative defaults applied.');
            }

            $exploreFree = $io->confirm('Run explore in free mode (LLM discovers taxonomy from scratch)?', false);

            $exploreParams = [
                'batch_size' => (int) ($io->ask("explore → conversations per batch", (string) $defs['batch_size']) ?? $defs['batch_size']),
                'max_chars'  => (int) ($io->ask("explore → max chars per conversation", (string) $defs['max_chars']) ?? $defs['max_chars']),
                'max_tokens' => (int) ($io->ask("explore → max output tokens", (string) $defs['max_tokens']) ?? $defs['max_tokens']),
            ];
        }

        if (in_array('categorise', $selectedStages, true)) {
            $model = $stageModels['categorise'] ?? '';
            $defs  = StageRecommender::categoriseDefaults($model);

            if ($isReasoning['categorise'] ?? false) {
                $io->note('Reasoning model detected for categorise — conservative defaults applied.');
            }

            $categoriseParams = [
                'max_tokens' => (int) ($io->ask("categorise → max output tokens", (string) $defs['max_tokens']) ?? $defs['max_tokens']),
            ];
        }

        if (in_array('enhance', $selectedStages, true)) {
            $model = $stageModels['enhance'] ?? '';
            $defs  = StageRecommender::enhanceDefaults($model);

            if ($isReasoning['enhance'] ?? false) {
                $io->note('Reasoning model detected for enhance — conservative defaults applied.');
            }

            $enhanceParams = [
                'batch_size' => (int) ($io->ask("enhance → message pairs per batch", (string) $defs['batch_size']) ?? $defs['batch_size']),
                'max_tokens' => (int) ($io->ask("enhance → max output tokens", (string) $defs['max_tokens']) ?? $defs['max_tokens']),
            ];
        }

        return new AutoProfile(
            stages:              $selectedStages,
            exploreModel:        $stageModels['explore']    ?? '',
            exploreBatchSize:    $exploreParams['batch_size'] ?? 5,
            exploreMaxChars:     $exploreParams['max_chars']  ?? 600,
            exploreMaxTokens:    $exploreParams['max_tokens'] ?? 2048,
            exploreFree:         $exploreFree,
            categoriseModel:     $stageModels['categorise'] ?? '',
            categoriseMaxTokens: $categoriseParams['max_tokens'] ?? 2048,
            enhanceModel:        $stageModels['enhance']    ?? '',
            enhanceBatchSize:    $enhanceParams['batch_size'] ?? 3,
            enhanceMaxTokens:    $enhanceParams['max_tokens'] ?? 4096,
            autoApply:           $autoApply,
            yes:                 $yes,
        );
    }

    // -----------------------------------------------------------------------
    // Stage runner
    // -----------------------------------------------------------------------

    private function runStage(
        string $stage,
        AutoProfile $profile,
        string $inputPath,
        string $outputDir,
        string $host,
        bool $reset,
        OutputInterface $output,
    ): int {
        $app = $this->getApplication();
        if ($app === null) {
            return Command::FAILURE;
        }

        $args = $this->buildArgs($stage, $profile, $inputPath, $outputDir, $host, $reset);
        if ($args === null) {
            return Command::FAILURE;
        }

        try {
            $command      = $app->find($stage);
            $commandInput = new ArrayInput($args);
            // Keep sub-commands interactive so prompts (e.g. explore --apply) work normally.
            // The --yes flag is forwarded as a CLI option to enhance directly.
            $commandInput->setInteractive(true);
            return $command->run($commandInput, $output);
        } catch (\Throwable $e) {
            return Command::FAILURE;
        }
    }

    /** @return array<string, mixed>|null */
    private function buildArgs(
        string $stage,
        AutoProfile $profile,
        string $inputPath,
        string $outputDir,
        string $host,
        bool $reset,
    ): ?array {
        return match ($stage) {
            'parse' => [
                'command'  => 'parse',
                'input'    => $inputPath,
                '--output' => $outputDir,
            ],

            'explore' => $this->filterNulls([
                'command'      => 'explore',
                'input'        => $inputPath,
                '--output'     => $outputDir,
                '--host'       => $host,
                '--model'      => $profile->exploreModel ?: null,
                '--batch-size' => (string) $profile->exploreBatchSize,
                '--max-chars'  => (string) $profile->exploreMaxChars,
                '--max-tokens' => (string) $profile->exploreMaxTokens,
                '--apply'      => $profile->autoApply ?: null,
                '--free'       => $profile->exploreFree ?: null,
            ]),

            'categorise' => $this->filterNulls([
                'command'      => 'categorise',
                'input'        => $inputPath,
                '--output'     => $outputDir,
                '--host'       => $host,
                '--model'      => $profile->categoriseModel ?: null,
                '--max-tokens' => (string) $profile->categoriseMaxTokens,
                '--reset'      => $reset ?: null,
            ]),

            'export' => [
                'command'           => 'export',
                'input'             => $inputPath,
                '--output'          => $outputDir,
                '--context-package' => true,
            ],

            'enhance' => $this->filterNulls([
                'command'      => 'enhance',
                'input'        => $inputPath,
                '--output'     => $outputDir,
                '--host'       => $host,
                '--model'      => $profile->enhanceModel ?: null,
                '--batch-size' => (string) $profile->enhanceBatchSize,
                '--max-tokens' => (string) $profile->enhanceMaxTokens,
                '--yes'        => $profile->yes ?: null,
                '--reset'      => $reset ?: null,
            ]),

            default => null,
        };
    }

    /** Remove null and false values so ArrayInput doesn't receive unset flags. */
    private function filterNulls(array $args): array
    {
        return array_filter($args, fn($v) => $v !== null && $v !== false);
    }
}
