<?php
declare(strict_types=1);

/** Agent views are projections of completed runs. They never decide pass/fail. */
function qaAgentOptions(array $options): array
{
    $read = $options['mode'] === 'findings';
    if (!$read && !$options['agent'] && count(array_intersect_key($options, array_flip(['limit', 'offset', 'format', 'tool', 'file', 'rule', 'changes-only']))) > 0) {
        throw new InvalidArgumentException('Use --agent or qa findings for output options.');
    }
    if ($options['agent'] && !$read && $options['mode'] !== 'check') {
        throw new InvalidArgumentException('--agent supports check mode only.');
    }
    $options += ['format' => 'text', 'limit' => '10', 'offset' => '0', 'changes-only' => false];
    if (!in_array($options['format'], ['text', 'json'], true)) {
        throw new InvalidArgumentException('Use --format=text or --format=json.');
    }
    foreach (['limit', 'offset'] as $key) {
        if (!ctype_digit($options[$key]) || strlen($options[$key]) > 9) {
            throw new InvalidArgumentException("Invalid --$key.");
        }
        $options[$key] = (int) $options[$key];
    }
    if ($options['limit'] < 1 || $options['limit'] > 100) {
        throw new InvalidArgumentException('--limit must be 1..100.');
    }
    return $options;
}

function qaAgentJson(array $data): string
{
    return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
}

/** Identify the environment independently of source changes and the requested display. */
function qaAgentScope(array $report, string $target, string $tools, string $vendor, array $configs): string
{
    $root = $report['executionProject'] ?? $report['project'];
    $files = [...$configs, __FILE__, __DIR__ . '/qa.php', __DIR__ . '/phpstan-config.php',
        "$root/composer.json", "$root/composer.lock", "$root/.qa/settings.json",
        "$tools/composer/installed.json", "$vendor/composer/installed.json"];
    $checks = [];
    foreach ($report['checks'] as $check) {
        $checks[] = [$check['name'], $check['command'], $check['status'] === 'skipped' ? $check['reason'] : null];
    }
    $hashes = [];
    foreach ($files as $file) {
        if ($file !== null && is_file($file)) {
            $hashes[$file] = hash_file('sha256', $file);
        }
    }
    $scope = [$root, $target, $report['projectType'], PHP_VERSION, $checks, $hashes];
    if (isset($report['executionProject'])) {
        $scope[] = [$report['project'], $report['sourceContextHash'] ?? null];
    }
    return hash('sha256', serialize($scope));
}

function qaAgentIssue(string $tool, string $file, int $line, string $rule, string $message, string $root): array
{
    $file = str_replace('\\', '/', $file);
    if (str_starts_with($file, $root . '/')) {
        $file = substr($file, strlen($root) + 1);
    }
    $message = trim(preg_replace('/[\x00-\x20]+/', ' ', $message));
    return compact('tool', 'file', 'line', 'rule', 'message');
}

/** Use the tool's machine format when available. Never infer success from an empty parser result. */
function qaAgentDiagnostics(string $tool, string $log, string $root): array
{
    $data = json_decode($log, true);
    if (!is_array($data)) {
        return [];
    }
    $rows = [];
    if ($tool === 'psalm') {
        foreach ($data as $item) {
            if (isset($item['type'], $item['message'], $item['file_name'])) {
                $rows[] = qaAgentIssue($tool, $item['file_name'], (int) ($item['line_from'] ?? 0), $item['type'], $item['message'], $root);
            }
        }
        return $rows;
    }
    foreach ($data['files'] ?? [] as $file => $details) {
        foreach ($details['messages'] ?? [] as $item) {
            $rows[] = qaAgentIssue($tool, (string) $file, (int) ($item['line'] ?? 0),
                $item['identifier'] ?? $item['source'] ?? 'diagnostic', $item['message'], $root);
        }
    }
    return $rows;
}

/** Accept only complete reports with the expected diagnostic exit code. */
function qaAgentTextIssues(string $tool, string $log, int $exit, string $root): array
{
    $rows = [];
    $log = str_replace("\r\n", "\n", $log);
    if ($tool === 'peck-spelling' && $exit === 1 && preg_match('/^(\d+) misspelling\(s\) found\.$/m', $log, $total)) {
        preg_match_all('/^(.+):(\d+): (Misspelling .+)$/m', $log, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $file, $line, $message]) {
            $rows[] = qaAgentIssue($tool, $file, (int) $line, 'spelling', $message, $root);
        }
        return count($rows) === (int) $total[1] ? $rows : [];
    }
    if ($tool !== 'php-cs-fixer' || $exit !== 8 || !preg_match('/^Found (\d+) of \d+ files? that can be fixed/m', $log, $total)) {
        return [];
    }
    preg_match_all('/^ +\d+\) (.+?)\n +-+ begin diff -+\n([\s\S]*?)^ +-+ end diff -+$/m', $log, $matches, PREG_SET_ORDER);
    if (count($matches) !== (int) $total[1]) {
        return [];
    }
    foreach ($matches as [, $file, $diff]) {
        $parts = preg_split('/^@@ -(\d+)(?:,\d+)? [+]\d+(?:,\d+)? @@.*$/m', $diff, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (count($parts) < 3) {
            return [];
        }
        for ($i = 1; $i < count($parts); $i += 2) {
            $line = (int) $parts[$i];
            $body = ltrim($parts[$i + 1], "\n");
            foreach (explode("\n", $body) as $text) {
                if (!str_starts_with($text, ' ')) {
                    break;
                }
                ++$line;
            }
            $issue = qaAgentIssue($tool, $file, $line, 'format', 'Formatting diff in php-cs-fixer.log', $root);
            $issue['patch'] = hash('sha256', $body);
            $rows[] = $issue;
        }
    }
    return $rows;
}

/** Match a multiset, preserving repeated occurrences and tolerating shifted lines. */
function qaAgentCompare(array $rows, ?array $before): array
{
    $key = static fn(array $r): string => qaAgentJson([$r['tool'], $r['file'], $r['rule'], $r['message'], $r['context'] ?? '', $r['patch'] ?? '']);
    $remaining = array_count_values(array_map($key, $before ?? []));
    $counts = ['new' => 0, 'existing' => 0, 'resolved' => 0, 'unknown' => 0];
    foreach ($rows as &$row) {
        $id = $key($row);
        if ($before === null || $row['rule'] === 'tool.failure') {
            $state = 'unknown';
        } elseif (($remaining[$id] ?? 0) > 0) {
            --$remaining[$id];
            $state = 'existing';
        } else {
            $state = 'new';
        }
        $row['state'] = $state;
        ++$counts[$state];
    }
    unset($row);
    $counts['resolved'] = array_sum($remaining);
    return [$rows, $counts];
}

function qaAgentLoad(string $dir, array $report): ?array
{
    $path = $dir . '/findings.json';
    if (!isset($report['findingsHash']) || !is_file($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if ($raw === false || hash('sha256', $raw) !== $report['findingsHash']) {
        return null;
    }
    $saved = json_decode($raw, true);
    return is_array($saved) && ($saved['schema'] ?? null) === 1 ? $saved : null;
}

function qaAgentSave(array &$report, string $dir, string $scope, ?array $previous): array
{
    $rows = [];
    $root = $report['executionProject'] ?? $report['project'];
    $structured = ['phpcs', 'phpstan', 'psalm'];
    $incomplete = [];
    foreach ($report['checks'] as $check) {
        if ($check['status'] !== 'failed') {
            continue;
        }
        $slug = basename($check['log'], '.log');
        $tool = str_starts_with($slug, 'phpstan-and-') ? 'phpstan' : $slug;
        $path = $dir . '/' . $check['log'];
        $log = is_file($path) ? (string) file_get_contents($path) : '';
        $issues = in_array($tool, $structured, true)
            ? qaAgentDiagnostics($tool, $log, $root)
            : qaAgentTextIssues($tool, $log, (int) $check['exitCode'], $root);
        if ($issues === [] || $check['reason'] !== null || ($tool === 'phpstan' && !empty(json_decode($log, true)['errors']))) {
            $incomplete[] = $tool;
            $excerpt = $check['reason'] ?? mb_substr(trim($log), 0, 240);
            $issues[] = qaAgentIssue($tool, '', 0, 'tool.failure', ($excerpt ?: 'See log') . ' [' . $check['log'] . ']', $root);
        }
        foreach ($issues as $issue) {
            $rows[] = $issue;
        }
    }

    // Only read source lines within the project, even for paths reported by plugins.
    $byFile = [];
    foreach ($rows as $i => $row) {
        if ($row['line'] > 0) {
            $byFile[$row['file']][$row['line']][] = $i;
        }
    }
    foreach ($byFile as $file => $lines) {
        $path = realpath($root . '/' . $file);
        if (!$path || !str_starts_with(str_replace('\\', '/', $path), $root . '/') || !is_file($path) || !is_readable($path)) {
            continue;
        }
        $stream = fopen($path, 'r');
        if (!$stream) {
            continue;
        }
        for ($line = 1; $lines && ($text = fgets($stream)) !== false; ++$line) {
            foreach ($lines[$line] ?? [] as $i) {
                $rows[$i]['context'] = hash('sha256', trim($text));
            }
            unset($lines[$line]);
        }
        fclose($stream);
    }
    $last = $previous === null ? null : qaAgentLoad($dir, $previous);
    $compatible = $last !== null && $last['scope'] === $scope;
    // A crash, plain-text failure or unparsed output must never resolve earlier diagnostics.
    $unknown = array_unique([...$incomplete, ...($last['incomplete'] ?? [])]);
    $before = $compatible ? array_filter($last['rows'], static fn($r) => !in_array($r['tool'], $unknown, true)) : null;
    [$rows, $counts] = qaAgentCompare($rows, $before);
    foreach ($rows as &$row) {
        if ($row['state'] !== 'unknown' && in_array($row['tool'], $unknown, true)) {
            --$counts[$row['state']];
            ++$counts['unknown'];
            $row['state'] = 'unknown';
        }
    }
    unset($row);
    $schema = 1;
    $saved = compact('schema', 'scope', 'compatible', 'incomplete', 'counts', 'rows');
    $raw = qaAgentJson($saved);
    qaReportAtomicWrite($dir, 'findings.json', $raw);
    $report['findingsHash'] = hash('sha256', $raw);
    return $saved;
}

function qaAgentPrint(array $report, array $saved, array $options, string $dir): int
{
    $failed = $skipped = [];
    $passed = 0;
    foreach ($report['checks'] as $check) {
        $key = basename($check['log'], '.log');
        switch ($check['status']) {
            case 'failed': $failed[$key] = $check['exitCode']; break;
            case 'skipped': $skipped[$key] = $check['reason']; break;
            case 'passed': ++$passed; break;
        }
    }
    $groups = [];
    foreach ($saved['rows'] as $row) {
        if ($options['changes-only'] && $row['state'] === 'existing') {
            continue;
        }
        foreach (['tool', 'file', 'rule'] as $field) {
            if (isset($options[$field]) && $row[$field] !== $options[$field]) {
                continue 2;
            }
        }
        $id = qaAgentJson([$row['state'], $row['tool'], $row['rule'], $row['message']]);
        $groups[$id] ??= ['state' => $row['state'], 'tool' => $row['tool'], 'rule' => $row['rule'],
            'message' => $row['message'], 'locations' => []];
        $groups[$id]['locations'][] = $row['file'] === '' ? '-' : $row['file'] . ':' . $row['line'];
    }
    $offset = $options['offset'];
    $end = $offset + $options['limit'];
    $total = 0;
    $issues = [];
    foreach ($groups as $group) {
        $count = count($group['locations']);
        if ($total < $end && $total + $count > $offset) {
            $start = max(0, $offset - $total);
            $group['count'] = $count;
            $group['locations'] = array_slice($group['locations'], $start, $end - $total - $start);
            if ($options['mode'] !== 'findings' && mb_strlen($group['message']) > 300) {
                $group['message'] = mb_substr($group['message'], 0, 300) . '…';
            }
            $issues[] = $group;
        }
        $total += $count;
    }
    $remaining = max(0, $total - $end);
    $status = $report['status'];
    $exit = $status === 'passed' ? 0 : 1;
    $summary = compact('status', 'exit', 'passed', 'failed', 'skipped');
    $summary['report'] = $dir . '/report.json';
    $summary['comparison'] = $saved['compatible'] ? 'previous' : 'unavailable';
    $summary['counts'] = $saved['counts'];
    if ($options['format'] === 'json') {
        echo qaAgentJson($summary + compact('issues', 'total', 'offset', 'remaining')) . PHP_EOL;
        return $exit;
    }
    printf("QA %s exit=%d passed=%d failed=%d skipped=%d\n", strtoupper($status), $exit, $passed, count($failed), count($skipped));
    foreach ($failed as $name => $code) {
        echo "FAIL $name exit=$code log=$name.log\n";
    }
    foreach ($skipped as $name => $reason) {
        echo "SKIP $name $reason\n";
    }
    if ($saved['compatible'] || $options['changes-only'] || $saved['rows']) {
        echo 'comparison=' . $summary['comparison'];
        foreach ($saved['counts'] as $key => $count) {
            echo " $key=$count";
        }
        echo PHP_EOL;
    }
    foreach ($issues as $group) {
        printf("%s %s %s x%d %s %s\n", $group['state'], $group['tool'], $group['rule'], $group['count'],
            implode(',', $group['locations']), $group['message']);
    }
    if ($remaining || $offset || $options['mode'] === 'findings') {
        echo "matched=$total offset=$offset remaining=$remaining\n";
    }
    echo 'REPORT ' . $summary['report'] . PHP_EOL;
    return $exit;
}

function qaAgentRead(string $root, string $dir, array $options, ?string $project = null): int
{
    $dir = str_replace('\\', '/', realpath($dir) ?: $dir);
    $path = $dir . '/report.json';
    $lock = is_file($dir . '/.qa-run.lock') ? fopen($dir . '/.qa-run.lock', 'r') : false;
    if (!$lock || !flock($lock, LOCK_SH | LOCK_NB)) {
        throw new RuntimeException('No completed QA run or report directory busy.');
    }
    try {
        $report = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $reportProject = $report['project'] ?? null;
        if ($reportProject !== ($project ?? $root) || ($report['executionProject'] ?? $reportProject) !== $root
            || empty($report['finishedAt']) || !($saved = qaAgentLoad($dir, $report))) {
            throw new RuntimeException('No matching agent snapshot. Run qa check --agent first.');
        }
        return qaAgentPrint($report, $saved, $options, $dir);
    } finally {
        fclose($lock);
    }
}
