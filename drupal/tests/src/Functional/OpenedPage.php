<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Janalis\Collaborate\Draft\DraftAccess;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A shared form's page an editor has open.
 *
 * @phpstan-import-type SignedScope from DraftAccess
 */
final readonly class OpenedPage
{
    /** @param SignedScope $scope what its grant signs */
    public function __construct(
        public Crawler $crawler,
        public string $grant,
        public array $scope,
    ) {}
}
