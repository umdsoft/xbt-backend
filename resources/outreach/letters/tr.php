<?php

/*
 * Outreach letter texts — Turkish (translation of en.php; keep facts and
 * numbers identical). Every other language file follows the English master
 * sentence by sentence and keeps its facts and numbers. Editing any text
 * changes the language's fingerprint: the pipeline stops drafting in that
 * language until the owner approves it again
 * (config outreach.pipeline.approved_templates).
 *
 * Placeholders: {name} {company} {invitation} {phrase}.
 */
return [
    'greeting_person' => 'Sayın {name},',
    'greeting_team' => 'Sayın {company} ekibi,',
    'intro' => 'Ben Umidbek Jumaniyozov, Özbekistan Harezm Bölgesi Valisinin dijital teknolojiler ve yapay zekâ danışmanıyım. Size Vali Jo\'rabek Raximov adına yazıyorum.',
    'invitation_sentence' => 'Bu nedenle sizi Harezm\'de (Urgenç) {invitation} değerlendirmeye davet ediyoruz.',
    'fallback_hook' => '{company}, {phrase} alanında faaliyet gösteren bir şirket olarak dikkatimizi çekti.',
    'offer_heading' => 'Sunabileceklerimiz:',
    'offer' => [
        '- IT Park Uzbekistan\'da yerleşik şirket (rezident) statüsü: %0 kurumlar vergisi ve sosyal vergi, %7,5 gelir vergisi;',
        '- koşulları sağlayan şirketler için IT Park “Zero Risk” programı: bölgelerde 12 ay ücretsiz ofis, ekipman, işe alım ve eğitim desteği ile personel maliyetlerinin bir kısmının karşılanması;',
        '- ofis, işe alım ve yerel üniversitelerle iş birliği konularında Harezm Bölge Yönetiminden doğrudan destek.',
    ],
    'portal' => 'Harezm, IT Park avantajları ve nasıl başlanacağı hakkında daha fazla bilgi: https://it.digital-xorazm.uz/en/',
    'cta' => 'Önümüzdeki haftalarda 20 dakikalık bir çevrim içi görüşmeye açık olur musunuz? Size kısa bir sunum ve Harezm Bölge Yönetiminden resmî bir davet mektubu gönderebilirim.',
    'followup' => '{company} için Harezm\'de kurulabilecek bir ekip hakkındaki önceki mektubumun devamı olarak yazıyorum.',
    'angles' => [
        'engineering' => 'Harezm UTC+5 saat diliminde yer alıyor; Urgenç Devlet Üniversitesi ve Taşkent Bilgi Teknolojileri Üniversitesi Urgenç Şubesi her yıl yeni BT uzmanları yetiştiriyor. Birçok şirket küçük bir pilot ekiple başlıyor; bölge yönetimi de ilk günden itibaren ofis ve işe alım konularında destek veriyor.',
        'operations' => 'Harezm UTC+5 saat diliminde yer aldığından buradaki mesai saatleri Avrupa ve Asya\'daki iş saatleriyle örtüşüyor; bölge yönetimi de ofis, işe alım ve personel eğitimi konularında doğrudan destek veriyor.',
    ],
    'followup_portal' => 'Bölge, IT Park avantajları ve ilk adımlar burada anlatılıyor: https://it.digital-xorazm.uz/en/',
    'followup_cta' => 'Önümüzdeki haftalarda 20 dakikalık bir çevrim içi görüşme sizin için uygun olur mu? Öncesinde size memnuniyetle kısa bir sunum gönderebilirim.',
    'last_note' => 'Zamanlamanın şu an uygun olmayabileceğini anlıyorum. Konu ileride gündeminize gelirse Harezm ve IT Park avantajları hakkında kısa bir sunum göndermekten ya da size uygun bir zamanda bir görüşme ayarlamaktan memnuniyet duyarım.',
    'last_note_portal' => 'Bu arada Harezm ve IT Park avantajlarına genel bir bakışı burada bulabilirsiniz: https://it.digital-xorazm.uz/en/',
    'thanks' => 'İlginiz için teşekkür ederim.',
    'closing' => 'Saygılarımla,',
    'industries' => [
        'software' => [
            'invitation' => 'bir yazılım geliştirme merkezi açmayı',
            'subject' => '{company} için Harezm\'de (Özbekistan) bir yazılım geliştirme merkezi',
            'phrase' => 'yazılım geliştirme',
        ],
        'outsourcing' => [
            'invitation' => 'bir yazılım geliştirme merkezi açmayı veya mevcut projeleriniz için yerel bir ekip kurmayı',
            'subject' => '{company} için Harezm\'de (Özbekistan) bir yazılım geliştirme merkezi',
            'phrase' => 'BT dış kaynak hizmetleri',
        ],
        'bpo_kpo' => [
            'invitation' => 'bir çağrı merkezi veya BPO operasyonu açmayı',
            'subject' => '{company} için Harezm\'de (Özbekistan) bir çağrı merkezi / BPO operasyonu',
            'phrase' => 'iş süreçleri dış kaynak hizmetleri',
        ],
        'logistics_dispatch' => [
            'invitation' => 'bir sevkiyat ve lojistik destek merkezi açmayı',
            'subject' => '{company} için Harezm\'de (Özbekistan) bir sevkiyat ve lojistik destek merkezi',
            'phrase' => 'lojistik ve sevkiyat hizmetleri',
        ],
        'agro_it' => [
            'invitation' => 'bir tarım teknolojileri geliştirme ekibi kurmayı',
            'subject' => '{company} için Harezm\'de (Özbekistan) bir tarım teknolojileri geliştirme ekibi',
            'phrase' => 'tarım teknolojileri',
        ],
        'gamedev' => [
            'invitation' => 'bir oyun geliştirme, oyun sanatı veya QA ekibi kurmayı',
            'subject' => '{company} için Harezm\'de (Özbekistan) bir oyun geliştirme ekibi',
            'phrase' => 'oyun geliştirme',
        ],
        'other' => [
            'invitation' => 'bir teknoloji veya hizmet merkezi açmayı',
            'subject' => '{company} için Harezm\'de (Özbekistan) bir teknoloji merkezi',
            'phrase' => 'teknoloji hizmetleri',
        ],
    ],
];
