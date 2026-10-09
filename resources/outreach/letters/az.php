<?php

/*
 * Outreach letter texts — Azerbaijani (translation of en.php; keep facts and
 * numbers identical). Every other language file follows the English master
 * sentence by sentence and keeps its facts and numbers. Editing any text
 * changes the language's fingerprint: the pipeline stops drafting in that
 * language until the owner approves it again
 * (config outreach.pipeline.approved_templates).
 *
 * Placeholders: {name} {company} {invitation} {phrase}.
 */
return [
    'greeting_person' => 'Hörmətli {name},',
    'greeting_team' => 'Hörmətli {company} komandası,',
    'intro' => 'Mənim adım Umidbek Jumaniyozovdur, Özbəkistanın Xarəzm vilayəti hakiminin rəqəmsal texnologiyalar və süni intellekt üzrə müşaviriyəm. Sizə vilayət hakimi Jo\'rabek Raximovun adından yazıram.',
    'invitation_sentence' => 'Buna görə də sizi Xarəzmdə (Urgənc) {invitation} nəzərdən keçirməyə dəvət edirik.',
    'fallback_hook' => '{company} şirkəti {phrase} sahəsindəki fəaliyyəti ilə diqqətimizi çəkdi.',
    'offer_heading' => 'Təklif edə biləcəklərimiz:',
    'offer' => [
        '- IT Park Uzbekistan rezidentliyi: 0% mənfəət vergisi və sosial vergi, 7,5% fiziki şəxslərin gəlir vergisi;',
        '- tələblərə cavab verən şirkətlər üçün IT Park-ın “Zero Risk” proqramı: regionlarda 12 ay pulsuz ofis, avadanlıq, işə qəbul və təlim üzrə dəstək, habelə əmək haqqı xərclərinin qismən kompensasiyası;',
        '- ofis, işə qəbul və yerli universitetlərlə əməkdaşlıq məsələlərində Xarəzm vilayəti hakimliyindən birbaşa dəstək.',
    ],
    'portal' => 'Xarəzm, IT Park güzəştləri və işə necə başlamaq barədə ətraflı məlumat: https://it.digital-xorazm.uz/en/',
    'cta' => 'Yaxın həftələrdə 20 dəqiqəlik onlayn görüş keçirməyə hazır olardınızmı? Sizə qısa təqdimat və Xarəzm vilayəti hakimliyindən rəsmi dəvət məktubu göndərə bilərəm.',
    'followup' => '{company} üçün Xarəzmdə yaradıla biləcək komanda ilə bağlı əvvəlki məktubumun davamı olaraq yazıram.',
    'angles' => [
        'engineering' => 'Xarəzm UTC+5 saat qurşağında yerləşir; Urgənc Dövlət Universiteti və Daşkənd İnformasiya Texnologiyaları Universitetinin Urgənc filialı hər il yeni İT mütəxəssisləri hazırlayır. Bir çox şirkət kiçik pilot komanda ilə başlayır, vilayət hakimliyi isə ilk gündən ofis və işə qəbul məsələlərində kömək edir.',
        'operations' => 'Xarəzm UTC+5 saat qurşağında yerləşir, buna görə də buradakı iş günü Avropa və Asiyadakı iş saatları ilə qismən üst-üstə düşür. Vilayət hakimliyi həmçinin ofis, işə qəbul və işçilərin təlimi məsələlərində birbaşa dəstək göstərir.',
    ],
    'followup_portal' => 'Vilayət, IT Park güzəştləri və ilk addımlar haqqında burada oxuya bilərsiniz: https://it.digital-xorazm.uz/en/',
    'followup_cta' => 'Yaxın həftələrdə 20 dəqiqəlik onlayn görüş sizin üçün əlverişli olarmı? Görüşdən əvvəl sizə məmnuniyyətlə qısa təqdimat göndərə bilərəm.',
    'last_note' => 'Başa düşürəm ki, hazırda vaxt uyğun olmaya bilər. Mövzu gələcəkdə aktual olarsa, sizə Xarəzm, eləcə də IT Park güzəştləri haqqında qısa təqdimat göndərməyə və ya sizin üçün əlverişli vaxtda görüş təşkil etməyə şad olaram.',
    'last_note_portal' => 'Bu arada Xarəzm və IT Park güzəştləri haqqında qısa icmalı burada tapa bilərsiniz: https://it.digital-xorazm.uz/en/',
    'thanks' => 'Diqqətinizə görə təşəkkür edirəm.',
    'closing' => 'Hörmətlə,',
    'industries' => [
        'software' => [
            'invitation' => 'proqram təminatı hazırlama mərkəzi açmağı',
            'subject' => '{company} üçün Xarəzmdə (Özbəkistan) proqram təminatı hazırlama mərkəzi',
            'phrase' => 'proqram təminatının hazırlanması',
        ],
        'outsourcing' => [
            'invitation' => 'proqram təminatı hazırlama mərkəzi açmağı və ya mövcud layihələriniz üçün yerli komanda formalaşdırmağı',
            'subject' => '{company} üçün Xarəzmdə (Özbəkistan) proqram təminatı hazırlama mərkəzi',
            'phrase' => 'İT autsorsinqi',
        ],
        'bpo_kpo' => [
            'invitation' => 'əlaqə mərkəzi və ya BPO bölməsi açmağı',
            'subject' => '{company} üçün Xarəzmdə (Özbəkistan) əlaqə mərkəzi / BPO bölməsi',
            'phrase' => 'biznes proseslərinin autsorsinqi',
        ],
        'logistics_dispatch' => [
            'invitation' => 'dispetçer və logistika dəstəyi mərkəzi açmağı',
            'subject' => '{company} üçün Xarəzmdə (Özbəkistan) dispetçer və logistika dəstəyi mərkəzi',
            'phrase' => 'logistika və dispetçer xidmətləri',
        ],
        'agro_it' => [
            'invitation' => 'aqrotexnologiya həlləri hazırlayan komanda yaratmağı',
            'subject' => '{company} üçün Xarəzmdə (Özbəkistan) aqrotexnologiya komandası',
            'phrase' => 'aqrotexnologiyalar',
        ],
        'gamedev' => [
            'invitation' => 'oyun hazırlama, oyun qrafikası və ya QA komandası yaratmağı',
            'subject' => '{company} üçün Xarəzmdə (Özbəkistan) oyun hazırlama komandası',
            'phrase' => 'oyun hazırlanması',
        ],
        'other' => [
            'invitation' => 'texnologiya və ya xidmət mərkəzi açmağı',
            'subject' => '{company} üçün Xarəzmdə (Özbəkistan) texnologiya mərkəzi',
            'phrase' => 'texnologiya xidmətləri',
        ],
    ],
];
