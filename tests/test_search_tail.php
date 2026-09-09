#!/usr/bin/env php
<?php

/**
 * Test the search --tail follow-mode plumbing.
 *
 * The poll loop itself is time/sync-driven and not unit-tested here; this
 * covers the two pure pieces it relies on:
 *  - parseTailInterval: absent -> 0 (off), bare --tail -> 2s, --tail=N -> N,
 *  - DisplayService::streamBatch: renders a substituted Drupal line per entry
 *    with NO drill-down footer (which would otherwise repeat every poll).
 */

require_once __DIR__ . '/../vendor/autoload.php';

use SolarWinds\Commands\SearchCommand;
use SolarWinds\Services\ConfigurationService;
use SolarWinds\Services\DisplayService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

$failures = 0;
$assert = function(string $name, bool $cond, string $detail = '') use (&$failures): void {
  echo ($cond ? "✅ PASS: " : "❌ FAIL: ") . $name . "\n";
  if ($detail !== '') {
    echo "   $detail\n";
  }
  if (!$cond) {
    $failures++;
  }
};

$command = new class extends SearchCommand {
  /**
   * Build the command with only the configuration service it needs here.
   */
  public function __construct() {
    $this->config = new ConfigurationService();
    Command::__construct();
  }

  /**
   * Expose the protected interval parser to the test.
   */
  public function exposeParseTailInterval(InputInterface $input): int {
    return $this->parseTailInterval($input);
  }
};

$definition = $command->getDefinition();

// Test 1: interval parsing across the three cases.
echo "=== Test 1: --tail interval parsing ===\n";
$assert(
  'absent --tail -> 0 (off)',
  $command->exposeParseTailInterval(new ArrayInput([], $definition)) === 0
);
$assert(
  'bare --tail -> 2s default',
  $command->exposeParseTailInterval(new ArrayInput(['--tail' => NULL], $definition)) === 2
);
$assert(
  '--tail=3 -> 3s',
  $command->exposeParseTailInterval(new ArrayInput(['--tail' => '3'], $definition)) === 3
);
echo "\n";

// Test 2: streamBatch renders substituted lines with no footer.
echo "=== Test 2: streamBatch is footer-less ===\n";
$display = new DisplayService($command->config ?? new ConfigurationService());
$logs = [
  [
    'id' => '7',
    'time' => 1786000000,
    'log_severity' => 'Info',
    'message' => 'Completed import of @bundle in @elapsed s',
    'data' => json_encode(['variables' => ['@bundle' => 'meeting', '@elapsed' => '1.9']]),
  ],
];
$buffer = new BufferedOutput();
$io = new SymfonyStyle(new ArrayInput([]), $buffer);
$display->streamBatch($logs, ['drupal' => TRUE], $io);
$out = $buffer->fetch();
$assert(
  'batch substitutes the message and shows the id',
  strpos($out, 'Completed import of meeting in 1.9 s') !== FALSE && strpos($out, '7') !== FALSE,
  'output=' . trim($out)
);
$assert(
  'batch prints NO drill-down footer',
  strpos($out, 'Detail:') === FALSE,
  'output=' . trim($out)
);
echo "\n";

echo "=== search --tail tests complete ===\n";
exit($failures === 0 ? 0 : 1);
