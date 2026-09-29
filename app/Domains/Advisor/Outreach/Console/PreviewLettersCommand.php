<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Letters\LetterVars;
use Illuminate\Console\Command;

/**
 * The owner approves letter texts from this preview (spec 2026-09-29 §6.2):
 * every language × step, once with an AI-style sentence and once with the
 * no-facts sentence. --fingerprints prints the values for
 * config outreach.pipeline.approved_templates.
 */
final class PreviewLettersCommand extends Command
{
    protected $signature = 'outreach:letters-preview {--out= : HTML file to write} {--fingerprints : print approval fingerprints}';

    protected $description = 'Preview the outreach letter templates in every language, or print their approval fingerprints.';

    /**
     * Sample company sentences in each language (preview only; real ones come from the AI-node). Like the AI's own
     * sentences they name no offices or cities.
     */
    private const SAMPLE_HOOKS = [
        'en' => 'Acme Soft develops payment systems and mobile banking apps for banks and fintech companies.',
        'ru' => 'Компания Acme Soft разрабатывает платёжные системы и приложения мобильного банкинга для банков и финтех-компаний.',
        'tr' => 'Acme Soft, bankalar ve finansal teknoloji şirketleri için ödeme sistemleri ve mobil bankacılık uygulamaları geliştirmektedir.',
        'az' => 'Acme Soft banklar və maliyyə texnologiyaları şirkətləri üçün ödəniş sistemləri və mobil bankçılıq tətbiqləri hazırlayır.',
        'de' => 'Acme Soft entwickelt Zahlungssysteme und Mobile-Banking-Apps für Banken und Fintech-Unternehmen.',
        'zh' => 'Acme Soft为银行和金融科技公司开发支付系统和手机银行应用。',
    ];

    public function handle(): int
    {
        if ($this->option('fingerprints')) {
            foreach (LetterTemplates::LANGUAGES as $lang) {
                $this->line("            '{$lang}' => '".LetterTemplates::fingerprint($lang)."',");
            }

            return self::SUCCESS;
        }

        $out = (string) ($this->option('out') ?: storage_path('app/outreach-letters-preview.html'));
        if (@file_put_contents($out, $this->html()) === false) {
            $this->error("Could not write {$out}");

            return self::FAILURE;
        }
        $this->info("Preview written: {$out}");

        return self::SUCCESS;
    }

    private function html(): string
    {
        $sections = '';
        foreach (LetterTemplates::LANGUAGES as $lang) {
            $samples = [
                'AI-жумла билан (Jane Doe, software)' => LetterTemplates::series($lang, new LetterVars('Acme Soft', 'Jane Doe', 'software', self::SAMPLE_HOOKS[$lang])),
                'Фактсиз (жамоага, BPO)' => LetterTemplates::series($lang, new LetterVars('Nova Systems', null, 'bpo_kpo', LetterTemplates::fallbackHook($lang, 'Nova Systems', 'bpo_kpo'))),
            ];
            $sections .= '<section id="lang-'.e($lang).'"><h2>'.e(strtoupper($lang)).' · '.e(LetterTemplates::fingerprint($lang)).'</h2>';
            foreach ($samples as $title => $series) {
                $sections .= '<h3>'.e($title).'</h3>';
                foreach ($series as $i => $letter) {
                    $sections .= '<article><p class="step">'.($i + 1).'-хат · '.e($letter['subject']).'</p><pre>'.e($letter['body']).'</pre></article>';
                }
            }
            $sections .= '</section>';
        }

        return '<!doctype html><html lang="uz"><head><meta charset="utf-8"><title>Хат шаблонлари</title><style>'
            .'body{font:15px/1.55 system-ui,sans-serif;max-width:860px;margin:24px auto;padding:0 16px;color:#1f2937}'
            .'h2{margin-top:40px;border-bottom:2px solid #16a34a;padding-bottom:4px}h3{color:#475569}'
            .'article{border:1px solid #e2e8f0;border-radius:10px;padding:12px 16px;margin:10px 0}'
            .'.step{font-weight:600;color:#0f172a}pre{white-space:pre-wrap;font:inherit;margin:0}</style></head><body>'
            .'<h1>Хат шаблонлари — тасдиқлаш учун</h1>'.$sections.'</body></html>';
    }
}
