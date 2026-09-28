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

    /** @var array<string, array{country: string, why: string, unsubscribe_text: string, unsubscribe_link: string, text_unsubscribe: string}> */
    private const LABELS = [
        'en' => [
            'country' => 'Republic of Uzbekistan',
            'why' => 'You are receiving this letter because your company works in IT services, a sector the Khorezm Regional Government is inviting to the region.',
            'unsubscribe_text' => 'If you would rather not receive further letters from us, one click is enough:',
            'unsubscribe_link' => 'Stop receiving these letters',
            'text_unsubscribe' => 'If you would rather not hear from us again:',
        ],
        'de' => [
            'country' => 'Republik Usbekistan',
            'why' => 'Sie erhalten dieses Schreiben, weil Ihr Unternehmen im Bereich IT-Dienstleistungen tätig ist – einer Branche, die die Regionalverwaltung Choresm in die Region einlädt.',
            'unsubscribe_text' => 'Wenn Sie keine weiteren Schreiben von uns erhalten möchten, genügt ein Klick:',
            'unsubscribe_link' => 'Keine weiteren Schreiben erhalten',
            'text_unsubscribe' => 'Wenn Sie nichts mehr von uns hören möchten:',
        ],
        'fr' => [
            'country' => 'République d’Ouzbékistan',
            'why' => 'Vous recevez ce courrier parce que votre entreprise exerce dans les services informatiques, un secteur que l’administration régionale du Khorezm invite à s’implanter dans la région.',
            'unsubscribe_text' => "Si vous ne souhaitez plus recevoir de courriers de notre part, un clic suffit\u{00A0}:",
            'unsubscribe_link' => 'Ne plus recevoir ces courriers',
            'text_unsubscribe' => "Si vous préférez ne plus avoir de nouvelles de notre part\u{00A0}:",
        ],
        'tr' => [
            'country' => 'Özbekistan Cumhuriyeti',
            'why' => 'Bu mektubu, şirketiniz Harezm Bölge Yönetimi’nin bölgeye davet ettiği BT hizmetleri sektöründe faaliyet gösterdiği için alıyorsunuz.',
            'unsubscribe_text' => 'Bizden başka mektup almak istemiyorsanız tek bir tıklama yeterlidir:',
            'unsubscribe_link' => 'Bu mektupları artık almak istemiyorum',
            'text_unsubscribe' => 'Bizden bir daha haber almak istemiyorsanız:',
        ],
        'ru' => [
            'country' => 'Республика Узбекистан',
            'why' => 'Вы получили это письмо, потому что ваша компания работает в сфере ИТ-услуг — отрасли, которую хокимият Хорезмской области приглашает в регион.',
            'unsubscribe_text' => 'Если вы больше не хотите получать от нас письма, достаточно одного нажатия:',
            'unsubscribe_link' => 'Больше не получать эти письма',
            'text_unsubscribe' => 'Если вы больше не хотите получать от нас писем:',
        ],
        'zh' => [
            'country' => '乌兹别克斯坦共和国',
            'why' => '您收到此函，是因为贵公司从事信息技术服务，而花拉子模州政府正在邀请该行业的企业落户本地区。',
            'unsubscribe_text' => '如您不希望再收到我们的来信，只需点击一次：',
            'unsubscribe_link' => '不再接收此类来信',
            'text_unsubscribe' => '如您不希望再收到我们的来信：',
        ],
    ];

    /** @return array{country: string, why: string, unsubscribe_text: string, unsubscribe_link: string, text_unsubscribe: string} */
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
