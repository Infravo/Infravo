<?php

return [
    'heading' => 'Änderungsverlauf',
    'events' => ['created' => 'Erstellt', 'updated' => 'Geändert', 'deleted' => 'Gelöscht', 'restored' => 'Wiederhergestellt', 'comment_added' => 'Kommentar hinzugefügt', 'attachment_added' => 'Anhang hinzugefügt', 'attachment_removed' => 'Anhang gelöscht'],
    'sentences' => [
        'created' => ':causer hat :subject erstellt.',
        'updated' => ':causer hat :subject geändert.',
        'deleted' => ':causer hat :subject gelöscht.',
        'restored' => ':causer hat :subject wiederhergestellt.',
        'comment_added' => ':causer hat :subject kommentiert.',
        'attachment_added' => ':causer hat einen Anhang zu :subject hinzugefügt.',
        'attachment_removed' => ':causer hat einen Anhang von :subject gelöscht.',
        'default' => ':causer hat „:event“ für :subject ausgeführt.',
    ],
    'causer' => ['system' => 'System', 'unknown' => 'Unbekannter Benutzer'],
    'subject' => ['unknown' => 'einen Datensatz', 'fallback' => ':label #:id'],
    'changes' => [
        'heading' => 'Änderungen', 'count' => '{0} Keine Änderung|{1} :count Änderung|[2,*] :count Änderungen',
        'from_to' => ':old → :new', 'set_to' => 'auf :new gesetzt', 'cleared' => 'geleert',
    ],
    'values' => ['null' => 'Nicht gesetzt', 'empty' => 'Leer', 'true' => 'Ja', 'false' => 'Nein', 'list_empty' => 'Keine', 'redacted' => 'Ausgeblendet'],
    'filters' => ['label' => 'Änderungsverlauf filtern', 'all' => 'Alle Ereignisse'],
    'actions' => ['load_more' => 'Weitere laden', 'loading' => 'Wird geladen'],
    'empty' => ['heading' => 'Noch keine Änderungen', 'description' => 'Aktionen für diesen Datensatz werden hier angezeigt.'],
    'error' => ['heading' => 'Änderungsverlauf konnte nicht geladen werden', 'description' => 'Die Protokolldaten konnten nicht gelesen werden.'],
    'meta' => ['occurred_at' => 'Am :date'],
    'debug' => ['heading' => 'Darstellungsdiagnose', 'model_label' => 'Modellbezeichnung', 'record_title' => 'Datensatztitel', 'source' => 'Quelle', 'renderer' => 'Satzdarstellung', 'properties' => 'Verfügbare Eigenschaften'],
];
