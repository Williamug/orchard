<?php

declare(strict_types=1);

namespace Orchard\Service;

use Laravel\Prompts\ConfirmPrompt;
use Laravel\Prompts\MultiSearchPrompt;
use Laravel\Prompts\MultiSelectPrompt;
use Laravel\Prompts\Prompt;
use Orchard\DTO\Project;
use Orchard\Exception\PromptCancelledException;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

/**
 * Prompts controlled with the keyboard, for terminals that support them.
 */
class TerminalPrompter implements Prompter
{
    private const VISIBLE_PROJECTS = 10;

    public function __construct()
    {
        // The default is to exit at once, which would skip the summary
        Prompt::cancelUsing(static fn () => throw new PromptCancelledException());
    }

    public static function isSupported(OutputInterface $output): bool
    {
        return PHP_OS_FAMILY !== 'Windows'
            && $output instanceof ConsoleOutputInterface
            && $output->isDecorated()
            && stream_isatty(STDIN)
            && Terminal::hasSttyAvailable();
    }

    public function selectProjects(array $projects, string $action = 'update'): array
    {
        // Prompts renumbers numeric keys when selecting everything
        $labels = [];
        foreach ($projects as $index => $project) {
            $labels['p' . $index] = $this->describe($project);
        }

        $prompt = new MultiSearchPrompt(
            label: sprintf('Which projects do you want to %s?', $action),
            options: static fn (string $search) => array_filter(
                $labels,
                static fn (string $label) => $search === '' || mb_stripos($label, $search) !== false,
            ),
            placeholder: 'Type to search',
            scroll: self::VISIBLE_PROJECTS,
            hint: 'Use ↑ ↓ to move, space to select, Ctrl+A to select all listed, enter to continue.',
        );

        try {
            $selected = $prompt->prompt();
        } catch (PromptCancelledException) {
            return [];
        }

        return array_values(array_filter(
            $projects,
            static fn (int $index) => in_array('p' . $index, $selected, true),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    public function selectPackageManagers(int $npmProjects, int $projects): array
    {
        $prompt = new MultiSelectPrompt(
            label: 'What do you want to update?',
            options: [
                'composer' => 'Composer packages',
                'npm'      => sprintf('npm packages (in %d of the %d selected projects)', $npmProjects, $projects),
            ],
            default: ['composer', 'npm'],
            required: 'Choose at least one.',
            hint: 'Use space to change a choice, enter to continue.',
        );

        try {
            return array_values($prompt->prompt());
        } catch (PromptCancelledException) {
            return [];
        }
    }

    public function confirm(string $question, bool $default): bool
    {
        try {
            return (new ConfirmPrompt($question, $default))->prompt();
        } catch (PromptCancelledException) {
            return false;
        }
    }

    private function describe(Project $project): string
    {
        $state = match (true) {
            !$project->isGitRepo  => ' [no git]',
            !$project->isGitClean => ' [dirty]',
            default               => '',
        };

        return sprintf('%s%s (%s)', $project->name, $state, $project->path);
    }
}
