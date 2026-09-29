<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

/**
 * Fixed wording of the letter template (letterhead eyebrow, footer, the
 * plain-text opt-out sentence), in the letter's language with an English
 * fallback. The letter body itself is written per message; these labels are
 * part of the template and therefore not covered by the approval hash
 * (PLAN-send.md §7a).
 *
 * The footer wording deliberately avoids the phrases InboundMail treats as a
 * request to unsubscribe ("unsubscribe", "abmelden", "отписаться", ...): a
 * reply that quotes our letter without quote markers must not be mistaken
 * for one.
 */
final class LetterLabels
{
    public const FALLBACK = 'en';

    /** @var array<string, array{country: string, why: string, reply_opt_out: string}> */
    private const LABELS = [
        'en' => [
            'country' => 'Republic of Uzbekistan',
            'why' => 'You are receiving this letter because your company works in IT services, a sector the Khorezm Regional Government is inviting to the region.',
            'reply_opt_out' => 'If this is not relevant for you, simply reply “no thanks” and we will not write again.',
        ],
        'de' => [
            'country' => 'Republik Usbekistan',
            'why' => 'Sie erhalten dieses Schreiben, weil Ihr Unternehmen im Bereich IT-Dienstleistungen tätig ist – einer Branche, die die Regionalverwaltung Choresm in die Region einlädt.',
            'reply_opt_out' => 'Falls das für Sie nicht relevant ist, antworten Sie einfach mit „Nein, danke“ – dann schreiben wir Ihnen nicht erneut.',
        ],
        'fr' => [
            'country' => 'République d’Ouzbékistan',
            'why' => 'Vous recevez ce courrier parce que votre entreprise exerce dans les services informatiques, un secteur que l’administration régionale du Khorezm invite à s’implanter dans la région.',
            'reply_opt_out' => 'Si cela ne vous concerne pas, répondez simplement « non merci » et nous ne vous écrirons plus.',
        ],
        'tr' => [
            'country' => 'Özbekistan Cumhuriyeti',
            'why' => 'Bu mektubu, şirketiniz Harezm Bölge Yönetimi’nin bölgeye davet ettiği BT hizmetleri sektöründe faaliyet gösterdiği için alıyorsunuz.',
            'reply_opt_out' => 'Bu sizin için uygun değilse, “hayır, teşekkürler” diye yanıtlamanız yeterli; size tekrar yazmayacağız.',
        ],
        'az' => [
            'country' => 'Özbəkistan Respublikası',
            'why' => 'Bu məktubu şirkətiniz Xarəzm vilayəti hakimliyinin regiona dəvət etdiyi İT xidmətləri sahəsində fəaliyyət göstərdiyi üçün alırsınız.',
            'reply_opt_out' => 'Əgər bu sizin üçün aktual deyilsə, sadəcə “yox, təşəkkürlər” deyə cavab verin və biz sizə bir daha yazmayacağıq.',
        ],
        'ru' => [
            'country' => 'Республика Узбекистан',
            'why' => 'Вы получили это письмо, потому что ваша компания работает в сфере ИТ-услуг — отрасли, которую хокимият Хорезмской области приглашает в регион.',
            'reply_opt_out' => 'Если это для вас неактуально, просто ответьте «нет, спасибо» — и мы больше не будем вам писать.',
        ],
        'zh' => [
            'country' => '乌兹别克斯坦共和国',
            'why' => '您收到此函，是因为贵公司从事信息技术服务，而花拉子模州政府正在邀请该行业的企业落户本地区。',
            'reply_opt_out' => '如果这与您无关，只需回复“不用了，谢谢”，我们将不再来信。',
        ],
    ];

    /** @return array{country: string, why: string, reply_opt_out: string} */
    public static function for(?string $language): array
    {
        return self::LABELS[self::primary($language)] ?? self::LABELS[self::FALLBACK];
    }

    /** Every language's labels (used to check that none reads as an opt-out request). */
    public static function all(): array
    {
        return self::LABELS;
    }

    /** "de-AT", "DE", "de_DE" -> "de"; anything unusable -> the fallback. */
    public static function primary(?string $language): string
    {
        $primary = strtolower(explode('-', str_replace('_', '-', trim((string) $language)))[0]);

        return preg_match('/^[a-z]{2,3}$/', $primary) === 1 ? $primary : self::FALLBACK;
    }
}
