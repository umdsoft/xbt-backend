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
    'offer_heading' => 'Was wir anbieten:',
    'offer' => [
        '- Residentenstatus im IT Park Uzbekistan: 0 % Körperschaftsteuer und Sozialabgaben, 7,5 % Einkommensteuer;',
        '- für berechtigte Unternehmen das IT-Park-Programm „Zero Risk“: 12 Monate kostenlose Büroräume in den Regionen, Ausstattung, Unterstützung bei Rekrutierung und Schulung sowie teilweise Erstattung der Lohnkosten;',
        '- direkte Unterstützung durch die Regionalverwaltung Choresm bei Büroräumen, Recruiting und der Zusammenarbeit mit lokalen Hochschulen.',
    ],
    'cta' => 'Hätten Sie in den kommenden Wochen Zeit für ein 20-minütiges Online-Gespräch? Gerne sende ich Ihnen eine kurze Präsentation und ein offizielles Einladungsschreiben der Regionalverwaltung Choresm.',
    'followup' => 'ich komme auf mein Schreiben zu einem möglichen Team von {company} in Choresm zurück.',
    'angles' => [
        'engineering' => 'Choresm liegt in der Zeitzone UTC+5, und die Staatliche Universität Urgentsch sowie die Urgentscher Filiale der Taschkenter Universität für Informationstechnologien bilden jedes Jahr neue IT-Fachkräfte aus. Viele Unternehmen beginnen mit einem kleinen Pilotteam, und die Regionalverwaltung unterstützt vom ersten Tag an bei Räumlichkeiten und Recruiting.',
        'operations' => 'Choresm liegt in der Zeitzone UTC+5, die sich mit den Geschäftszeiten in Europa und Asien überschneidet, und die Regionalverwaltung unterstützt persönlich bei Räumlichkeiten, Recruiting und der Schulung der Mitarbeitenden.',
    ],
    'followup_cta' => 'Würde Ihnen in den kommenden Wochen ein 20-minütiges Online-Gespräch passen? Gerne sende ich Ihnen vorab eine kurze Präsentation.',
    'last_note' => 'ich verstehe, dass der Zeitpunkt möglicherweise nicht passt. Sollte das Thema später relevant werden, sende ich Ihnen gerne eine kurze Präsentation über Choresm und die Vorteile des IT Park oder vereinbare ein Gespräch zu einem für Sie passenden Zeitpunkt.',
    'thanks' => 'Vielen Dank für Ihre Aufmerksamkeit.',
    'closing' => 'Mit freundlichen Grüßen',
    'industries' => [
        'software' => [
            'invitation' => 'die Eröffnung eines Softwareentwicklungszentrums',
            'subject' => 'Ein Softwareentwicklungszentrum für {company} in Choresm, Usbekistan',
            'phrase' => 'Softwareentwicklung',
        ],
        'outsourcing' => [
            'invitation' => 'die Eröffnung eines Entwicklungszentrums oder den Aufbau eines lokalen Teams für Ihre laufenden Projekte',
            'subject' => 'Ein Entwicklungszentrum für {company} in Choresm, Usbekistan',
            'phrase' => 'IT-Outsourcing',
        ],
        'bpo_kpo' => [
            'invitation' => 'die Eröffnung eines Contact-Centers bzw. eines BPO-Standorts',
            'subject' => 'Ein Contact-Center / BPO-Standort für {company} in Choresm, Usbekistan',
            'phrase' => 'Business Process Outsourcing',
        ],
        'logistics_dispatch' => [
            'invitation' => 'die Eröffnung eines Zentrums für Disposition und Logistik-Support',
            'subject' => 'Ein Dispositions- und Logistikzentrum für {company} in Choresm, Usbekistan',
            'phrase' => 'Logistik und Disposition',
        ],
        'agro_it' => [
            'invitation' => 'den Aufbau eines Entwicklungsteams für Agrartechnologie',
            'subject' => 'Ein Agrartechnologie-Team für {company} in Choresm, Usbekistan',
            'phrase' => 'Agrartechnologie',
        ],
        'gamedev' => [
            'invitation' => 'den Aufbau eines Teams für Spieleentwicklung, Game Art oder QA',
            'subject' => 'Ein Spieleentwicklungsteam für {company} in Choresm, Usbekistan',
            'phrase' => 'Spieleentwicklung',
        ],
        'other' => [
            'invitation' => 'die Eröffnung eines Technologie- oder Servicezentrums',
            'subject' => 'Ein Technologiezentrum für {company} in Choresm, Usbekistan',
            'phrase' => 'Technologiedienstleistungen',
        ],
    ],
];
