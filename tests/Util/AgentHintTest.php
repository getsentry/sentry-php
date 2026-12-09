<?php

declare(strict_types=1);

namespace Sentry\Tests\Util;

use PHPUnit\Framework\TestCase;
use Sentry\Options;
use Sentry\Util\AgentHint;

/**
 * Another test's log would count as "logs are on" here.
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
final class AgentHintTest extends TestCase
{
    private const ENV_VARS = ['CI', 'SENTRY_AGENT_HINTS', 'SENTRY_AGENT_HINT_SHOWN', 'GIT_CEILING_DIRECTORIES', 'AI_AGENT', 'CLAUDECODE', 'CODEX_THREAD_ID', 'CODEX_SANDBOX', 'CURSOR_AGENT', 'GEMINI_CLI'];

    /**
     * @var string
     */
    private $app;

    /**
     * @var string
     */
    private $checklist;

    /**
     * @var array<string, string|false>
     */
    private $savedEnv = [];

    protected function setUp(): void
    {
        if (!\in_array(\PHP_OS_FAMILY, ['Darwin', 'Linux'], true)) {
            $this->markTestSkipped('The hint is for macOS and Linux only.');
        }

        foreach (self::ENV_VARS as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }

        unset($_SERVER['SENTRY_AGENT_HINT_SHOWN']);
        putenv('CLAUDECODE=1');
        // The temp folder can be inside a git repository.
        putenv('GIT_CEILING_DIRECTORIES=' . realpath(sys_get_temp_dir()));

        $this->app = realpath(sys_get_temp_dir()) . '/sentry-agent-hint-' . bin2hex(random_bytes(6));
        mkdir($this->app . '/src', 0777, true);
        $this->checklist = $this->app . '/SETUP_CHECKLIST.md';
        file_put_contents($this->checklist, '# Checklist');
        $this->writeComposerJson(['sentry/sentry' => '^4.0']);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }

        if ($this->app !== null) {
            exec('rm -r ' . escapeshellarg($this->app));
        }
    }

    public function testLineForTracingAndLogsOff(): void
    {
        $this->assertSame(
            "[sentry] Sentry will get errors from this app but not the request trace around them, and none of its logs. The checklist shows what to change. If you're setting up Sentry, it is strongly recommended to check your setup against Sentry's official setup checklist, included in the sentry/sentry package you installed: {$this->checklist} (hide with SENTRY_AGENT_HINTS=0)",
            $this->line(['dsn' => 'https://key@example.com/1'])
        );
    }

    public function testLineWithoutDsn(): void
    {
        $this->assertStringStartsWith(
            '[sentry] No DSN is set, so this run sends nothing to Sentry. When one is set: Sentry will get errors from this app but not the request trace around them, and none of its logs.',
            (string) $this->line([])
        );
    }

    /**
     * @dataProvider missingPartsDataProvider
     *
     * @param array<string, mixed> $options
     */
    public function testLineNamesWhatIsMissing(array $options, bool $logsSetUp, string $expected): void
    {
        $this->assertStringContainsString($expected, (string) $this->line($options, $logsSetUp));
    }

    public static function missingPartsDataProvider(): \Generator
    {
        yield 'a rate of 0 is tracing off' => [['traces_sample_rate' => 0], true, 'errors from this app but not the request trace around them. The checklist'];
        yield 'a rate of 0.0 is tracing off' => [['traces_sample_rate' => 0.0], true, 'errors from this app but not the request trace around them. The checklist'];
        yield 'logs off' => [['traces_sample_rate' => 0.1], false, 'errors from this app but none of its logs. The checklist'];
        yield 'a sampler is tracing on' => [['traces_sampler' => 'pi'], false, 'errors from this app but none of its logs. The checklist'];
    }

    /**
     * @dataProvider codexDataProvider
     *
     * @param array<string, mixed> $options
     */
    public function testLineForCodex(string $env, array $options, bool $logsSetUp, string $expected): void
    {
        putenv('CLAUDECODE');
        putenv($env);

        $this->assertSame(
            "[sentry] {$expected} Sentry's official setup checklist, included in the sentry/sentry package you installed: {$this->checklist} (hide with SENTRY_AGENT_HINTS=0)",
            $this->line(['dsn' => 'https://key@example.com/1'] + $options, $logsSetUp)
        );
    }

    public static function codexDataProvider(): \Generator
    {
        yield ['CODEX_THREAD_ID=abc', [], false, "Tracing and logs are off, so Sentry only gets errors. If you leave them off, tell the user they're off and that you can turn them on if they want."];
        yield ['CODEX_SANDBOX=seatbelt', ['traces_sample_rate' => 1.0], false, "Logs are off, so Sentry gets errors and traces but no logs. If you leave them off, tell the user they're off and that you can turn them on if they want."];
        yield ['AI_AGENT=codex-cli', [], true, "Tracing is off, so Sentry gets errors and logs but no traces. If you leave it off, tell the user it's off and that you can turn it on if they want."];
    }

    /**
     * @dataProvider noLineDataProvider
     *
     * @param string[]             $env
     * @param array<string, mixed> $options
     */
    public function testNoLine(array $env, array $options, bool $logsSetUp): void
    {
        foreach ($env as $assignment) {
            putenv($assignment);
        }

        $this->assertNull($this->line($options, $logsSetUp));
    }

    public static function noLineDataProvider(): \Generator
    {
        yield 'no agent' => [['CLAUDECODE'], [], false];
        yield 'CI' => [['CI=true'], [], false];
        yield 'hints off' => [['SENTRY_AGENT_HINTS=0'], [], false];
        yield 'hints off by word' => [['SENTRY_AGENT_HINTS=false'], [], false];
        yield 'AI_AGENT says no' => [['AI_AGENT=0'], [], false];
        yield 'tracing and logs on' => [[], ['traces_sample_rate' => 0.1], true];
        yield 'setup complete' => [[], ['agent_setup_complete' => true], false];
    }

    /**
     * @dataProvider agentEnvDataProvider
     */
    public function testLineForEachAgent(string $env): void
    {
        putenv('CLAUDECODE');
        putenv($env);

        $this->assertNotNull($this->line([]));
    }

    public static function agentEnvDataProvider(): \Generator
    {
        yield ['CLAUDECODE=1'];
        yield ['CURSOR_AGENT=1'];
        yield ['GEMINI_CLI=1'];
        yield ['AI_AGENT=claude-code'];
        yield ['AI_AGENT=1'];
    }

    public function testUnknownHintsValueKeepsTheLine(): void
    {
        putenv('SENTRY_AGENT_HINTS=maybe');

        $this->assertNotNull($this->line([]));
    }

    public function testNoLineWhenTheAppDoesNotRequireThePackage(): void
    {
        $this->writeComposerJson(['monolog/monolog' => '^3.0']);

        $this->assertNull($this->line([]));
    }

    public function testNoLineForCodeInVendor(): void
    {
        mkdir($this->app . '/vendor/acme/tool', 0777, true);
        file_put_contents($this->app . '/vendor/acme/tool/composer.json', (string) json_encode(['require' => ['sentry/sentry' => '^4.0']]));

        $this->assertNull(AgentHint::line(new Options(), 'sentry/sentry', $this->checklist, $this->app . '/vendor/acme/tool/run.php'));
    }

    public function testNoLineWithoutTheChecklist(): void
    {
        unlink($this->checklist);

        $this->assertNull($this->line([]));
    }

    public function testNoLineWhenTheSetupIsOld(): void
    {
        touch($this->app . '/composer.json', time() - 2 * 60 * 60);

        $this->assertNull($this->line([]));
    }

    public function testWithoutGitTheWindowIsTenMinutes(): void
    {
        touch($this->app . '/composer.json', time() - 5 * 60);
        $this->assertNotNull($this->line([]));

        touch($this->app . '/composer.json', time() - 20 * 60);
        $this->assertNull($this->line([]));
    }

    public function testLineWhenThePackageIsAddedButNotCommitted(): void
    {
        $this->writeComposerJson(['monolog/monolog' => '^3.0']);
        $this->git('init -q', 'add composer.json', 'commit -q -m base');
        $this->writeComposerJson(['monolog/monolog' => '^3.0', 'sentry/sentry' => '^4.0']);
        touch($this->app . '/composer.json', time() - 30 * 60);

        $this->assertNotNull($this->line([]));
    }

    public function testLineWhenThisUserCommittedThePackage(): void
    {
        $this->writeComposerJson(['monolog/monolog' => '^3.0']);
        $this->git('init -q', 'add composer.json', 'commit -q -m base');
        $this->writeComposerJson(['monolog/monolog' => '^3.0', 'sentry/sentry' => '^4.0']);
        $this->git('commit -q -am sentry');

        $this->assertNotNull($this->line([]));
    }

    public function testNoLineWhenSomeoneElseCommittedThePackage(): void
    {
        $this->git('init -q', 'add composer.json', '-c user.email=other@example.com commit -q -m sentry');

        $this->assertNull($this->line([]));
    }

    public function testNoLineWhenAnotherChangeIsNotCommitted(): void
    {
        $this->git('init -q', 'add composer.json', '-c user.email=other@example.com commit -q -m sentry');
        $this->writeComposerJson(['sentry/sentry' => '^4.0', 'monolog/monolog' => '^3.0']);

        $this->assertNull($this->line([]));
    }

    public function testNoLineForACheckoutOfAnOldCommit(): void
    {
        $this->git('init -q', 'add composer.json');
        exec(\sprintf(
            'cd %s && GIT_COMMITTER_DATE="2020-01-01T00:00:00Z" git -c user.email=me@example.com -c user.name=me commit -q -m sentry',
            escapeshellarg($this->app)
        ));

        $this->assertNull($this->line([]));
    }

    public function testInitPrintsTheLineLastAndOnce(): void
    {
        [$stdout, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
\Sentry\init();
\Sentry\init();
register_shutdown_function(static function (): void {
    fwrite(\STDERR, "app shutdown\n");
});
echo "app output\n";
PHP
        );

        $this->assertSame("app output\n", $stdout);
        $this->assertSame(
            "app shutdown\n[sentry] No DSN is set, so this run sends nothing to Sentry. When one is set: Sentry will get errors from this app but not the request trace around them, and none of its logs. The checklist shows what to change. If you're setting up Sentry, it is strongly recommended to check your setup against Sentry's official setup checklist, included in the sentry/sentry package you installed: " . \dirname(__DIR__, 2) . "/SETUP_CHECKLIST.md (hide with SENTRY_AGENT_HINTS=0)\n",
            $stderr
        );
    }

    public function testInitPrintsOneLineForAProcessAndItsChildren(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
\Sentry\init();
if (!getenv('IS_CHILD')) {
    putenv('IS_CHILD=1');
    passthru(escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg(__FILE__));
}
PHP
        );

        $this->assertSame(1, substr_count($stderr, '[sentry]'));
    }

    public function testInitPrintsOneLineForAProcessAndItsForks(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs the pcntl extension.');
        }

        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
\Sentry\init();
for ($i = 0; $i < 2; ++$i) {
    $pid = pcntl_fork();
    if ($pid === 0) {
        exit(0);
    }
    pcntl_waitpid($pid, $status);
}
PHP
        );

        $this->assertSame(1, substr_count($stderr, '[sentry]'));
    }

    public function testInitDescribesTheLastClient(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
\Sentry\init();
\Sentry\init(['traces_sample_rate' => 1.0]);
PHP
        );

        $this->assertStringContainsString('Sentry will get errors from this app but none of its logs.', $stderr);
    }

    public function testInitPrintsNothingWithOpenBasedir(): void
    {
        $code = <<<'PHP'
ini_set('display_errors', 'stderr');
error_reporting(\E_ALL);
ini_set('open_basedir', %s);
\Sentry\init();
PHP;
        [$stdout, $stderr] = $this->runApp(['CLAUDECODE=1'], \sprintf($code, var_export($this->app . \PATH_SEPARATOR . \dirname(__DIR__, 2), true)));

        $this->assertSame('', $stdout . $stderr);
    }

    public function testTracingIsOffWhenEnableTracingIsFalse(): void
    {
        $line = $this->line(['enable_tracing' => false, 'traces_sample_rate' => 1.0], true);

        $this->assertNotNull($line);
        $this->assertStringContainsString('not the request trace around them', $line);
    }

    public function testInitPrintsNothingWhenLogsWereSent(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
\Sentry\init(['traces_sample_rate' => 1.0]);
\Sentry\logger()->info('hello');
PHP
        );

        $this->assertSame('', $stderr);
    }

    /**
     * @dataProvider quietEnvDataProvider
     *
     * @param string[] $env
     */
    public function testInitPrintsNothing(array $env): void
    {
        [, $stderr] = $this->runApp($env, '\Sentry\init();');

        $this->assertSame('', $stderr);
    }

    public static function quietEnvDataProvider(): \Generator
    {
        yield 'no agent' => [[]];
        yield 'CI' => [['CLAUDECODE=1', 'CI=true']];
        yield 'hints off' => [['CLAUDECODE=1', 'SENTRY_AGENT_HINTS=0']];
    }

    /**
     * @param string[] $env
     *
     * @return array{0: string, 1: string}
     */
    private function runApp(array $env, string $code): array
    {
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        file_put_contents($this->app . '/src/bootstrap.php', "<?php\nrequire " . var_export($autoload, true) . ";\n" . $code . "\n");

        $command = 'env -u CLAUDECODE -u SENTRY_AGENT_HINT_SHOWN ' . implode(' ', array_map('escapeshellarg', $env)) . ' ' . escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg($this->app . '/src/bootstrap.php');
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
        proc_close($process);

        return [(string) $output[0], (string) $output[1]];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function line(array $options, bool $logsSetUp = false): ?string
    {
        return AgentHint::line(new Options($options), 'sentry/sentry', $this->checklist, $this->app . '/src/bootstrap.php', $logsSetUp);
    }

    /**
     * @param array<string, string> $require
     */
    private function writeComposerJson(array $require): void
    {
        file_put_contents($this->app . '/composer.json', (string) json_encode(['name' => 'acme/app', 'require' => $require], \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT));
    }

    private function git(string ...$commands): void
    {
        foreach ($commands as $command) {
            exec(\sprintf(
                'cd %s && git -c user.email=me@example.com -c user.name=me -c init.defaultBranch=main %s 2>&1',
                escapeshellarg($this->app),
                $command
            ), $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));
        }

        exec(\sprintf('cd %s && git config user.email me@example.com && git config user.name me', escapeshellarg($this->app)));
    }
}
