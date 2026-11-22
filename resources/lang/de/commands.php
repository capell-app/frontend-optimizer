<?php

declare(strict_types=1);

return [
    'generation_pause' => [
        'invalid_options' => 'Geben Sie --seconds zwischen 1 und 86400 sowie einen nicht leeren --token an.',
        'not_acquired' => 'Die Generierungspause konnte nicht übernommen werden; möglicherweise hält bereits ein anderer Inhaber sie.',
        'paused' => 'Die Generierung von Critical CSS in der Warteschlange wurde für :seconds Sekunden pausiert.',
        'token_required' => 'Geben Sie einen nicht leeren --token an.',
        'resumed' => 'Die Generierung von Critical CSS in der Warteschlange wurde fortgesetzt.',
        'unchanged' => 'Dieser Token besitzt keine Generierungspause; es wurde nichts geändert.',
    ],
    'status' => [
        'column_check' => 'Prüfung',
        'column_result' => 'Ergebnis',
        'column_state' => 'Status',
        'requeued' => 'Critical-CSS-Artefakte erneut eingereiht: :count.',
        'state_failed' => 'Fehlgeschlagen',
        'state_ok' => 'OK',
    ],
    'generate_critical_css' => [
        'selection_missing' => 'Ein oder mehrere ausgewählte Critical-CSS-Artefakte existieren nicht.',
        'selection_required' => 'Wählen Sie mindestens ein --artifact aus oder verwenden Sie --all.',
        'summary' => 'Ausgewählt: :selected Artefakte, generiert: :generated, geprüft: :verified, übersprungen: :skipped, fehlgeschlagen: :failed.',
    ],
    'prune_profiles' => [
        'dry_run' => 'Nur Testlauf; es wurden keine Render-Profile oder generierten Dateien gelöscht.',
        'summary' => 'Gefunden: :matched Render-Profile, davon :noncanonical Profile mit nicht kanonischer Seiten-URL; gelöscht: :deleted Profile, davon :deleted_noncanonical nicht kanonische Profile, und :files generierte Dateien entfernt. Aufbewahrung: :days Tage, Stichtag: :cutoff.',
    ],
];
