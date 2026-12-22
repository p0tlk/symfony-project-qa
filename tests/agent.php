<?php
declare(strict_types=1);

require __DIR__ . '/../runtime/report.php';
require __DIR__ . '/../runtime/agent.php';

function verifyAgent(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

$dir = str_replace('\\', '/', sys_get_temp_dir()) . '/qa-agent-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    $msg = ['message' => 'Expected int', 'identifier' => 'return.type', 'line' => 1];
    $log = static fn(array $messages) => qaAgentJson(['files' => [$dir . '/a.php' => ['messages' => $messages]]]);
    $check = ['name' => 'PHPStan', 'status' => 'failed', 'exitCode' => 1, 'log' => 'phpstan.log', 'reason' => null];
    $report = ['project' => $dir, 'status' => 'failed', 'checks' => [$check], 'finishedAt' => 'done'];
    file_put_contents($dir . '/a.php', "return 1;\nreturn 1;\n");
    file_put_contents($dir . '/phpstan.log', $log([$msg, ['line' => 2] + $msg]));
    $first = qaAgentSave($report, $dir, 'scope', null);
    verifyAgent($first['counts']['unknown'] === 2, 'missing history');
    $opts = qaAgentOptions(['mode' => 'check', 'agent' => true, 'format' => 'json', 'limit' => '1']);
    ob_start();
    $exit = qaAgentPrint($report, $first, $opts, $dir);
    $view = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    verifyAgent($exit === 1 && $view['remaining'] === 1 && $view['issues'][0]['count'] === 2, 'grouping and limit');
    verifyAgent($view['issues'][0]['locations'] === ['a.php:1'], 'relative location');
    $prev = $report;
    file_put_contents($dir . '/phpstan.log', $log([['line' => 2] + $msg, ['message' => 'Different'] + $msg]));
    $next = qaAgentSave($report, $dir, 'scope', $prev);
    verifyAgent($next['counts'] === ['new' => 1, 'existing' => 1, 'resolved' => 1, 'unknown' => 0], 'multiset diff');
    ob_start();
    qaAgentPrint($report, $next, ['changes-only' => true, 'tool' => 'phpstan', 'rule' => 'return.type', 'file' => 'a.php'] + $opts, $dir);
    $view = json_decode(ob_get_clean(), true);
    verifyAgent($view['total'] === 1 && $view['issues'][0]['message'] === 'Different', 'changes and filters');
    $prev = $report;
    $reset = qaAgentSave($report, $dir, 'other', $prev);
    verifyAgent(!$reset['compatible'] && $reset['counts']['unknown'] === 2, 'changed scope');
    $prev = $report;
    file_put_contents($dir . '/phpstan.log', 'tool crashed');
    $fallback = qaAgentSave($report, $dir, 'other', $prev);
    verifyAgent($fallback['counts']['resolved'] === 0 && $fallback['counts']['unknown'] === 1, 'crash fallback');
    file_put_contents($dir . '/findings.json', '{}');
    verifyAgent(qaAgentLoad($dir, $report) === null, 'mismatched report');
    verifyAgent(qaAgentDiagnostics('psalm', '[{"type":"Bad","file_name":"a.php","message":"bad"}]', $dir)[0]['rule'] === 'Bad', 'Psalm');
    verifyAgent(qaAgentDiagnostics('phpcs', $log([['source' => 'Sniff', 'message' => 'bad']]), $dir)[0]['rule'] === 'Sniff', 'PHPCS');
    echo "Agent tests passed.\n";
} finally {
    foreach (glob($dir . '/*') as $path) {
        unlink($path);
    }
    rmdir($dir);
}
