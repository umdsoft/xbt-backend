<?php

declare(strict_types=1);

namespace App\Domains\It\Providers;

use App\Domains\It\Models\AuditEntry;
use App\Domains\It\Models\Company;
use App\Domains\It\Models\EducationCenter;
use App\Domains\It\Models\Event;
use App\Domains\It\Models\Fact;
use App\Domains\It\Models\Faq;
use App\Domains\It\Models\Lead;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Models\NewsPost;
use App\Domains\It\Models\Page;
use App\Domains\It\Models\Partner;
use App\Domains\It\Models\Project;
use App\Domains\It\Models\Resident;
use App\Domains\It\Models\Section;
use App\Domains\It\Models\Setting;
use App\Domains\It\Models\Startup;
use App\Domains\It\Policies\AuditEntryPolicy;
use App\Domains\It\Policies\ContentPolicy;
use App\Domains\It\Policies\LeadPolicy;
use App\Domains\It\Policies\SettingPolicy;
use App\Domains\It\Services\ContentChangeNotifier;
use App\Domains\It\Support\ClientIp;
use App\Domains\It\Support\IpHasher;
use App\Domains\It\Support\ItAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * IT portal wiring: access map, CMS upload disk and the public rate limiters.
 * Routes: routes/api/it.php. CMS panel: ItPanelProvider.
 */
final class ItServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per request/job memo of roles (scoped: never leaks between requests).
        $this->app->scoped(ItAccess::class);
        // Holds the "quietly" (bulk import) state, so it must be shared.
        $this->app->singleton(ContentChangeNotifier::class);

        // CMS uploads: storage/app/public/it -> {APP_URL}/storage/it (needs `storage:link`).
        $this->app['config']->set('filesystems.disks.it_public', [
            'driver' => 'local',
            'root' => config('it.media.root', storage_path('app/public/it')),
            'url' => config('it.media.url'),
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ]);
    }

    /** @var array<class-string, class-string> */
    private const POLICIES = [
        Page::class => ContentPolicy::class,
        Section::class => ContentPolicy::class,
        Fact::class => ContentPolicy::class,
        Resident::class => ContentPolicy::class,
        Partner::class => ContentPolicy::class,
        EducationCenter::class => ContentPolicy::class,
        Startup::class => ContentPolicy::class,
        Company::class => ContentPolicy::class,
        Project::class => ContentPolicy::class,
        Event::class => ContentPolicy::class,
        NewsPost::class => ContentPolicy::class,
        Faq::class => ContentPolicy::class,
        MediaAsset::class => ContentPolicy::class,
        Lead::class => LeadPolicy::class,
        Setting::class => SettingPolicy::class,
        AuditEntry::class => AuditEntryPolicy::class,
    ];

    public function boot(): void
    {
        foreach (self::POLICIES as $model => $policy) {
            Gate::policy($model, $policy);
        }

        RateLimiter::for('it-public', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('it.public.per_minute', 120),
        )->by('it-public:'.IpHasher::hash(ClientIp::of($request))));

        RateLimiter::for('it-leads', static function (Request $request): array {
            $ip = IpHasher::hash(ClientIp::of($request));
            $limits = [
                Limit::perMinute((int) config('it.leads.per_minute_ip', 5))->by('it-leads:min:'.$ip),
                Limit::perDay((int) config('it.leads.per_day_ip', 20))->by('it-leads:day:'.$ip),
            ];

            $email = $request->input('email');
            if (is_string($email) && trim($email) !== '') {
                $limits[] = Limit::perDay((int) config('it.leads.per_day_email', 3))
                    ->by('it-leads:email:'.hash('sha256', strtolower(trim($email))));
            }

            return $limits;
        });
    }
}
