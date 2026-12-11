<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Browser\ApplicationScoutException;
use App\Contracts\ApplicationScout;

class FakeApplicationScout implements ApplicationScout
{
    /** @var array<int, array{url: string, profile: array<string, string>, resume: ?string, resume_name: ?string}> */
    public array $calls = [];

    /**
     * @param  array<string, mixed>|null  $result
     */
    public function __construct(
        public ?array $result = null,
        public ?ApplicationScoutException $throw = null,
    ) {}

    public function scout(string $url, array $profile, ?string $resumeBytes, ?string $resumeName): array
    {
        $this->calls[] = ['url' => $url, 'profile' => $profile, 'resume' => $resumeBytes, 'resume_name' => $resumeName];

        if ($this->throw !== null) {
            throw $this->throw;
        }

        return array_replace([
            'url' => $url,
            'final_url' => $url,
            'steps' => [],
            'filled' => [],
            'stopped' => 'One-page form: every question is shown; nothing was filled in.',
            'possibly_submitted' => false,
        ], $this->result ?? []);
    }
}
