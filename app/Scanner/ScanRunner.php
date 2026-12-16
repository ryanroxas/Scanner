<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Models\Scan;
use App\Models\SiteScanSetting;
use App\Scanner\Checks\CheckCatalog;
use App\Scanner\Code\RepoCloneException;
use App\Scanner\Code\RepoWorkspaceManager;
use App\Scanner\Contracts\Check;
use App\Scanner\Reporting\ScanCompleted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

class ScanRunner
{
    /** SBOM audits that read the repository clone's lockfiles when one exists. */
    private const CLONE_AUDIT_KEYS = ['composer_audit', 'npm_audit'];

    /** @var Check[] */
    private array $checks;

    /**
     * @param  iterable<Check>  $checks
     */
    public function __construct(iterable $checks, private ?RepoWorkspaceManager $workspaces = null)
    {
        $this->checks = is_array($checks) ? $checks : iterator_to_array($checks);
    }

    public function run(SiteTarget $target, Scan $scan): Scan
    {
        $scan->update(['status' => 'running', 'started_at' => now()]);

        $site = $scan->site;
        $profile = $site?->settings;

        // Active probes send crafted requests, so they run only when the site's
        // DNS ownership is verified AND active scanning is explicitly authorised.
        $activeAllowed = (bool) $site?->isVerified() && (bool) $profile?->active_scanning_authorized;

        $hadError = false;
        $counts = [];
        $ran = [];

        // Clone the site's repository only when a code check would run. On a
        // failed clone, every code check that would have run records an Error
        // and is listed in checks_run, so the report diff treats its earlier
        // findings as unknown rather than resolved.
        $workspace = null;
        $skip = [];
        $spec = $this->workspaces !== null ? $site?->repoSpec() : null;
        $codeKeys = $spec !== null ? $this->keysToRun($profile, CheckCatalog::codeKeys()) : [];

        if ($spec !== null && $codeKeys !== []) {
            try {
                $workspace = $this->workspaces->open($spec, $scan->id);
                $target = new SiteTarget($target->siteId, $target->url, $workspace);
            } catch (RepoCloneException $e) {
                $hadError = true;
                Log::warning('Scanner repository clone failed', ['site' => $site->id, 'error' => $e->getMessage()]);
                // SBOM audits would read the clone's lockfiles too; running them
                // against the fallback would falsely "resolve" earlier findings.
                $skip = [...$codeKeys, ...$this->keysToRun($profile, self::CLONE_AUDIT_KEYS)];
                foreach ($skip as $key) {
                    $ran[] = $key;
                    $this->persistRepoUnreachable($target, $scan, $key, $e, $counts);
                }
            }
        }

        try {
            return $this->runChecks($target, $scan, $profile, $activeAllowed, $skip, $hadError, $counts, $ran);
        } finally {
            if ($workspace !== null) {
                $this->workspaces->close($workspace);
            }
        }
    }

    /**
     * @param  string[]  $skip
     * @param  array<string,int>  $counts
     * @param  string[]  $ran
     */
    private function runChecks(SiteTarget $target, Scan $scan, ?SiteScanSetting $profile, bool $activeAllowed, array $skip, bool $hadError, array $counts, array $ran): Scan
    {
        foreach ($this->checks as $check) {
            $key = $check->key();

            if (in_array($key, $skip, true)) {
                continue;
            }

            try {
                // Honour the site's scan profile: a configured profile runs only
                // the checks it lists; no profile runs everything applicable.
                if ($profile !== null && ! $profile->runsCheck($key)) {
                    continue;
                }

                // Gate active probes behind verification + authorisation.
                if (CheckCatalog::isActive($key) && ! $activeAllowed) {
                    continue;
                }

                if (! $check->appliesTo($target)) {
                    continue;
                }

                $ran[] = $key;

                foreach ($check->run($target) as $finding) {
                    $this->persist($target, $scan, $finding);
                    $counts[$finding->severity->value] = ($counts[$finding->severity->value] ?? 0) + 1;
                }
            } catch (ConnectionException $e) {
                // The host never answered, so the check didn't fail -- it never ran.
                // Saying "check X failed" invites the operator to go looking for a
                // problem in X when the real problem is that the store is unreachable.
                $hadError = true;
                Log::warning('Scanner host unreachable', ['check' => $key, 'exception' => $e]);
                $this->persistUnreachable($target, $scan, $key, $e, $counts);
            } catch (Throwable $e) {
                $hadError = true;
                Log::warning('Scanner check failed', ['check' => $key, 'exception' => $e]);
                $this->persistError($target, $scan, $key, $e, $counts);
            }
        }

        $scan->update([
            'status' => $hadError ? 'completed_with_errors' : 'completed',
            'finished_at' => now(),
            'summary_counts' => $counts,
            'checks_run' => array_values(array_unique($ran)),
        ]);

        event(new ScanCompleted($scan));

        return $scan;
    }

    /**
     * @param  array<string,int>  $counts
     */
    private function persistUnreachable(SiteTarget $target, Scan $scan, string $checkKey, Throwable $e, array &$counts): void
    {
        try {
            $this->persist($target, $scan, new FindingData(
                $checkKey,
                Severity::Error,
                "Site unreachable at {$target->url} — {$checkKey} could not run",
                ['url' => $target->url, 'error' => $e->getMessage()],
                'host_unreachable',
            ));
            $counts[Severity::Error->value] = ($counts[Severity::Error->value] ?? 0) + 1;
        } catch (Throwable $inner) {
            Log::error('Failed to persist scanner unreachable finding', ['check' => $checkKey, 'exception' => $inner]);
        }
    }

    /**
     * Those of $candidates that are registered here and that the site's profile
     * allows. Only code keys trigger a clone; SBOM audits never do.
     *
     * @param  string[]  $candidates
     * @return string[]
     */
    private function keysToRun(?SiteScanSetting $profile, array $candidates): array
    {
        $keys = [];

        foreach ($this->checks as $check) {
            $key = $check->key();
            if (in_array($key, $candidates, true) && ($profile === null || $profile->runsCheck($key))) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param  array<string,int>  $counts
     */
    private function persistRepoUnreachable(SiteTarget $target, Scan $scan, string $checkKey, RepoCloneException $e, array &$counts): void
    {
        try {
            $this->persist($target, $scan, new FindingData(
                $checkKey,
                Severity::Error,
                "Repository could not be cloned — {$checkKey} could not run",
                ['error' => $e->getMessage()],
                'repo_unreachable',
            ));
            $counts[Severity::Error->value] = ($counts[Severity::Error->value] ?? 0) + 1;
        } catch (Throwable $inner) {
            Log::error('Failed to persist scanner repository finding', ['check' => $checkKey, 'exception' => $inner]);
        }
    }

    /**
     * @param  array<string,int>  $counts
     */
    private function persistError(SiteTarget $target, Scan $scan, string $checkKey, Throwable $e, array &$counts): void
    {
        try {
            $this->persist($target, $scan, new FindingData(
                $checkKey,
                Severity::Error,
                "Check {$checkKey} failed",
                ['exception' => $e->getMessage()],
                'check_error',
            ));
            $counts[Severity::Error->value] = ($counts[Severity::Error->value] ?? 0) + 1;
        } catch (Throwable $inner) {
            Log::error('Failed to persist scanner error finding', ['check' => $checkKey, 'exception' => $inner]);
        }
    }

    private function persist(SiteTarget $target, Scan $scan, FindingData $f): void
    {
        $scan->findings()->create([
            'site_id' => $target->siteId,
            'check_key' => $f->checkKey,
            'severity' => $f->severity,
            'title' => $f->title,
            'detail' => $f->detail,
            'advisory_id' => $f->advisoryId,
            'fingerprint' => sha1($f->checkKey.'|'.$target->url.'|'.$f->identity),
            'first_seen_at' => now(),
        ]);
    }
}
