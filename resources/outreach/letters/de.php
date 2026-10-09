<?php

/*
 * Outreach letter texts — German (translation of en.php; keep facts and
 * numbers identical). Every other language file follows the English master
 * sentence by sentence and keeps its facts and numbers. Editing any text
 * changes the language's fingerprint: the pipeline stops drafting in that
 * language until the owner approves it again
 * (config outreach.pipeline.approved_templates).
 *
 * Placeholders: {name} {company} {invitation} {phrase}.
 */
return [
    'greeting_person' => 'Guten Tag {name},',
    'greeting_team' => 'Sehr geehrtes Team von {company},',
    'intro' => 'mein Name ist Umidbek Jumaniyozov, ich bin Berater des Gouverneurs der Region Choresm (Usbekistan) für digitale Technologien und KI. Ich schreibe Ihnen im Auftrag von Gouverneur Jo\'rabek Raximov.',
    'invitation_sentence' => 'Deshalb möchten wir Sie einladen, {invitation} in Choresm (Urgentsch) in Betracht zu ziehen.',
    'fallback_hook' => '{company} ist uns als Unternehmen im Bereich {phrase} aufgefallen.',
    'offer_heading' => 'Was wir Ihnen bieten können:',
    'offer' => [
        '- Residentenstatus im IT Park Uzbekistan: 0 % Körperschaft- und Sozialsteuer, 7,5 % Einkommensteuer;',
        '- für berechtigte Unternehmen das IT-Park-Programm „Zero Risk“: 12 Monate kostenlose Büroräume in den Regionen, Ausstattung, Unterstützung bei Recruiting und Schulung sowie teilweise Erstattung der Lohnkosten;',
        '- direkte Unterstützung durch die Regionalverwaltung Choresm bei Büroräumen, Recruiting und der Zusammenarbeit mit lokalen Hochschulen.',
    ],
    'portal' => 'Mehr über Choresm, die Vorteile des IT Parks und den Einstieg: https://it.digital-xorazm.uz/en/',
    'cta' => 'Hätten Sie in den kommenden Wochen Zeit für ein 20-minütiges Online-Gespräch? Gerne sende ich Ihnen eine kurze Präsentation und ein offizielles Einladungsschreiben der Regionalverwaltung Choresm.',
    'followup' => 'ich komme auf mein letztes Schreiben zum möglichen Aufbau eines Teams von {company} in Choresm zurück.',
    'angles' => [
        'engineering' => 'Choresm liegt in der Zeitzone UTC+5, und die Staatliche Universität Urgentsch sowie die Urgentscher Zweigstelle der Taschkenter Universität für Informationstechnologien bilden jedes Jahr neue IT-Fachkräfte aus. Viele Unternehmen beginnen mit einem kleinen Pilotteam, und die Regionalverwaltung unterstützt vom ersten Tag an bei Räumlichkeiten und Recruiting.',
        'operations' => 'Dank der Zeitzone UTC+5 überschneiden sich die Arbeitszeiten in Choresm mit den Geschäftszeiten in Europa und Asien, und die Regionalverwaltung unterstützt direkt bei Räumlichkeiten, Recruiting und der Schulung der Mitarbeitenden.',
    ],
    'followup_portal' => 'Die Region, die Vorteile des IT Parks und die ersten Schritte finden Sie hier: https://it.digital-xorazm.uz/en/',
    'followup_cta' => 'Würde Ihnen in den kommenden Wochen ein 20-minütiges Online-Gespräch passen? Gerne sende ich Ihnen vorab eine kurze Präsentation.',
    'last_note' => 'ich verstehe, dass der Zeitpunkt möglicherweise ungünstig ist. Sollte das Thema später relevant werden, sende ich Ihnen gerne eine kurze Präsentation über Choresm und die Vorteile des IT Parks oder vereinbare mit Ihnen ein Gespräch zu einer für Sie passenden Zeit.',
    'last_note_portal' => 'Bis dahin finden Sie hier einen Überblick über Choresm und die Vorteile des IT Parks: https://it.digital-xorazm.uz/en/',
    'thanks' => 'Vielen Dank für Ihre Aufmerksamkeit.',
    'closing' => 'Mit freundlichen Grüßen',
    'industries' => [
        'software' => [
            'invitation' => 'die Eröffnung eines Softwareentwicklungszentrums',
            'subject' => 'Softwareentwicklungszentrum für {company} in Choresm, Usbekistan',
            'phrase' => 'Softwareentwicklung',
        ],
        'outsourcing' => [
            'invitation' => 'den Aufbau eines lokalen Teams für Ihre laufenden Projekte oder die Eröffnung eines Entwicklungszentrums',
            'subject' => 'Entwicklungszentrum für {company} in Choresm, Usbekistan',
            'phrase' => 'IT-Outsourcing',
        ],
        'bpo_kpo' => [
            'invitation' => 'die Eröffnung eines Contact-Centers oder BPO-Standorts',
            'subject' => 'Contact-Center oder BPO-Standort für {company} in Choresm, Usbekistan',
            'phrase' => 'Business Process Outsourcing',
        ],
        'logistics_dispatch' => [
            'invitation' => 'die Eröffnung eines Zentrums für Disposition und Logistik-Support',
            'subject' => 'Dispositions- und Logistik-Supportzentrum für {company} in Choresm, Usbekistan',
            'phrase' => 'Logistik und Disposition',
        ],
        'agro_it' => [
            'invitation' => 'den Aufbau eines Entwicklungsteams für Agrartechnologie',
            'subject' => 'Agrartechnologie-Team für {company} in Choresm, Usbekistan',
            'phrase' => 'Agrartechnologie',
        ],
        'gamedev' => [
            'invitation' => 'den Aufbau eines Teams für Spieleentwicklung, Game Art oder QA',
            'subject' => 'Spieleentwicklungsteam für {company} in Choresm, Usbekistan',
            'phrase' => 'Spieleentwicklung',
        ],
        'other' => [
            'invitation' => 'die Eröffnung eines Technologie- oder Servicezentrums',
            'subject' => 'Technologiezentrum für {company} in Choresm, Usbekistan',
            'phrase' => 'Technologiedienstleistungen',
        ],
    ],
];
