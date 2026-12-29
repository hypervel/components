<?php

declare(strict_types=1);

use Algolia\AlgoliaSearch\Api\SearchClient;
use Hypervel\Foundation\Testing\AlgoliaIndexCleanup;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('ALGOLIA_TEST_PREFIX') !== 'hypervel_ci') {
    throw new RuntimeException('Only the Algolia CI job can clean up abandoned indexes.');
}

$client = SearchClient::create(getenv('ALGOLIA_APP_ID'), getenv('ALGOLIA_SECRET'));
$cutoff = time() - 3600;
AlgoliaIndexCleanup::delete($client, static function (string $name) use ($cutoff): bool {
    return preg_match('/^hypervel_ci_([0-9]{10})_[0-9a-f]{16}_./', $name, $matches) === 1
        && (int) $matches[1] < $cutoff;
});
