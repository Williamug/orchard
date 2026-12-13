<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;
use Orchard\Service\Reporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

class ReporterTest extends TestCase
{
    public function testHumanUpdateShowsErrorAndBranch(): void
    {
        $text = $this->renderHuman(UpdateResult::failed(
            $this->project(),
            'Composer exited with code 2',
            1.5,
            errorOutput: "Problem 1\n  - requires <foo>",
            branch: 'chore/update',
        ));

        self::assertStringContainsString('Composer exited with code 2', $text);
        self::assertStringContainsString('on branch chore/update', $text);
        self::assertStringContainsString('requires <foo>', $text);
    }

    public function testHumanUpdateFallsBackToStandardOutput(): void
    {
        $text = $this->renderHuman(UpdateResult::failed($this->project(), 'Failed', output: 'printed on stdout'));

        self::assertStringContainsString('printed on stdout', $text);
    }

    public function testHumanUpdateTruncatesLongErrors(): void
    {
        $lines = array_map(static fn (int $n) => "line-$n.", range(1, 25));
        $text  = $this->renderHuman(UpdateResult::failed($this->project(), 'Failed', errorOutput: implode("\n", $lines)));

        self::assertStringContainsString('5 earlier line(s) hidden', $text);
        self::assertStringNotContainsString('line-5.', $text);
        self::assertStringContainsString('line-6.', $text);
        self::assertStringContainsString('line-25.', $text);
    }

    public function testSummaryFormatsFractionalTotalTime(): void
    {
        $text = $this->renderHuman(UpdateResult::success($this->project(), 1.0, ''), 125.7);

        self::assertStringContainsString('Total time: 2m 5s', $text);
    }

    public function testScanSeparatesGitStateFromPath(): void
    {
        $output = new BufferedOutput();
        (new Reporter())->renderScanHuman($output, [new Project('app', '/tmp/app', null, null, true, false)]);

        self::assertStringContainsString('• app [dirty] /tmp/app', $output->fetch());
    }

    public function testJsonUpdateIncludesErrorAndBranch(): void
    {
        $output = new BufferedOutput();
        (new Reporter())->renderUpdateJson($output, [
            UpdateResult::failed($this->project(), 'Failed', errorOutput: "bad byte \xff", branch: 'chore/update'),
            UpdateResult::success($this->project(), 1.0, 'ignored'),
        ], 1.0);

        $projects = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR)['projects'];

        self::assertStringContainsString('bad byte', $projects[0]['error']);
        self::assertSame('chore/update', $projects[0]['branch']);
        self::assertNull($projects[1]['error']);
        self::assertNull($projects[1]['branch']);
    }

    private function renderHuman(UpdateResult $result, float $totalTime = 1.5): string
    {
        $output = new BufferedOutput();
        (new Reporter())->renderUpdateHuman($output, [$result], $totalTime);

        return $output->fetch();
    }

    private function project(): Project
    {
        return new Project('app', '/tmp/app', 'v11.0.0', '^8.2', true, true);
    }
}
