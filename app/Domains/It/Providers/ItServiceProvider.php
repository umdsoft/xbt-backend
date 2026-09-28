<?php

declare(strict_types=1);

namespace App\Domains\It\Providers;

use App\Domains\It\Services\ContentChangeNotifier;
use App\Domains\It\Support\IpHasher;
use App\Domains\It\Support\ItAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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

    public function boot(): void
    {
        RateLimiter::for('it-public', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('it.public.per_minute', 120),
        )->by('it-public:'.IpHasher::hash($request->ip())));

        RateLimiter::for('it-leads', static function (Request $request): array {
            $ip = IpHasher::hash($request->ip());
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
