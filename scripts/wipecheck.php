<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../lib/WipeCheck.class.php';

$args = array_slice($argv, 1);
$retryOnly = in_array('--retry-only', $args, true);
$positionalArgs = array_values(array_diff($args, ['--retry-only']));

if (!isset($positionalArgs[0])) {
    echo "Usage: /path/to/php /path/to/wipecheck.php /path/to/.env [--retry-only]\n";
    echo "  --retry-only  Only resend a previously undelivered text (if any); skip the usual checks\n";
    exit(0);
}
$envFullyQualifiedPath = $positionalArgs[0];

$wipeCheck = new WipeCheck($envFullyQualifiedPath);

// Note: textbelt.com's free key will only allow one text message per day (if that!)
if ($retryOnly) {
    $wipeCheck->notify(null);
} else {
    $wipeCheck->notify($wipeCheck->shouldText() ? $wipeCheck->getMessage() : null);
}
