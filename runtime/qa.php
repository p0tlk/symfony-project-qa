<?php

declare(strict_types=1);

require __DIR__ . '/report.php';
require __DIR__ . '/agent.php';
require __DIR__ . '/phpstan-config.php';
require __DIR__ . '/source-files.php';

function qaHelp(): void
{
    echo <<<'HELP'
Symfony / PHP quality checks

Run from a PHP project root (Composer is optional):
  qa                       Run all checks and save reports (default: check)
  qa check                 Same as qa
  qa check --agent         Compact results, same checks and exit status
  qa findings              Query the last agent snapshot without running tools
  --format=json|text       Agent output format (default text)
  --limit=10 --offset=0    Page by occurrences (limit 1..100)
  --changes-only           Hide confirmed existing findings, keep unknowns
  --tool=phpstan --file=path --rule=id   Exact filters
  qa fix                   Run Rector, PHPCBF and PHP CS Fixer changes
  qa full                  Fix first, then run all checks
  qa-php                   Plain PHP checks without Composer or a framework
  qa --plain               Explicit plain PHP mode; auto-detected without Composer
  qa --target=app          Source directory (Composer: src/app; plain PHP: .)
  --external-source DIR    Scan a vetted absolute directory for symbols (repeatable, check/full)
  qa --with-tests          Require PHPUnit; otherwise run it when configured
  qa --skip-tests          Skip PHPUnit
  qa --skip-peck           Skip spelling checks
  qa --report-dir=var/qa    Override the report directory
  qa --timeout=900         Maximum seconds per tool; 0 disables the limit
  qa --help                Show this help

Reports: var/qa/report.html, report.json, summary.md and individual tool logs.
Every check runs even when an earlier check fails. Exit: 0 passed, 1 failed,
2 invalid arguments/setup. Project configs take precedence over defaults.
PHPStan always includes ShipMonk rules and dead-code detection, analysing source
and tests. It exports a baseline split by identifier into the report directory;
that export is never included in the project's analysis configuration.
External directories are for PHPStan and generated Psalm symbol discovery.
Projects with a Psalm config specify their own <extraFiles>.
Plain mode scans PHP files including root scripts, excludes dependencies/caches/
reports, uses generic Rector rules and skips Composer dependency analysis.

Environment: QA_TOOLS_HOME (optional tools installation), QA_PHP (PHP executable).
HELP;
    echo PHP_EOL;
}

function qaAbsolute(string $path, string $root): string
{
    $path = str_replace('\\', '/', $path);
    return preg_match('~^(?:[A-Za-z]:/|/)~', $path) === 1 ? $path : $root . '/' . $path;
}

function qaPathsOverlap(string $first, string $second): bool
{
    $first = rtrim($first, '/') . '/';
    $second = rtrim($second, '/') . '/';
    if (in_array(PHP_OS_FAMILY, ['Windows', 'Darwin'], true)) {
        $first = strtolower($first);
        $second = strtolower($second);
    }
    return str_starts_with($first, $second) || str_starts_with($second, $first);
}

/** Use a host project identity only for the explicit Docker report bridge. */
function qaProjectIdentity(string $root): array
{
    $project = getenv('QA_PROJECT_IDENTITY');
    $sourceContext = getenv('QA_SOURCE_CONTEXT_HASH');
    if ($project === false && $sourceContext === false) {
        return ['project' => $root];
    }
    if ($root !== '/project' || $project === false) {
        throw new InvalidArgumentException('QA_PROJECT_IDENTITY and QA_SOURCE_CONTEXT_HASH require the /project Docker workspace and a host project identity.');
    }
    if (str_starts_with($project, '\\\\') || preg_match('~^[A-Za-z]:~', $project) === 1) {
        $project = str_replace('\\', '/', $project);
    }
    if (preg_match('~^(?:[A-Za-z]:/|/)~', $project) !== 1 || preg_match('/[\x00-\x1F\x7F]/u', $project) !== 0) {
        throw new InvalidArgumentException('QA_PROJECT_IDENTITY must be an absolute host path.');
    }
    $identity = ['project' => $project, 'executionProject' => $root];
    if ($sourceContext !== false) {
        if (preg_match('/^[a-f0-9]{64}$/D', $sourceContext) !== 1) {
            throw new InvalidArgumentException('QA_SOURCE_CONTEXT_HASH must be a lowercase SHA-256 digest.');
        }
        $identity['sourceContextHash'] = $sourceContext;
    }
    return $identity;
}

/** Resolve existing ancestors even when the report directory has yet to be created. */
function qaCanonicalPath(string $path): string
{
    $missing = [];
    while (($real = realpath($path)) === false) {
        $parent = dirname($path);
        if ($parent === $path) {
            break;
        }
        $missing[] = basename($path);
        $path = $parent;
    }
    $path = str_replace('\\', '/', $real ?: $path);
    foreach (array_reverse($missing) as $component) {
        $path = match ($component) {
            '.' => $path,
            '..' => dirname($path),
            default => rtrim($path, '/') . '/' . $component,
        };
    }
    return $path;
}

/**
 * @param list<string> $paths
 * @return list<string>
 */
function qaExternalSources(array $paths, string $root): array
{
    $windows = PHP_OS_FAMILY === 'Windows';
    $directories = [];
    foreach ($paths as $path) {
        $absolute = $windows
            ? preg_match('~^(?:[A-Za-z]:/|//(?![?.]/)[^/]+/[^/]+(?:/|$))~', str_replace('\\', '/', $path)) === 1
            : str_starts_with($path, '/');
        if (!$absolute) {
            throw new InvalidArgumentException('--external-source requires an absolute directory: ' . $path);
        }
        $real = realpath($path);
        if ($real === false || !is_dir($real) || !is_readable($real)) {
            throw new InvalidArgumentException('--external-source directory is missing or unreadable: ' . $path);
        }
        $directory = rtrim($windows ? str_replace('\\', '/', $real) : $real, '/');
        if ($directory === '' || ($windows && preg_match('~^(?:[A-Za-z]:|//[^/]+/[^/]+)$~D', $directory) === 1)) {
            throw new InvalidArgumentException('--external-source requires a subdirectory, not a filesystem root: ' . $path);
        }
        if (strpbrk($directory, '\\*?[]') !== false || preg_match('/[\x00-\x1F]/u', $directory) !== 0) {
            throw new InvalidArgumentException('--external-source directory cannot be represented literally in analyzer configuration: ' . $path);
        }
        if (qaPathsOverlap($directory, $root)) {
            throw new InvalidArgumentException('--external-source overlaps the project directory: ' . $path);
        }
        $directories[$windows ? strtolower($directory) : $directory] = $directory;
    }
    return array_values($directories);
}

function qaFirstFile(string $root, array $names): ?string
{
    foreach ($names as $name) {
        if (is_file($root . '/' . $name)) {
            return $root . '/' . $name;
        }
    }
    return null;
}

function qaMakeDirectory(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
        throw new RuntimeException('Cannot create directory: ' . $path);
    }
}

function qaWriteFile(string $path, string $contents): void
{
    if (file_put_contents($path, $contents) === false) {
        throw new RuntimeException('Cannot write file: ' . $path);
    }
}

/** Include every existing Composer autoload path, including development code. */
function qaAutoloadPaths(array $composer, string $root): array
{
    $paths = [];
    foreach (['autoload', 'autoload-dev'] as $section) {
        foreach (['psr-4', 'psr-0', 'classmap', 'files'] as $type) {
            foreach (($composer[$section][$type] ?? []) as $entries) {
                foreach ((array) $entries as $entry) {
                    if (!is_string($entry) || $entry === '') {
                        continue;
                    }
                    $absolute = qaAbsolute($entry, $root);
                    $matches = strpbrk($absolute, '*?') !== false ? (glob($absolute) ?: []) : [$absolute];
                    foreach ($matches as $match) {
                        $real = realpath($match);
                        if ($real === false || (!is_dir($real) && !str_ends_with($real, '.php'))) {
                            continue;
                        }
                        $real = str_replace('\\', '/', $real);
                        // Root mappings would include vendor, caches and report configs.
                        if (strcasecmp(rtrim($real, '/'), rtrim($root, '/')) === 0) {
                            continue;
                        }
                        $paths[] = $real;
                    }
                }
            }
        }
    }
    return array_values(array_unique($paths));
}

/** Discover project-local, isolated plain-PHP, or globally installed tools. */
function qaToolsVendor(string $root, string $projectVendor): string
{
    $home = getenv('QA_TOOLS_HOME');
    $vendor = getenv('QA_TOOLS_VENDOR');
    if ($home !== false && $home !== '') {
        $candidates = [qaAbsolute($home, $root) . '/vendor'];
    } elseif ($vendor !== false && $vendor !== '') {
        $candidates = [qaAbsolute($vendor, $root)];
    } else {
        $candidates = [dirname(__DIR__) . '/tools/vendor', $root . '/.qa/tools/vendor', $projectVendor];
    }
    foreach ($candidates as $candidate) {
        if (is_file($candidate . '/autoload.php') && is_file($candidate . '/bin/phpstan')) {
            return str_replace('\\', '/', realpath($candidate) ?: $candidate);
        }
    }
    throw new RuntimeException('QA dependencies are missing. Run the installer, composer install, or set QA_TOOLS_HOME to an installed tools directory.');
}

function qaPsalmConfig(string $root, string $vendorDir, string $reportDir, array $paths, bool $symfony, array $externalSources): string
{
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $xml = '<?xml version="1.0"?>' . "\n"
        . '<psalm errorLevel="3" resolveFromConfigFile="false" ensureOverrideAttribute="false" findUnusedCode="false"'
        . ' cacheDirectory="' . $escape($reportDir . '/cache/psalm') . '"'
        . ' xmlns="https://getpsalm.org/schema/config">' . "\n    <projectFiles>\n";
    foreach ($paths as $path) {
        $element = is_dir($path) ? 'directory' : 'file';
        $xml .= '        <' . $element . ' name="' . $escape($path) . '" />' . "\n";
    }
    if (is_dir($vendorDir)) {
        $xml .= '        <ignoreFiles><directory name="' . $escape($vendorDir) . '" /></ignoreFiles>' . "\n";
    }
    $xml .= "    </projectFiles>\n";
    if ($externalSources !== []) {
        $xml .= "    <extraFiles>\n";
        foreach ($externalSources as $directory) {
            $xml .= '        <directory name="' . $escape($directory) . '" />' . "\n";
        }
        $xml .= "    </extraFiles>\n";
    }
    if ($symfony) {
        $xml .= '    <plugins><pluginClass class="Psalm\SymfonyPsalmPlugin\Plugin" /></plugins>' . "\n";
    }
    $xml .= "</psalm>\n";
    $file = $reportDir . '/config/psalm.xml';
    qaWriteFile($file, $xml);
    return $file;
}

function qaCheck(array &$report, string $name, array $command, string $reportDir, string $root, array $environment, int $timeout, array $successCodes = [0], ?string $skip = null): array
{
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    $log = $slug . '.log';
    $entry = ['name' => $name, 'status' => 'skipped', 'exitCode' => null, 'duration' => 0.0, 'command' => $command, 'log' => $log, 'reason' => $skip];
    if (empty($report['agent'])) {
        echo PHP_EOL . '==> ' . $name . PHP_EOL;
    }
    if ($skip !== null) {
        if (empty($report['agent'])) {
            echo 'SKIPPED: ' . $skip . PHP_EOL;
        }
        qaWriteFile($reportDir . '/' . $log, $skip . PHP_EOL);
        $report['checks'][] = $entry;
        return $entry;
    }
    $start = microtime(true);
    $process = null;
    $logReader = null;
    $error = null;
    $exitCode = 1;
    try {
        qaWriteFile($reportDir . '/' . $log, '');
        if (!is_file($command[0]) || (isset($command[1]) && !is_file($command[1]))) {
            throw new RuntimeException('Required tool is missing: ' . ($command[1] ?? $command[0]));
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $reportDir . '/' . $log, 'w'], 2 => ['redirect', 1]], $pipes, $root, $environment, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start tool.');
        }
        fclose($pipes[0]);
        $logReader = !empty($report['agent']) ? null : fopen($reportDir . '/' . $log, 'r');
        do {
            if (is_resource($logReader)) {
                $chunk = stream_get_contents($logReader);
                if ($chunk !== false && $chunk !== '') {
                    echo $chunk;
                }
            }
            $state = proc_get_status($process);
            if (!$state['running']) {
                $exitCode = $state['exitcode'];
                break;
            }
            if ($timeout > 0 && microtime(true) - $start > $timeout) {
                // PHP's Windows terminate only stops the parent; stop worker trees too.
                if (PHP_OS_FAMILY === 'Windows') {
                    $killer = proc_open(['C:/Windows/System32/taskkill.exe', '/PID', (string) $state['pid'], '/T', '/F'], [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $killPipes);
                    if (is_resource($killer)) {
                        fclose($killPipes[0]);
                        proc_close($killer);
                    }
                }
                proc_terminate($process);
                $error = 'Tool exceeded timeout of ' . $timeout . ' seconds.';
                $exitCode = 124;
                break;
            }
            usleep(200000);
        } while (true);
        $closedCode = proc_close($process);
        $process = null;
        if ($exitCode < 0 && $closedCode >= 0) {
            $exitCode = $closedCode;
        }
        if (is_resource($logReader)) {
            echo stream_get_contents($logReader) ?: '';
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
    } finally {
        if (is_resource($logReader)) {
            fclose($logReader);
        }
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    if ($error !== null) {
        file_put_contents($reportDir . '/' . $log, "\n" . $error . "\n", FILE_APPEND);
        if (empty($report['agent'])) {
            echo $error . PHP_EOL;
        }
    }
    $entry['exitCode'] = $exitCode;
    $entry['duration'] = round(microtime(true) - $start, 3);
    $entry['status'] = $error === null && in_array($exitCode, $successCodes, true) ? 'passed' : 'failed';
    $entry['reason'] = $error;
    $report['checks'][] = $entry;
    if (empty($report['agent'])) {
        echo strtoupper($entry['status']) . ' (exit ' . $exitCode . ', ' . $entry['duration'] . 's)' . PHP_EOL;
    }
    return $entry;
}

function qaSetupFailure(array &$report, string $name, Throwable $error, string $reportDir): void
{
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    $log = $slug . '.log';
    $reason = $error->getMessage();
    qaWriteFile($reportDir . '/' . $log, $reason . PHP_EOL);
    $report['checks'][] = ['name' => $name, 'status' => 'failed', 'exitCode' => 2, 'duration' => 0.0, 'command' => [], 'log' => $log, 'reason' => $reason];
    if (empty($report['agent'])) {
        echo PHP_EOL . '==> ' . $name . PHP_EOL . $reason . PHP_EOL . 'FAILED (exit 2, setup)' . PHP_EOL;
    }
}

function qaMain(array $arguments): int
{
    $options = ['agent' => false, 'mode' => 'check', 'target' => null, 'external-source' => [], 'report-dir' => 'var/qa', 'timeout' => 900, 'with-tests' => false, 'skip-tests' => false, 'skip-peck' => false, 'plain' => false];
    for ($i = 0; $i < count($arguments); ++$i) {
        $argument = $arguments[$i];
        if (in_array($argument, ['--help', '-h', '/?'], true)) {
            qaHelp();
            return 0;
        }
        if (in_array($argument, ['check', 'fix', 'full', 'findings'], true)) {
            $options['mode'] = $argument;
            continue;
        }
        // Support the previous PowerShell runner's parameter spelling as well.
        $aliases = ['-WithTests' => '--with-tests', '-SkipTests' => '--skip-tests', '-SkipPeck' => '--skip-peck', '-Target' => '--target', '-ReportDir' => '--report-dir', '-Timeout' => '--timeout', '-Mode' => '--mode'];
        $argument = $aliases[$argument] ?? $argument;
        if (in_array($argument, ['--with-tests', '--skip-tests', '--skip-peck', '--plain', '--agent', '--changes-only'], true)) {
            $options[substr($argument, 2)] = true;
            continue;
        }
        if (preg_match('/^--(target|external-source|report-dir|timeout|mode|limit|offset|format|tool|file|rule)(?:=(.*))?$/', $argument, $match) === 1) {
            $value = $match[2] ?? ($arguments[++$i] ?? null);
            if ($value === null || $value === '' || str_starts_with($value, '--')) {
                throw new InvalidArgumentException('Missing value for --' . $match[1]);
            }
            if ($match[1] === 'external-source') {
                $options['external-source'][] = $value;
            } else {
                $options[$match[1]] = $value;
            }
            continue;
        }
        throw new InvalidArgumentException('Unknown argument: ' . $argument . '. Run qa --help.');
    }
    if (!in_array($options['mode'], ['check', 'fix', 'full', 'findings'], true)) {
        throw new InvalidArgumentException('Mode must be check, fix, full or findings.');
    }
    if (!ctype_digit((string) $options['timeout'])) {
        throw new InvalidArgumentException('--timeout must be a nonnegative integer.');
    }
    if ($options['with-tests'] && $options['skip-tests']) {
        throw new InvalidArgumentException('--with-tests and --skip-tests cannot be combined.');
    }
    if ($options['external-source'] !== [] && !in_array($options['mode'], ['check', 'full'], true)) {
        throw new InvalidArgumentException('--external-source supports check and full modes.');
    }
    $root = str_replace('\\', '/', getcwd() ?: throw new RuntimeException('Cannot determine the project root.'));
    $identity = qaProjectIdentity($root);
    $options = qaAgentOptions($options);
    $externalSources = $options['external-source'] === [] ? [] : qaExternalSources($options['external-source'], qaCanonicalPath($root));
    if ($options['mode'] === 'findings') {
        return qaAgentRead($root, qaAbsolute($options['report-dir'], $root), $options, $identity['project']);
    }
    $agent = $options['agent'];
    $settingsFile = $root . '/.qa/settings.json';
    $settings = is_file($settingsFile) ? json_decode((string) file_get_contents($settingsFile), true, 512, JSON_THROW_ON_ERROR) : [];
    if (!is_array($settings) || (isset($settings['target']) && !is_string($settings['target'])) || (isset($settings['plain']) && !is_bool($settings['plain']))) {
        throw new RuntimeException('Invalid .qa/settings.json: target must be a string and plain must be a boolean.');
    }
    $hasComposer = is_file($root . '/composer.json');
    $plain = $options['plain'] || ($settings['plain'] ?? false) || !$hasComposer;
    $composer = $hasComposer ? json_decode(file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR) : [];
    $php = getenv('QA_PHP') ?: PHP_BINARY;
    $vendorDir = qaAbsolute($composer['config']['vendor-dir'] ?? 'vendor', $root);
    $toolsVendor = qaToolsVendor($root, $vendorDir);
    if (!$plain && !is_file($vendorDir . '/autoload.php')) {
        throw new RuntimeException('Project dependencies are missing. Run composer install first.');
    }
    $paths = $plain ? [] : qaAutoloadPaths($composer, $root);
    $target = $options['target'] ?? ($settings['target'] ?? ($plain ? '.' : (is_dir($root . '/src') ? 'src' : (is_dir($root . '/app') ? 'app' : null))));
    if ($target === null) {
        $target = array_values(array_filter($paths, 'is_dir'))[0] ?? null;
    }
    if ($target === null || !is_dir(qaAbsolute($target, $root))) {
        throw new RuntimeException('Source directory not found. Use qa --target=path/to/source.');
    }
    $targetAbsolute = str_replace('\\', '/', realpath(qaAbsolute($target, $root)) ?: qaAbsolute($target, $root));
    if (!$plain && strcasecmp(rtrim($targetAbsolute, '/'), rtrim($root, '/')) === 0) {
        throw new RuntimeException('Choose a source directory inside the project; --target=. would also scan vendor and reports.');
    }
    if (strcasecmp(rtrim($targetAbsolute, '/'), rtrim($root, '/')) === 0) {
        $target = '.';
    } elseif (strncasecmp($targetAbsolute . '/', rtrim($root, '/') . '/', strlen(rtrim($root, '/') . '/')) === 0) {
        $target = substr($targetAbsolute, strlen(rtrim($root, '/')) + 1);
    }
    $paths = array_values(array_unique([$targetAbsolute, ...$paths]));
    if (is_dir($root . '/tests')) {
        $paths = array_values(array_unique([...$paths, $root . '/tests']));
    }
    $reportDir = rtrim(qaAbsolute((string) $options['report-dir'], $root), '/');
    if ($externalSources !== []) {
        $analysisPaths = array_map('qaCanonicalPath', $paths);
        $canonicalReportDir = qaCanonicalPath($reportDir);
        foreach ($externalSources as $directory) {
            if (qaPathsOverlap($directory, $reportDir) || qaPathsOverlap($directory, $canonicalReportDir)) {
                throw new InvalidArgumentException('--external-source overlaps the report directory: ' . $directory);
            }
            foreach ($analysisPaths as $path) {
                if (qaPathsOverlap($directory, $path)) {
                    throw new InvalidArgumentException('--external-source overlaps an analysis path: ' . $directory);
                }
            }
        }
    }
    $sourceFiles = $plain ? qaPlainFiles([$targetAbsolute], $reportDir) : [];
    if ($plain) {
        if ($sourceFiles === []) {
            throw new RuntimeException('No PHP source files found. Use qa-php --target=path/to/source.');
        }
        $paths = qaPlainFiles([$targetAbsolute, $root . '/tests'], $reportDir);
    }
    qaMakeDirectory($reportDir);
    $reportDir = str_replace('\\', '/', realpath($reportDir) ?: $reportDir);
    $lock = fopen($reportDir . '/.qa-run.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Another qa run is already writing this report directory.');
    }
    qaMakeDirectory($reportDir . '/config');
    qaMakeDirectory($reportDir . '/baselines');
    $report = $identity + ['mode' => $options['mode'], 'projectType' => $plain ? 'plain-php' : 'composer', 'startedAt' => date(DATE_ATOM), 'finishedAt' => '', 'status' => 'failed', 'checks' => []];
    $artifacts = [];
    $previousReport = null;
    if ($agent) {
        $report['agent'] = true;
    }
    try {
        // Remove only files explicitly recorded as this project's generated artifacts.
        // Never clear a user's report directory or arbitrary baseline files.
        $previousReport = is_file($reportDir . '/report.json') ? json_decode((string) file_get_contents($reportDir . '/report.json'), true) : null;
        $previousProject = $previousReport['project'] ?? null;
        $previousExecution = $previousReport['executionProject'] ?? $previousProject;
        $matchingProject = isset($identity['executionProject'])
            ? $previousProject === $identity['project'] && $previousExecution === $root
            : is_string($previousProject) && is_string($previousExecution)
                && strcasecmp($previousProject, $root) === 0 && strcasecmp($previousExecution, $root) === 0;
        if (!$matchingProject) {
            $previousReport = null;
        }
        if ($previousReport !== null) {
            foreach (($previousReport['artifacts'] ?? []) as $artifact) {
                $relative = $artifact['path'] ?? '';
                if (!is_string($relative) || preg_match('~^(?:phpunit\.xml|baselines/[a-zA-Z0-9_.-]+\.neon)$~D', $relative) !== 1) {
                    continue;
                }
                $path = $reportDir . '/' . $relative;
                $expectedParent = str_starts_with($relative, 'baselines/') ? $reportDir . '/baselines' : $reportDir;
                $resolvedParent = realpath(dirname($path));
                if ($resolvedParent !== false && strcasecmp(str_replace('\\', '/', $resolvedParent), $expectedParent) === 0 && is_file($path) && !unlink($path)) {
                    throw new RuntimeException('Cannot replace old generated artifact: ' . $path);
                }
            }
        }
        $environment = getenv();
        $environment['QA_TARGET_PATH'] = $target;
        $environment['QA_TOOLS_VENDOR'] = $toolsVendor;
        $environment['QA_PROJECT_VENDOR'] = $vendorDir;
        $environment['QA_PLAIN'] = $plain ? '1' : '0';
        $sourceList = null;
        if ($plain) {
            $sourceManifest = $reportDir . '/config/source-files.json';
            $sourceList = $reportDir . '/config/source-files.txt';
            qaWriteFile($sourceManifest, json_encode($sourceFiles, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            qaWriteFile($sourceList, implode("\n", $sourceFiles) . "\n");
            $environment['QA_SOURCE_MANIFEST'] = $sourceManifest;
        } else {
            unset($environment['QA_SOURCE_MANIFEST']);
        }
        $environment['NO_COLOR'] = '1';
        $environment['PATH'] = dirname($php) . PATH_SEPARATOR . $toolsVendor . '/bin' . PATH_SEPARATOR . ($environment['PATH'] ?? $environment['Path'] ?? '');
        // Keep executable selection consistent for subprocesses on Windows.
        unset($environment['Path']);
        $binary = static fn(string $name): array => [$php, $toolsVendor . '/bin/' . $name];
        $run = static function (string $name, array $command, array $success = [0], ?string $skip = null) use (&$report, $reportDir, $root, $environment, $options): array {
            return qaCheck($report, $name, $command, $reportDir, $root, $environment, (int) $options['timeout'], $success, $skip);
        };
        $fixer = qaFirstFile($root, ['.qa/php-cs-fixer.php', '.php-cs-fixer.php', '.php-cs-fixer.dist.php']) ?? __DIR__ . '/defaults/php-cs-fixer.php';
        $rector = qaFirstFile($root, ['.qa/rector.php', 'rector.php', 'rector.php.dist']) ?? __DIR__ . '/defaults/rector.php';
        $phpcs = qaFirstFile($root, ['.qa/phpcs.xml', '.phpcs.xml', '.phpcs.xml.dist', 'phpcs.xml', 'phpcs.xml.dist']) ?? __DIR__ . '/defaults/' . ($plain ? 'phpcs-plain.xml' : 'phpcs.xml');
        $peck = qaFirstFile($root, ['peck.json', '.qa/peck.json']) ?? __DIR__ . '/defaults/peck.json';
        $phpcsPaths = $plain ? ['--file-list=' . $sourceList] : [$targetAbsolute];
        if (empty($report['agent'])) {
            echo 'QA ' . $options['mode'] . ': ' . $root . PHP_EOL . 'Reports: ' . $reportDir . PHP_EOL;
        }
        if ($plain) {
            if (empty($report['agent'])) {
                echo 'Project type: plain PHP (' . count($sourceFiles) . ' source files)' . PHP_EOL;
            }
        }
        if (in_array($options['mode'], ['fix', 'full'], true)) {
            $run('Rector fix', [...$binary('rector'), 'process', '--no-ansi', '--config=' . $rector]);
            // PHPCBF 1 = all errors fixed; 2 = some remain and must fail fix mode.
            $run('PHPCBF fix', [...$binary('phpcbf'), '--no-colors', '--standard=' . $phpcs, ...$phpcsPaths], [0, 1]);
            $run('PHP CS Fixer fix', [...$binary('php-cs-fixer'), 'fix', '--no-ansi', '--show-progress=none', '--config=' . $fixer]);
        }
        if (in_array($options['mode'], ['check', 'full'], true)) {
            $run('PHP CS Fixer', [...$binary('php-cs-fixer'), 'fix', '--dry-run', '--diff', '--no-ansi', '--show-progress=none', '--config=' . $fixer]);
            $run('PHPCS', [...$binary('phpcs'), '--no-colors', '--standard=' . $phpcs, '--no-cache', ...($agent ? ['--report=json', '-q'] : []), ...$phpcsPaths]);
            $run('Rector', [...$binary('rector'), 'process', '--dry-run', '--no-ansi', '--config=' . $rector]);
            try {
                $projectStan = qaFirstFile($root, ['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon']);
                $stanConfig = qaPhpstanConfig($root, $vendorDir, $toolsVendor, $reportDir, $paths, $projectStan, $plain, $externalSources);
                $stan = $run('PHPStan and ShipMonk rules and dead code', [...$binary('phpstan'), 'analyse', '--configuration=' . $stanConfig, '--no-ansi', '--no-progress', '--memory-limit=1G', ...($agent ? ['--error-format=json'] : ['--error-format=table', '-v'])]);
                $baselineFile = $reportDir . '/baselines/_loader.neon';
                // A completed analysis returns 0 or 1. Crashes/config errors return other codes.
                $baseline = $run('PHPStan baseline export', [...$binary('phpstan'), 'analyse', '--configuration=' . $stanConfig, '--no-ansi', '--no-progress', '--memory-limit=1G', '--generate-baseline=' . $baselineFile, '--allow-empty-baseline'], [0], in_array($stan['exitCode'], [0, 1], true) ? null : 'PHPStan analysis could not complete; baseline export is unavailable.');
                $split = $run('ShipMonk baseline per identifier', [...$binary('split-phpstan-baseline'), $baselineFile], [0], $baseline['status'] === 'passed' ? null : 'PHPStan baseline export did not succeed.');
                if ($split['status'] === 'passed') {
                    foreach (glob($reportDir . '/baselines/*.neon') ?: [] as $file) {
                        $artifacts[] = ['name' => 'PHPStan baseline: ' . basename($file), 'path' => 'baselines/' . basename($file)];
                    }
                }
            } catch (Throwable $exception) {
                qaSetupFailure($report, 'PHPStan configuration', $exception, $reportDir);
            }
            try {
                $requirements = array_merge($composer['require'] ?? [], $composer['require-dev'] ?? []);
                $psalm = qaFirstFile($root, ['psalm.xml', 'psalm.xml.dist', '.qa/psalm.xml']);
                if ($psalm === null) {
                    $psalm = qaPsalmConfig($root, $vendorDir, $reportDir, $paths, !$plain && isset($requirements['symfony/framework-bundle']), $externalSources);
                } elseif ($externalSources !== []) {
                    fwrite(STDERR, 'QA: Psalm uses the project configuration at ' . $psalm . '. Use its <extraFiles> for external symbol discovery.' . PHP_EOL);
                }
                $run('Psalm', [...$binary('psalm'), '--config=' . $psalm, '--no-progress', '--monochrome', '--threads=1', ...($agent ? ['--output-format=json', '--show-info=false'] : [])]);
            } catch (Throwable $exception) {
                qaSetupFailure($report, 'Psalm configuration', $exception, $reportDir);
            }
            $run('ShipMonk Composer dependency analyser', [...$binary('composer-dependency-analyser'), '--composer-json=' . $root . '/composer.json'], [0], $plain ? 'Not applicable in plain PHP mode: no Composer dependencies to analyse.' : null);
            $testConfig = qaFirstFile($root, ['phpunit.xml', 'phpunit.xml.dist', '.phpunit.xml', '.phpunit.xml.dist']);
            $testBinary = qaFirstFile($root, ['bin/phpunit']);
            $testCommand = $testBinary !== null ? [$php, $testBinary] : (is_file($vendorDir . '/bin/phpunit') ? [$php, $vendorDir . '/bin/phpunit'] : $binary('phpunit'));
            if ($testConfig !== null) {
                $testCommand[] = '--configuration=' . $testConfig;
            }
            $testCommand[] = '--colors=never';
            $testCommand[] = '--log-junit=' . $reportDir . '/phpunit.xml';
            $testSkip = $options['skip-tests'] ? 'Skipped by --skip-tests.' : (!$options['with-tests'] && $testConfig === null && $testBinary === null ? 'No PHPUnit configuration or bin/phpunit. Use --with-tests to require tests.' : null);
            $test = $run('PHPUnit', $testCommand, [0], $testSkip);
            if ($test['status'] !== 'skipped' && is_file($reportDir . '/phpunit.xml')) {
                $artifacts[] = ['name' => 'PHPUnit JUnit results', 'path' => 'phpunit.xml'];
            }
            $run('Peck spelling', [$php, __DIR__ . '/peck-check.php', $peck, $targetAbsolute, $reportDir . '/cache/peck'], [0], $options['skip-peck'] ? 'Skipped by --skip-peck.' : null);
        }
    } catch (Throwable $exception) {
        $report['checks'][] = ['name' => 'QA configuration', 'status' => 'failed', 'exitCode' => 2, 'duration' => 0.0, 'command' => [], 'log' => 'qa-configuration.log', 'reason' => $exception->getMessage()];
        qaWriteFile($reportDir . '/qa-configuration.log', $exception->getMessage() . PHP_EOL);
        if (!$agent) {
            fwrite(STDERR, $exception->getMessage() . PHP_EOL);
        }
    } finally {
        $report['finishedAt'] = date(DATE_ATOM);
        $report['artifacts'] = $artifacts;
        $report['status'] = in_array('failed', array_column($report['checks'], 'status'), true) ? 'failed' : 'passed';
        if ($agent) {
            $scope = qaAgentScope($report, $targetAbsolute, $toolsVendor, $vendorDir, [
                $fixer ?? null, $rector ?? null, $phpcs ?? null, $peck ?? null,
                $projectStan ?? null, $stanConfig ?? null, $psalm ?? null, $testConfig ?? null,
            ]);
            $snapshot = qaAgentSave($report, $reportDir, $scope, is_array($previousReport) ? $previousReport : null);
        }
        qaWriteReports($reportDir, $report);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    if ($agent) {
        return qaAgentPrint($report, $snapshot, $options, $reportDir);
    }
    $statuses = array_count_values(array_column($report['checks'], 'status'));
    echo PHP_EOL . 'QA ' . strtoupper($report['status']) . ': ' . ($statuses['passed'] ?? 0) . ' passed, ' . ($statuses['failed'] ?? 0) . ' failed, ' . ($statuses['skipped'] ?? 0) . ' skipped.' . PHP_EOL;
    echo 'Open report: ' . $reportDir . '/report.html' . PHP_EOL;
    return $report['status'] === 'passed' ? 0 : 1;
}

try {
    exit(qaMain(array_slice($argv, 1)));
} catch (Throwable $exception) {
    fwrite(STDERR, 'QA: ' . $exception->getMessage() . PHP_EOL);
    exit(2);
}
