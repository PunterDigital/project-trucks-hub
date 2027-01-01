<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** Card 7434: fixed versions in our GitHub workflows, and a week's wait for new releases. */
class WorkflowsTest extends TestCase
{
    private const ROOT = __DIR__.'/../../';

    /** @return array<string, array{string}> */
    public static function workflows(): array
    {
        $names = array_map(basename(...), glob(self::ROOT.'.github/workflows/*.y*ml') ?: []);

        return array_combine($names, array_map(fn (string $name) => [$name], $names));
    }

    #[DataProvider('workflows')]
    public function test_every_action_is_pinned_to_a_commit_with_its_version(string $name): void
    {
        preg_match_all('/^\s*(?:- )?uses:\s*(.+?)\r?$/m', $this->read('.github/workflows/'.$name), $uses);

        $this->assertNotEmpty($uses[1]);
        foreach ($uses[1] as $action) {
            $this->assertMatchesRegularExpression('/^[\w.\/-]+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/', $action);
        }
    }

    #[DataProvider('workflows')]
    public function test_rights_are_declared_and_values_reach_scripts_through_env(string $name): void
    {
        $workflow = Yaml::parse($this->read('.github/workflows/'.$name));

        foreach ($workflow['jobs'] as $job) {
            $this->assertSame(['contents' => 'read'], $job['permissions'] ?? $workflow['permissions'] ?? null);

            foreach ($job['steps'] as $step) {
                $this->assertStringNotContainsString('${{', $step['run'] ?? '');

                if (str_starts_with($step['uses'] ?? '', 'actions/checkout@')) {
                    $this->assertFalse($step['with']['persist-credentials'] ?? true, 'The checkout keeps its token');
                }
            }
        }
    }

    public function test_a_new_release_waits_a_week(): void
    {
        $this->assertStringContainsString("\nmin-release-age=7\n", str_replace("\r\n", "\n", $this->read('.npmrc')));
        $this->assertSame('7 days', json_decode($this->read('composer.json'), true)['config']['policy']['cooldown']['period'] ?? null);

        $updates = Yaml::parse($this->read('.github/dependabot.yml'))['updates'];
        $this->assertSame([7, 7, 7], array_map(fn (array $update) => $update['cooldown']['default-days'] ?? null, $updates));
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT.$path);
    }
}
