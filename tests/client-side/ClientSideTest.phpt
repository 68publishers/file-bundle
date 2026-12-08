<?php

declare(strict_types=1);

namespace SixtyEightPublishers\FileBundle\Tests\ClientSide;

use Tester\Assert;
use Tester\Environment;

require __DIR__ . '/../bootstrap.php';

# the tests of the client-side scripts run with the built-in test runner of Node.js
exec('node --version 2>&1', $output, $code);

if (0 !== $code) {
	Environment::skip('Node.js is not available.');
}

$output = [];
exec('node --test ' . escapeshellarg(__DIR__ . '/dropzone-extensions.test.js') . ' 2>&1', $output, $code);

Assert::same(0, $code, implode("\n", $output));
