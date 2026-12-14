<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Project;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;

/**
 * Typed answers, for Windows and piped input.
 */
class TextPrompter implements Prompter
{
    public function __construct(
        private readonly InputInterface $input,
        private readonly OutputInterface $output,
        private readonly QuestionHelper $helper = new QuestionHelper(),
        private readonly ProjectSelector $selector = new ProjectSelector(),
    ) {}

    public function selectProjects(array $projects): array
    {
        $question = new ChoiceQuestion(
            'Select projects to update (names or numbers, separated by commas):',
            array_map(
                static fn (Project $p) => OutputFormatter::escape($p->name)
                    . ' <comment>(' . OutputFormatter::escape($p->path) . ')</comment>',
                $projects,
            ),
        );
        $question->setMultiselect(true);
        $question->setAutocompleterValues(array_unique(array_column($projects, 'name')));
        $question->setValidator(fn (?string $answer) => $this->selector->select($projects, (string) $answer));

        return $this->helper->ask($this->input, $this->output, $question);
    }

    public function confirm(string $question, bool $default): bool
    {
        // Without a default, Symfony reports the end of piped input instead of
        // answering with the default, which could start an update unasked
        $prompt = new Question(sprintf('%s [%s] ', $question, $default ? 'Y/n' : 'y/N'));
        $prompt->setNormalizer(static fn (?string $answer) => match (strtolower(trim((string) $answer))) {
            ''         => $default,
            'y', 'yes' => true,
            default    => false,
        });

        try {
            return $this->helper->ask($this->input, $this->output, $prompt);
        } catch (MissingInputException) {
            $this->output->writeln('');

            return false;
        }
    }
}
