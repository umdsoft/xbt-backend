<?php

/*
 * Outreach letter texts — English master (spec 2026-09-29 §6.1). Every other
 * language file follows this one sentence by sentence and keeps its facts and
 * numbers. Editing any text changes the language's fingerprint: the pipeline
 * stops drafting in that language until the owner approves it again
 * (config outreach.pipeline.approved_templates).
 *
 * Placeholders: {name} {company} {invitation} {phrase}.
 *
 * Every letter carries the investment portal link (owner decision 2026-10-09): `portal` after the offer list,
 * `followup_portal` before the follow-up's question, `last_note_portal` before the thanks. The URL is the same
 * English page in every language (LetterTemplates::PORTAL_URL).
 */
return [
    'greeting_person' => 'Dear {name},',
    'greeting_team' => 'Dear {company} team,',
    'intro' => 'My name is Umidbek Jumaniyozov, Advisor to the Governor of Khorezm Region on Digital Technologies and AI. I am writing to you on behalf of Governor Jo\'rabek Raximov.',
    'invitation_sentence' => 'That is why we would like to invite you to consider {invitation} in Khorezm (Urgench).',
    'fallback_hook' => '{company} came to our attention as a company working in {phrase}.',
    'offer_heading' => 'What we can offer:',
    'offer' => [
        '- IT Park Uzbekistan residency: 0% corporate income tax and social tax, 7.5% personal income tax;',
        '- for eligible companies, IT Park\'s "Zero Risk" programme: 12 months of free office space in the regions, equipment, hiring and training support, and partial compensation for payroll costs;',
        '- direct support from the Khorezm Regional Government in finding office space, hiring staff and working with local universities.',
    ],
    'portal' => 'More about Khorezm, the IT Park benefits and how to start: https://it.digital-xorazm.uz/en/',
    'cta' => 'Would you be open to a 20-minute online call in the coming weeks? I can send you a short presentation and an official invitation letter from the Khorezm Regional Government.',
    'followup' => 'I am following up on my earlier letter about the possibility of {company} establishing a presence in Khorezm.',
    'angles' => [
        'engineering' => 'Khorezm is in the UTC+5 time zone, and every year Urgench State University and the Urgench branch of the Tashkent University of Information Technologies train new IT specialists. Many companies start with a small pilot team, and the regional government helps with office space and hiring from day one.',
        'operations' => 'Khorezm is in the UTC+5 time zone, so the working day overlaps with business hours in Europe and Asia. The regional government also provides direct support with office space, hiring and staff training.',
    ],
    'followup_portal' => 'The region, the IT Park benefits and the first steps are described here: https://it.digital-xorazm.uz/en/',
    'followup_cta' => 'Would a 20-minute online call in the coming weeks suit you? I would be glad to send a short presentation beforehand.',
    'last_note' => 'I understand that the timing may not be right. If the opportunity becomes relevant later, I would be glad to send a short presentation about Khorezm and the benefits of IT Park residency, or to arrange a call at a time that suits you.',
    'last_note_portal' => 'In the meantime, an overview of Khorezm and the IT Park benefits is available here: https://it.digital-xorazm.uz/en/',
    'thanks' => 'Thank you for your attention.',
    'closing' => 'Best regards,',
    'industries' => [
        'software' => [
            'invitation' => 'opening a software development centre',
            'subject' => 'A software development centre for {company} in Khorezm, Uzbekistan',
            'phrase' => 'software development',
        ],
        'outsourcing' => [
            'invitation' => 'building a local team for your existing projects or opening a software delivery centre',
            'subject' => 'A software delivery centre for {company} in Khorezm, Uzbekistan',
            'phrase' => 'IT outsourcing',
        ],
        'bpo_kpo' => [
            'invitation' => 'opening a contact centre or BPO operation',
            'subject' => 'A contact centre or BPO operation for {company} in Khorezm, Uzbekistan',
            'phrase' => 'business process outsourcing',
        ],
        'logistics_dispatch' => [
            'invitation' => 'opening a dispatch and logistics support centre',
            'subject' => 'A dispatch and logistics support centre for {company} in Khorezm, Uzbekistan',
            'phrase' => 'dispatch and logistics services',
        ],
        'agro_it' => [
            'invitation' => 'building an agritech development team',
            'subject' => 'An agritech development team for {company} in Khorezm, Uzbekistan',
            'phrase' => 'agricultural technology',
        ],
        'gamedev' => [
            'invitation' => 'building a game development, art or QA team',
            'subject' => 'A game development team for {company} in Khorezm, Uzbekistan',
            'phrase' => 'game development',
        ],
        'other' => [
            'invitation' => 'opening a technology or service centre',
            'subject' => 'A technology centre for {company} in Khorezm, Uzbekistan',
            'phrase' => 'technology services',
        ],
    ],
];
