<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Scanner\Advisories\Osv\HttpOsvRecordSource;
use App\Scanner\Advisories\Osv\OsvRecordSource;
use App\Scanner\Advisories\Osv\OsvSource;
use App\Scanner\Checks\Accessibility\FormLabelCheck;
use App\Scanner\Checks\Accessibility\HeadingStructureCheck;
use App\Scanner\Checks\Accessibility\HtmlLangCheck;
use App\Scanner\Checks\Accessibility\ImageAltCheck;
use App\Scanner\Checks\Accessibility\LinkTextCheck;
use App\Scanner\Checks\BestPractice\CharsetCheck;
use App\Scanner\Checks\BestPractice\DoctypeCheck;
use App\Scanner\Checks\BestPractice\FaviconCheck;
use App\Scanner\Checks\BestPractice\HttpsRedirectCheck;
use App\Scanner\Checks\BestPractice\ViewportMetaCheck;
use App\Scanner\Checks\Code\CodeDependenciesCheck;
use App\Scanner\Checks\Code\CodeMisconfigCheck;
use App\Scanner\Checks\Code\CodeSecretsCheck;
use App\Scanner\Checks\ComposerAuditCheck;
use App\Scanner\Checks\CookieFlagsCheck;
use App\Scanner\Checks\CorsConfigCheck;
use App\Scanner\Checks\DirectoryListingCheck;
use App\Scanner\Checks\DnsCaaCheck;
use App\Scanner\Checks\DnsEmailAuthCheck;
use App\Scanner\Checks\ExposedPathsCheck;
use App\Scanner\Checks\MixedContentCheck;
use App\Scanner\Checks\NpmAuditCheck;
use App\Scanner\Checks\OpenRedirectCheck;
use App\Scanner\Checks\PaymentPageCheck;
use App\Scanner\Checks\Performance\CachingHeadersCheck;
use App\Scanner\Checks\Performance\DomSizeCheck;
use App\Scanner\Checks\Performance\PageWeightCheck;
use App\Scanner\Checks\Performance\RenderBlockingCheck;
use App\Scanner\Checks\ReflectedXssProbeCheck;
use App\Scanner\Checks\SecurityHeadersCheck;
use App\Scanner\Checks\SecurityTxtCheck;
use App\Scanner\Checks\SensitivePathProbeCheck;
use App\Scanner\Checks\Seo\SeoCanonicalCheck;
use App\Scanner\Checks\Seo\SeoIndexabilityCheck;
use App\Scanner\Checks\Seo\SeoMetaDescriptionCheck;
use App\Scanner\Checks\Seo\SeoSitemapCheck;
use App\Scanner\Checks\Seo\SeoSocialCheck;
use App\Scanner\Checks\Seo\SeoTitleCheck;
use App\Scanner\Checks\ServerBannerCheck;
use App\Scanner\Checks\SubresourceIntegrityCheck;
use App\Scanner\Checks\TlsConfigCheck;
use App\Scanner\Code\GitCommandBuilder;
use App\Scanner\Code\GitRepoCloner;
use App\Scanner\Code\ProcessTrivyScanner;
use App\Scanner\Code\RepoCloner;
use App\Scanner\Code\RepoWorkspaceManager;
use App\Scanner\Code\TrivyScanner;
use App\Scanner\Dns\DnsResolver;
use App\Scanner\Dns\SystemDnsResolver;
use App\Scanner\Reporting\ScanCompleted;
use App\Scanner\Reporting\SendScanReport;
use App\Scanner\Sbom\ComposerLockParser;
use App\Scanner\Sbom\FilesystemManifestProvider;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Sbom\PackageLockParser;
use App\Scanner\Sbom\RepoManifestProvider;
use App\Scanner\Scheduling\OutboundRateLimiter;
use App\Scanner\Tls\CertificateFetcher;
use App\Scanner\Tls\SocketCertificateFetcher;
use App\Scanner\Verification\DnsTxtLookup;
use App\Scanner\Verification\SystemDnsTxtLookup;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class ScannerServiceProvider extends ServiceProvider
{
    /** Every Check implementation registered with the scanner. */
    private const CHECKS = [
        TlsConfigCheck::class,
        SecurityHeadersCheck::class,
        CookieFlagsCheck::class,
        CorsConfigCheck::class,
        ServerBannerCheck::class,
        MixedContentCheck::class,
        SubresourceIntegrityCheck::class,
        SecurityTxtCheck::class,
        ExposedPathsCheck::class,
        DirectoryListingCheck::class,
        DnsEmailAuthCheck::class,
        DnsCaaCheck::class,
        ComposerAuditCheck::class,
        NpmAuditCheck::class,
        CodeDependenciesCheck::class,
        CodeSecretsCheck::class,
        CodeMisconfigCheck::class,
        PaymentPageCheck::class,
        // Active probes — gated behind verification + per-site authorisation.
        OpenRedirectCheck::class,
        ReflectedXssProbeCheck::class,
        SensitivePathProbeCheck::class,
        // SEO / discoverability (non-security site-health checks).
        SeoTitleCheck::class,
        SeoMetaDescriptionCheck::class,
        SeoCanonicalCheck::class,
        SeoSocialCheck::class,
        SeoIndexabilityCheck::class,
        SeoSitemapCheck::class,
        // Accessibility (non-security site-health checks).
        ImageAltCheck::class,
        HtmlLangCheck::class,
        LinkTextCheck::class,
        FormLabelCheck::class,
        HeadingStructureCheck::class,
        // Performance (non-security site-health checks).
        PageWeightCheck::class,
        DomSizeCheck::class,
        RenderBlockingCheck::class,
        CachingHeadersCheck::class,
        // Best practices / reliability (non-security site-health checks).
        HttpsRedirectCheck::class,
        ViewportMetaCheck::class,
        CharsetCheck::class,
        DoctypeCheck::class,
        FaviconCheck::class,
    ];

    public function register(): void
    {
        $this->app->bind(CertificateFetcher::class, SocketCertificateFetcher::class);
        $this->app->bind(DnsTxtLookup::class, SystemDnsTxtLookup::class);
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);

        $this->app->tag(self::CHECKS, 'scanner.checks');

        $this->app->bind(ScanRunner::class, function ($app) {
            return new ScanRunner($app->tagged('scanner.checks'), $app->make(RepoWorkspaceManager::class));
        });

        // Advisory ingest.
        $this->app->bind(OsvRecordSource::class, HttpOsvRecordSource::class);
        $this->app->tag([OsvSource::class], 'scanner.advisory_sources');

        // SBOM manifest source.
        // A scan with a repository clone reads the clone's root lockfiles; otherwise
        // (or when the clone has none) the staged per-site manifest is used.
        $this->app->bind(ManifestProvider::class, fn () => new RepoManifestProvider(
            new FilesystemManifestProvider(
                new ComposerLockParser,
                new PackageLockParser,
                config('scanner.manifest_path'),
            ),
            new ComposerLockParser,
            new PackageLockParser,
        ));

        // Repository code scanning: clone layer.
        $this->app->bind(RepoCloner::class, fn () => new GitRepoCloner(
            new GitCommandBuilder((string) config('scanner.repo.git_binary')),
            (int) config('scanner.repo.clone_timeout'),
        ));
        $this->app->bind(RepoWorkspaceManager::class, fn ($app) => new RepoWorkspaceManager(
            $app->make(RepoCloner::class),
            (string) config('scanner.repo.workspace_path'),
            (int) config('scanner.repo.max_mb'),
            (int) config('scanner.scan_lock_seconds'),
        ));

        // Repository code scanning: Trivy runner.
        $this->app->bind(TrivyScanner::class, fn () => new ProcessTrivyScanner(
            (string) config('scanner.trivy.binary'),
            (int) config('scanner.trivy.timeout'),
            (string) config('scanner.trivy.cache_dir'),
        ));

        // Outbound throttle: inject the rate limiter into the Prober used by checks.
        $this->app->bind(Prober::class, fn () => new Prober(new OutboundRateLimiter(
            (int) config('scanner.rate_limit.per_host_per_minute'),
            (int) config('scanner.rate_limit.max_wait_ms') * 1000,
        )));
    }

    public function boot(): void
    {
        Event::listen(ScanCompleted::class, SendScanReport::class);
    }
}
