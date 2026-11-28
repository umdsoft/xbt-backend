<?php

use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineSchedule;
use App\Console\Commands\PruneInteriorPhotos;
use App\Domains\Advisor\Outreach\Console\ArchiveBlockedCountriesCommand;
use App\Domains\Advisor\Outreach\Console\ContactsTidyCommand;
use App\Domains\Advisor\Outreach\Console\PollInboxCommand;
use App\Domains\Advisor\Outreach\Console\PreviewLettersCommand;
use App\Domains\Advisor\Outreach\Console\ReconcileUndeliveredCommand;
use App\Domains\Advisor\Outreach\Console\RunPipelineCommand;
use App\Domains\Advisor\Outreach\Console\SanctionsHoldCommand;
use App\Domains\Advisor\Outreach\Console\SanctionsPreviewCommand;
use App\Domains\Advisor\Outreach\Console\SanctionsRefreshCommand;
use App\Domains\Advisor\Outreach\Console\SendDueLettersCommand;
use App\Domains\Advisor\Outreach\Console\SendPreflightCommand;
use App\Domains\It\Console\Commands\MakeItUserCommand;
use App\Domains\It\Console\Commands\SeedContentCommand;
use App\Console\Commands\ReanalyzeStuckObservations;
use App\Domains\Ayollar\Console\Commands\MakeAyollarUserCommand;
use App\Domains\Ayollar\Console\Commands\PurgeAyollarDataCommand;
use App\Domains\Ayollar\Console\Commands\RecalculateBalancesCommand;
use App\Domains\Ayollar\Console\Commands\SeedAyollarDemoCommand;
use App\Domains\Hr\Console\Commands\IdCardIssuerCommand;
use App\Domains\Mahalla\Console\Commands\AddMahallaAliasCommand;
use App\Domains\Mahalla\Console\Commands\CyrillicizeMahallaNamesCommand;
use App\Domains\Mahalla\Console\Commands\ImportMahallaIndicatorsCommand;
use App\Domains\Mahalla\Console\Commands\RenameMahallaCommand;
use App\Domains\Mahalla\Console\Commands\ImportNonResidentialCommand;
use App\Domains\Mahalla\Console\Commands\MakeViewerCommand;
use App\Domains\Qurilish\Console\Commands\ImportQurilishCommand;
use App\Domains\Qurilish\Console\Commands\MakeQurilishUserCommand;
use App\Domains\Sport\Console\Commands\ImportTrainersCommand;
use App\Domains\Yoshlar\Console\Commands\CheckDeadlinesCommand;
use App\Domains\Yoshlar\Console\Commands\MakeYoshlarUserCommand;
use App\Domains\Yoshlar\Console\Commands\RefreshRegistryCommand;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// `bootstrap/app.php` `withRouting(commands: routes/console.php)` ni aniq
// belgilagani uchun `app/Console/Commands` avtomatik skanerlanmaydi (Laravel'ning
// standart papkani qidirish xatti-harakati bekor qilinadi). Domen tuzilishiga mos
// ravishda buyruq `App\Domains\Mahalla\Console\Commands` ostida yashaydi — shu
// bois uni bu yerda qo'lda ro'yxatdan o'tkazamiz. DIQQAT: bu yerda `Artisan`
// FASAD emas, `Illuminate\Console\Application::starting()` kerak — fasad
// (`Illuminate\Support\Facades\Artisan`) `Kernel` kontraktiga bog'lanadi, u
// `starting()` metodiga ega emas (u faqat konsol `Application` sinfida bor).
ConsoleApplication::starting(function ($artisan) {
    // HR: guvohnoma beruvchi hisobi.
    $artisan->resolve(IdCardIssuerCommand::class);
    $artisan->resolve(MakeViewerCommand::class);
    $artisan->resolve(CyrillicizeMahallaNamesCommand::class);
    $artisan->resolve(ImportNonResidentialCommand::class);
    $artisan->resolve(RenameMahallaCommand::class);
    $artisan->resolve(ImportMahallaIndicatorsCommand::class);
    $artisan->resolve(AddMahallaAliasCommand::class);
    // Maxfiylik + node-down tiklanishi buyruqlari (app/Console/Commands avtomatik
    // skanerlanmagani uchun bu yerda ham qo'lda ro'yxatdan o'tkaziladi).
    $artisan->resolve(PruneInteriorPhotos::class);
    $artisan->resolve(ReanalyzeStuckObservations::class);
    // Sport domeni.
    $artisan->resolve(ImportTrainersCommand::class);
    // Qurilish domeni: ETL va hisob yaratish.
    $artisan->resolve(ImportQurilishCommand::class);
    $artisan->resolve(MakeQurilishUserCommand::class);
    // Yoshlar domeni: hisob yaratish va reyestr yosh chegarasini yangilash.
    $artisan->resolve(MakeYoshlarUserCommand::class);
    $artisan->resolve(RefreshRegistryCommand::class);
    $artisan->resolve(CheckDeadlinesCommand::class);
    // Ayollar Balansi domeni: hisob yaratish (auth + doira birga).
    $artisan->resolve(MakeAyollarUserCommand::class);
    $artisan->resolve(SeedAyollarDemoCommand::class);
    $artisan->resolve(PurgeAyollarDataCommand::class);
    $artisan->resolve(RecalculateBalancesCommand::class);
    // Advisor outreach: automatic sending of approved letters.
    $artisan->resolve(SendDueLettersCommand::class);
    $artisan->resolve(PollInboxCommand::class);
    $artisan->resolve(SendPreflightCommand::class);
    $artisan->resolve(RunPipelineCommand::class);
    $artisan->resolve(PreviewLettersCommand::class);
    $artisan->resolve(ContactsTidyCommand::class);
    $artisan->resolve(SanctionsRefreshCommand::class);
    $artisan->resolve(SanctionsPreviewCommand::class);
    $artisan->resolve(SanctionsHoldCommand::class);
    // IT investment portal: content seed import and CMS accounts.
    $artisan->resolve(SeedContentCommand::class);
    $artisan->resolve(MakeItUserCommand::class);
    $artisan->resolve(ArchiveBlockedCountriesCommand::class);
    // One-off (2026-10-09): letters the mail server never delivered. Not scheduled.
    $artisan->resolve(ReconcileUndeliveredCommand::class);
});

/*
 * REJALASHTIRISH (Laravel 11 — schedule shu faylda):
 *  - prune-interior-photos: har kuni 03:00 da uy-ichi rasmlarini tozalaydi.
 *  - reanalyze-stuck: har 15 daqiqada 'pending'da qolgan kuzatuvlarni tiklaydi.
 * withoutOverlapping — uzoq davom etsa, keyingi ishga tushish ustma-ust kelmasin.
 */
Schedule::command('mahalla:prune-interior-photos')
    ->dailyAt('03:00')
    ->withoutOverlapping();

Schedule::command('mahalla:reanalyze-stuck')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Yoshlar reyestri: 30 yoshdan oshganlar tunda arxivga o'tadi (o'chirilmaydi).
Schedule::command('yoshlar:refresh-registry')
    ->dailyAt('02:30')
    ->withoutOverlapping();

// Muddat nazorati va eskalatsiya — ish kuni boshlanishidan oldin.
Schedule::command('yoshlar:check-deadlines')
    ->dailyAt('07:00')
    ->withoutOverlapping();

// Ayollar Balansi: to'liq qayta hisoblash — XAVFSIZLIK TO'RI.
//
// Kunlik ish inkremental yangilash bilan bajariladi (anketa saqlanganda).
// Bu esa har ehtimolga qarshi: yangilash biror sababga ko'ra o'tkazib
// yuborilgan bo'lsa (uzilish, to'g'ridan-to'g'ri SQL), kechasi tiklanadi.
// 03:30 — boshqa og'ir ishlardan keyin, ish kuni boshlanishidan ancha oldin.
Schedule::command('ayollar:recalculate')
    ->dailyAt('03:30')
    ->withoutOverlapping();

// Outreach: send approved letters that are due. Inert unless OUTREACH_SEND_MODE=test|live.
Schedule::command('outreach:send-due')
    ->everyMinute()
    ->withoutOverlapping();

// Outreach: import replies and bounces from the Mailcow inbox. Inert until OUTREACH_INBOX_HOST is set.
Schedule::command('outreach:poll-inbox')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Outreach: local-AI pipeline — found → verified → facts → drafted series. Inert until OUTREACH_PIPELINE_ENABLED=true.
Schedule::command('outreach:pipeline')
    ->cron(PipelineSchedule::cron(PipelineSchedule::minutes()))   // every 2 hours by default (owner, 2026-10-01)
    ->withoutOverlapping(30);

// Outreach: a person's «Хат тайёрлаш» request (Kanban «Текширилди») — the same pipeline run, each minute while the
// request is open, until the verified leads are drafted (Services\Pipeline\PipelineRequest). Silent when nobody asked.
Schedule::command('outreach:pipeline --requested')
    ->everyMinute()
    ->withoutOverlapping(30);

// Outreach: nightly tidy of «Топилди» — a lead there 3+ days without a verified email gets one from its own site,
// or is archived as closed_no_contact. On unless OUTREACH_TIDY_ENABLED=false.
Schedule::command('outreach:contacts-tidy')
    ->dailyAt('01:00')
    ->timezone('Asia/Tashkent')
    ->withoutOverlapping(ContactsTidyCommand::overlapMinutes());

// Outreach: archive the open leads of blocked countries (owner decision 2026-10-02: RU, BY) as closed_restricted and
// stop their series; daily, so a lead whose country is changed later is caught too. Nothing to do when none is blocked.
Schedule::command('outreach:archive-blocked-countries')
    ->dailyAt('01:10')
    ->timezone('Asia/Tashkent')
    ->withoutOverlapping(30);

// Outreach: daily refresh of the OpenSanctions sanctions data the pipeline screens verified leads against (only a
// new version, at most once a day). Inert when OUTREACH_SANCTIONS_ENABLED=false.
Schedule::command('outreach:sanctions-refresh')
    ->dailyAt('03:00')
    ->timezone('Asia/Tashkent')
    ->withoutOverlapping(60);
