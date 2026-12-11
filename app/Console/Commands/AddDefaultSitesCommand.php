<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The owner's starter list of job sources (2026-12-10). Idempotent: a
 * site whose URL already exists is left alone, so edits made on the
 * Sites page survive a rerun. Per-company boards (Greenhouse, Lever,
 * Ashby) aren't here: they're added one company at a time.
 */
#[Signature('magpie:add-default-sites')]
#[Description('Add the starter job sources (feeds, APIs, Chrome search pages) that are not there yet')]
final class AddDefaultSitesCommand extends Command
{
    private const BUILT_IN_JOB = '#^https://(www\.)?builtin(chicago)?\.(com|org)/job/#';

    /**
     * @return array<int, array{name: string, url: string, driver: string, config: array<string, string>}>
     */
    public static function sites(): array
    {
        return [
            ['name' => 'LaraJobs', 'url' => 'https://larajobs.com/feed', 'driver' => 'rss', 'config' => ['adapter' => 'larajobs']],
            ['name' => 'We Work Remotely: back-end', 'url' => 'https://weworkremotely.com/categories/remote-back-end-programming-jobs.rss', 'driver' => 'rss', 'config' => ['adapter' => 'we_work_remotely']],
            ['name' => 'We Work Remotely: full-stack', 'url' => 'https://weworkremotely.com/categories/remote-full-stack-programming-jobs.rss', 'driver' => 'rss', 'config' => ['adapter' => 'we_work_remotely']],
            ['name' => 'Remote OK: PHP', 'url' => 'https://remoteok.com/api?tag=php', 'driver' => 'api', 'config' => ['adapter' => 'remote_ok']],
            ['name' => 'Remotive: software dev', 'url' => 'https://remotive.com/api/remote-jobs?category=software-dev', 'driver' => 'api', 'config' => ['adapter' => 'remotive']],
            ['name' => 'Himalayas: Laravel', 'url' => 'https://himalayas.app/jobs/api/search?q=laravel', 'driver' => 'api', 'config' => ['adapter' => 'himalayas']],
            ['name' => 'Himalayas: PHP', 'url' => 'https://himalayas.app/jobs/api/search?q=php', 'driver' => 'api', 'config' => ['adapter' => 'himalayas']],
            ['name' => 'Jobicy: Laravel', 'url' => 'https://jobicy.com/api/jobs?count=50&tag=laravel', 'driver' => 'api', 'config' => ['adapter' => 'jobicy']],
            ['name' => 'Jobicy: PHP', 'url' => 'https://jobicy.com/api/jobs?count=50&tag=php', 'driver' => 'api', 'config' => ['adapter' => 'jobicy']],
            ['name' => 'Hacker News: Who is hiring?', 'url' => 'https://hn.algolia.com/api/v1/search_by_date?tags=story,author_whoishiring&hitsPerPage=10', 'driver' => 'api', 'config' => ['adapter' => 'hn_who_is_hiring']],
            ['name' => 'Built In: remote Laravel', 'url' => 'https://builtin.com/jobs/remote?search=laravel', 'driver' => 'browser', 'config' => ['link_pattern' => self::BUILT_IN_JOB]],
            ['name' => 'Built In: remote PHP', 'url' => 'https://builtin.com/jobs/remote?search=php', 'driver' => 'browser', 'config' => ['link_pattern' => self::BUILT_IN_JOB]],
            ['name' => 'Built In Chicago: Laravel', 'url' => 'https://www.builtinchicago.org/jobs?search=laravel', 'driver' => 'browser', 'config' => ['link_pattern' => self::BUILT_IN_JOB]],
            ['name' => 'Built In Chicago: PHP', 'url' => 'https://www.builtinchicago.org/jobs?search=php', 'driver' => 'browser', 'config' => ['link_pattern' => self::BUILT_IN_JOB]],
            ['name' => 'FlexJobs: Laravel', 'url' => 'https://www.flexjobs.com/search?searchkeyword=laravel', 'driver' => 'browser', 'config' => ['link_pattern' => '#^https://www\.flexjobs\.com/(publicjobs/|HostedJob)#i']],
            ['name' => 'FlexJobs: PHP', 'url' => 'https://www.flexjobs.com/search?searchkeyword=php', 'driver' => 'browser', 'config' => ['link_pattern' => '#^https://www\.flexjobs\.com/(publicjobs/|HostedJob)#i']],
            ['name' => 'Jobright: recommended', 'url' => 'https://jobright.ai/jobs/recommend', 'driver' => 'browser', 'config' => ['link_pattern' => '#^https://jobright\.ai/jobs/info/#', 'text_pattern' => '/^(?<company>.+?) · (?:just now|.*?\bago) (?<title>.+)$/u']],
            ['name' => 'Welcome to the Jungle: Laravel', 'url' => 'https://www.welcometothejungle.com/en/jobs?query=laravel', 'driver' => 'browser', 'config' => ['link_pattern' => '#^https://www\.welcometothejungle\.com/[a-z]{2}/companies/[^/]+/jobs/#']],
        ];
    }

    public function handle(): int
    {
        $user = User::admin();

        if ($user === null) {
            $this->error('No admin user yet.');

            return self::FAILURE;
        }

        $added = 0;

        foreach (self::sites() as $definition) {
            if (Site::where('user_id', $user->id)->where('url', $definition['url'])->exists()) {
                $this->line("exists  {$definition['name']}");

                continue;
            }

            Site::create([...$definition, 'user_id' => $user->id, 'enabled' => true]);
            $this->info("added   {$definition['name']}");
            $added++;
        }

        $this->info("{$added} site(s) added.");

        return self::SUCCESS;
    }
}
