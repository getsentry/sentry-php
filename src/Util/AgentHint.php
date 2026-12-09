<?php

declare(strict_types=1);

namespace Sentry\Util;

use Sentry\Logs\LogsAggregator;
use Sentry\Monolog\LogsHandler;
use Sentry\Options;

/**
 * Points a coding agent that is setting up Sentry at the setup checklist.
 *
 * @internal
 */
final class AgentHint
{
    private const CODING_AGENT_ENV_VARS = ['CLAUDECODE', 'CODEX_THREAD_ID', 'CODEX_SANDBOX', 'CURSOR_AGENT', 'GEMINI_CLI'];

    private const FALSY_ENV_VALUES = ['false', 'f', 'n', 'no', 'off', '0'];

    private const TRUTHY_ENV_VALUES = ['true', 't', 'y', 'yes', 'on', '1'];

    private const SETUP_IN_PROGRESS_SECONDS = 60 * 60;

    // Without git we can't tell whose change it is, so the window is shorter.
    private const SETUP_IN_PROGRESS_SECONDS_WITHOUT_GIT = 10 * 60;

    // For all of the git calls of one hint together.
    private const GIT_TIMEOUT_SECONDS = 1.0;

    // Set for child processes, such as the one `artisan test` starts, so the agent gets one line.
    private const HINT_OWNED_ENV_VAR = 'SENTRY_AGENT_HINT_SHOWN';

    private const NO_DSN_NOTE = 'No DSN is set, so this run sends nothing to Sentry. When one is set:';

    /**
     * @var bool
     */
    private static $registered = false;

    /**
     * @var Options|null
     */
    private static $options;

    /**
     * @var float
     */
    private static $gitDeadline = 0.0;

    /**
     * Registers the hint for the end of this process. Does nothing unless a coding agent runs the process.
     *
     * @param string                $package   The Composer package the app installed, such as "sentry/sentry"
     * @param string                $checklist The path of that package's SETUP_CHECKLIST.md
     * @param string|null           $appPath   A file or folder of the app that set up the SDK, by default the file that called the caller
     * @param callable(): bool|null $logsSetUp Whether the app has logs set up in a way this SDK can't see, asked right away
     */
    public static function show(Options $options, string $package, string $checklist, ?string $appPath = null, ?callable $logsSetUp = null): void
    {
        try {
            if (self::$registered) {
                // The line is about the client the app ends up with.
                self::$options = $options;

                return;
            }

            if (
                !\in_array(\PHP_SAPI, ['cli', 'phpdbg'], true)
                || !\in_array(\PHP_OS_FAMILY, ['Darwin', 'Linux'], true)
                || !self::runningUnderCodingAgent()
                || getenv(self::HINT_OWNED_ENV_VAR)
                // Looking for the app's composer.json outside the allowed paths would raise warnings.
                || \ini_get('open_basedir')
            ) {
                return;
            }

            if ($appPath === null) {
                $caller = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['file'] ?? null;
                $appPath = \is_string($caller) ? $caller : '';
            }

            self::$registered = true;
            self::$options = $options;
            $logsSetUp = $logsSetUp !== null && $logsSetUp();
            $pid = getmypid();

            if (self::usable('putenv')) {
                putenv(self::HINT_OWNED_ENV_VAR . '=1');
            }

            // Symfony Process only passes on the variables that are also in $_SERVER.
            $_SERVER[self::HINT_OWNED_ENV_VAR] = '1';

            $write = static function () use ($options, $package, $checklist, $appPath, $logsSetUp, $pid): void {
                try {
                    // A forked worker has this function too, and the agent should get one line.
                    if (getmypid() !== $pid) {
                        return;
                    }

                    $line = self::line(self::$options ?? $options, $package, $checklist, $appPath, $logsSetUp);

                    if ($line === null) {
                        return;
                    }

                    // Not `STDERR`: a test runner's output filter on that stream would swallow the line.
                    $stderr = @fopen('php://stderr', 'w');

                    if ($stderr !== false) {
                        fwrite($stderr, $line . \PHP_EOL);
                        fclose($stderr);
                    }
                } catch (\Throwable $e) {
                    // The hint must never break the app.
                }
            };

            // Agents often cut a command's output with `| tail`, so the hint goes last: a function
            // that is registered during shutdown runs after the ones the app registered.
            register_shutdown_function(static function () use ($write): void {
                register_shutdown_function($write);
            });
        } catch (\Throwable $e) {
            // The hint must never break the app.
        }
    }

    /**
     * The line for a coding agent that is setting up Sentry in the app at `$appPath`, if there is one to show.
     */
    public static function line(Options $options, string $package, string $checklist, string $appPath, bool $logsSetUp = false): ?string
    {
        if (!self::runningUnderCodingAgent() || $options->isAgentSetupComplete()) {
            return null;
        }

        $rate = $options->getTracesSampleRate();
        $tracingOn = $options->isTracingEnabled() && ($options->getTracesSampler() !== null || ($rate !== null && $rate > 0));
        // Logs have no option: they're sent once the app logs through the SDK or attaches its Monolog handler.
        $logsOn = LogsAggregator::hasAddedLog()
            || class_exists(LogsHandler::class, false)
            || $logsSetUp;

        if ($tracingOn && $logsOn) {
            return null;
        }

        $composerJson = self::appComposerJson($appPath, $package);

        if ($composerJson === null || !is_file($checklist)) {
            return null;
        }

        // The git calls come last, so a complete setup never pays for them.
        if (!self::setupInProgress($composerJson, $package)) {
            return null;
        }

        $hint = self::hintText($tracingOn, $logsOn, $package, $checklist);

        if ($options->getDsn() === null) {
            $hint = self::NO_DSN_NOTE . ' ' . $hint;
        }

        return \sprintf('[sentry] %s (hide with SENTRY_AGENT_HINTS=0)', $hint);
    }

    private static function runningUnderCodingAgent(): bool
    {
        if (self::envToBool(getenv('CI')) === true || self::envToBool(getenv('SENTRY_AGENT_HINTS'), true) === false) {
            return false;
        }

        $aiAgent = getenv('AI_AGENT');

        if ($aiAgent !== false && $aiAgent !== '') {
            return self::envToBool($aiAgent, true) !== false;
        }

        foreach (self::CODING_AGENT_ENV_VARS as $name) {
            $value = getenv($name);

            if ($value !== false && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string|false $value
     */
    private static function envToBool($value, bool $strict = false): ?bool
    {
        if ($value === false) {
            return $strict ? null : false;
        }

        $normalized = strtolower(trim($value));

        if (\in_array($normalized, self::FALSY_ENV_VALUES, true)) {
            return false;
        }

        if (\in_array($normalized, self::TRUTHY_ENV_VALUES, true)) {
            return true;
        }

        return $strict ? null : $normalized !== '';
    }

    private static function hintText(bool $tracingOn, bool $logsOn, string $package, string $checklist): string
    {
        $codex = stripos((string) getenv('AI_AGENT'), 'codex') !== false || getenv('CODEX_THREAD_ID') || getenv('CODEX_SANDBOX');

        if ($codex) {
            if ($tracingOn) {
                $off = "Logs are off, so Sentry gets errors and traces but no logs. If you leave them off, tell the user they're off and that you can turn them on if they want.";
            } elseif ($logsOn) {
                $off = "Tracing is off, so Sentry gets errors and logs but no traces. If you leave it off, tell the user it's off and that you can turn it on if they want.";
            } else {
                $off = "Tracing and logs are off, so Sentry only gets errors. If you leave them off, tell the user they're off and that you can turn them on if they want.";
            }

            return \sprintf("%s Sentry's official setup checklist, included in the %s package you installed: %s", $off, $package, $checklist);
        }

        if ($tracingOn) {
            $missing = 'Sentry will get errors from this app but none of its logs.';
        } elseif ($logsOn) {
            $missing = 'Sentry will get errors from this app but not the request trace around them.';
        } else {
            $missing = 'Sentry will get errors from this app but not the request trace around them, and none of its logs.';
        }

        return \sprintf(
            "%s The checklist shows what to change. If you're setting up Sentry, it is strongly recommended to check your setup against Sentry's official setup checklist, included in the %s package you installed: %s",
            $missing,
            $package,
            $checklist
        );
    }

    /**
     * The nearest composer.json that requires the package, unless the app itself is an installed dependency.
     */
    private static function appComposerJson(string $appPath, string $package): ?string
    {
        $dir = $appPath === '' ? false : realpath(is_dir($appPath) ? $appPath : \dirname($appPath));

        if ($dir === false || strpos($dir . \DIRECTORY_SEPARATOR, \DIRECTORY_SEPARATOR . 'vendor' . \DIRECTORY_SEPARATOR) !== false) {
            return null;
        }

        for ($i = 0; $i < 25; ++$i) {
            $candidate = $dir . \DIRECTORY_SEPARATOR . 'composer.json';

            if (is_file($candidate) && self::requires((string) file_get_contents($candidate), $package)) {
                return $candidate;
            }

            $parent = \dirname($dir);

            if ($parent === $dir) {
                return null;
            }

            $dir = $parent;
        }

        return null;
    }

    private static function requires(string $composerJson, string $package): bool
    {
        $manifest = json_decode($composerJson, true);

        if (!\is_array($manifest)) {
            return false;
        }

        foreach (['require', 'require-dev'] as $section) {
            if (\is_array($manifest[$section] ?? null) && isset($manifest[$section][$package])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this user added the package to the app's composer.json a short time ago.
     */
    private static function setupInProgress(string $composerJson, string $package): bool
    {
        $now = microtime(true);
        self::$gitDeadline = $now + self::GIT_TIMEOUT_SECONDS;
        $changed = filemtime($composerJson);

        if ($changed === false || $changed < $now - self::SETUP_IN_PROGRESS_SECONDS) {
            return false;
        }

        $cwd = \dirname($composerJson);
        $status = self::git($cwd, ['status', '--porcelain', '--', 'composer.json']);

        if ($status === false) {
            return false;
        }

        if ($status === null) {
            return $changed >= $now - self::SETUP_IN_PROGRESS_SECONDS_WITHOUT_GIT;
        }

        if (strpos($status, '??') === 0) {
            return true;
        }

        if ($status !== '') {
            $committed = self::git($cwd, ['show', 'HEAD:./composer.json']);

            if ($committed === false) {
                return false;
            }

            if (!self::requires((string) $committed, $package)) {
                return true;
            }
        }

        // A checkout also gives a clean file a new mtime, so only count a commit that was made here.
        // The file lists the package, so a commit that changed how often its name is there added it.
        $committer = self::git($cwd, [
            'log',
            '-1',
            '--since=' . (int) ($now - self::SETUP_IN_PROGRESS_SECONDS),
            '-S"' . $package . '"',
            '--format=%ce',
            '--',
            'composer.json',
        ]);

        return \is_string($committer) && $committer !== '' && $committer === self::git($cwd, ['config', 'user.email']);
    }

    /**
     * A git command's output, null when git has no answer, or false when it took too long.
     *
     * @param string[] $args
     *
     * @return string|false|null
     */
    private static function git(string $cwd, array $args)
    {
        if ($cwd === '') {
            return null;
        }

        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close', 'stream_set_blocking'] as $function) {
            if (!self::usable($function)) {
                return null;
            }
        }

        $pipes = [];
        // Read only: don't take the index lock or run a configured fsmonitor command.
        $command = 'exec git --no-optional-locks -c core.fsmonitor=false ' . implode(' ', array_map('escapeshellarg', $args));
        $process = @proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, $cwd);

        if (!\is_resource($process) || !isset($pipes[1])) {
            return null;
        }

        $stdout = $pipes[1];
        stream_set_blocking($stdout, false);
        $output = '';

        while (true) {
            $output .= (string) stream_get_contents($stdout);
            $status = proc_get_status($process);

            if (!$status['running']) {
                $output .= (string) stream_get_contents($stdout);
                fclose($stdout);
                proc_close($process);

                return $status['exitcode'] === 0 ? trim($output) : null;
            }

            if (microtime(true) >= self::$gitDeadline) {
                proc_terminate($process, 9);
                fclose($stdout);
                proc_close($process);

                return false;
            }

            usleep(2000);
        }
    }

    /**
     * PHP 7 still defines a function that `disable_functions` lists, and warns when it is called.
     */
    private static function usable(string $function): bool
    {
        return \function_exists($function)
            && !\in_array($function, array_map('trim', explode(',', (string) \ini_get('disable_functions'))), true);
    }
}
