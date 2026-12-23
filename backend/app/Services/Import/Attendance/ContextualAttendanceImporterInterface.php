<?php

namespace App\Services\Import\Attendance;

use App\Models\Tenant;

interface ContextualAttendanceImporterInterface
{
    /**
     * Context key: lates | days_off | vacations | unjustified_absences.
     */
    public function context(): string;

    /**
     * Execute preview (dryRun = true) or actual import (dryRun = false).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function execute(string $filePath, Tenant $tenant, bool $dryRun = true, array $options = []): array;
}
