<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Tests\Fixtures;

require_once __DIR__ . '/../Support/FailedJobsFixture.php';

trait PreparesFailedJobsTable
{
    public function beginDatabaseTransaction(): void
    {
        \frontendOptimizerEnsureFailedJobsTable();

        parent::beginDatabaseTransaction();
    }
}
