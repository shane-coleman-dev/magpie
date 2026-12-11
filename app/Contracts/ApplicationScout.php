<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Browser\ApplicationScoutException;

/**
 * Walks a job's application form in the shared Chrome VM and reports its
 * questions. The VM side (apply-scout) enforces the owner's limits: it
 * may type only identity fields and upload the resume, may click only
 * Apply openers and Next/Continue, never submits, never types a password.
 */
interface ApplicationScout
{
    /**
     * @param  array<string, string>  $profile  identity fields (first_name, last_name, full_name, email, phone, linkedin, website, location)
     * @return array{url: string, final_url: ?string, steps: array<int, array{step: int, url: string, questions: array<int, array{label: string, type: string, required: bool, options: array<int, string>}>}>, filled: array<int, string>, stopped: ?string, possibly_submitted: bool}
     *
     * @throws ApplicationScoutException
     */
    public function scout(string $url, array $profile, ?string $resumeBytes, ?string $resumeName): array;
}
