<?php

declare(strict_types=1);

return [
    'state_unverified' => 'Nicht verifiziert',
    'storage_unverified' => 'Die Beschreibbarkeit des Speichers wurde nicht verifiziert. Es wurde keine Testdatei geschrieben.',
    'storage_probe' => 'Führen Sie capell:frontend-optimizer:status --probe-storage aus, um temporäre Testdateien zu schreiben und wieder zu entfernen.',
    'artifact_state' => [
        'awaiting_first_render' => 'Wartet auf das erste Rendering im aktuellen Release. Für diese URL existieren nur Profile aus einem früheren Build, daher gibt es noch kein generiertes CSS, das beurteilt werden könnte.',
        'awaiting_bypass_hint' => 'Konfigurieren Sie den internen Bypass-Header und das Secret des HTML-Caches sowie den privaten Request-Origin, damit die Statusreparatur diese URL rendern kann, oder rufen Sie sie einmal in diesem Release auf.',
        'awaiting_overdue' => 'Wartet nach Ablauf der Karenzzeit weiterhin auf das erste Rendering im aktuellen Release. Für diese URL existieren nur Profile aus einem früheren Build.',
        'awaiting_remediation' => 'Führen Sie capell:frontend-optimizer:status --repair aus, um die URL in diesem Release zu rendern, oder rufen Sie sie einmal auf. Prüfen Sie anschließend, ob der Queue-Worker läuft.',
        'empty_disabled' => 'Die automatische Generierung von Critical CSS ist deaktiviert, daher wird nicht erwartet, dass öffentliche URLs erfasst sind.',
        'empty_failed' => 'Die automatische Generierung von Critical CSS ist aktiviert, aber es wurden keine öffentlichen URLs für die Generierung erfasst.',
        'empty_label' => 'Frontend Optimiser: Generiertes CSS für öffentliche URLs verfügbar',
        'failed' => 'Status: :state. Bytes: :bytes/:limit. Versuche: :attempts. Nächster Versuch: :next. Wiederholungen ausgeschöpft: :exhausted.',
        'generation_paused' => 'Pausiert. Ein Deployment hat die Generierung von Critical CSS pausiert, daher hat diese URL noch kein nutzbares CSS und lädt vorerst ihr vollständiges Stylesheet. Sie wird nach Ende der Pause wieder normal geprüft. Versuche: :attempts.',
        'generation_pending' => 'Wird generiert. Das Artefakt wurde kürzlich erstellt und hat noch kein nutzbares CSS, daher lädt die Seite vorerst ihr vollständiges Stylesheet. Versuche: :attempts von :limit. Nächster Versuch: :next. Dies wird zu einem Fehler, wenn innerhalb der Karenzzeit nichts generiert wird.',
        'label' => 'Frontend Optimiser: Generiertes CSS für :url bereit',
        'passed' => 'Ein validiertes Artefakt mit :bytes Byte ist vorhanden. Generierungsversuche: :attempts.',
        'truncated' => 'Beeinträchtigt: Das validierte Artefakt wurde auf die priorisierten Regeln gekürzt, die in das Inline-Budget passen. Bytes: :bytes/:limit. Versuche: :attempts.',
        'remediation' => 'Führen Sie capell:frontend-optimizer:status --repair aus, prüfen Sie, ob der Queue-Worker läuft, und kontrollieren Sie den gemeldeten Versuchs-/Backoff-Status.',
    ],
    'state_awaiting' => 'Wartet auf Rendering',
    'state_generating' => 'Wird generiert',
    'state_paused' => 'Pausiert',
    'values' => [
        'no' => 'nein',
        'not_scheduled' => 'nicht geplant',
        'yes' => 'ja',
    ],
    'artifact_storage' => [
        'failed' => 'Der Speicher für Critical-CSS-Artefakte oder Render-Profile fehlt.',
        'label' => 'Frontend Optimiser: Datenbanktabellen für generiertes CSS vorhanden',
        'passed' => 'Der Speicher für Critical-CSS-Artefakte und Render-Profile ist verfügbar.',
        'remediation' => 'Führen Sie die Capell-Migrationen aus, bevor Sie Critical-CSS-Artefakte prüfen oder reparieren.',
    ],
    'critical_css_storage' => [
        'failed' => 'Der lokale Speicherdatenträger ist für generiertes Critical CSS nicht beschreibbar.',
        'label' => 'Frontend Optimiser: Speicher für generiertes CSS beschreibbar',
        'passed' => 'Der lokale Speicherdatenträger ist für generiertes Critical CSS beschreibbar.',
        'remediation' => 'Machen Sie den konfigurierten Critical-CSS-Pfad für den Generierungs-Worker beschreibbar, damit generiertes CSS gespeichert werden kann.',
    ],
    'generator' => [
        'failed' => 'Der konfigurierte Node/Playwright-Generator für Critical CSS ist nicht bereit.',
        'label' => 'Frontend Optimiser: Werkzeuge zur CSS-Generierung verfügbar',
        'passed' => 'Der konfigurierte Node-Befehl, das Generator-Skript, das Playwright-Paket und die Browser-Programmdatei sind vorhanden.',
        'remediation' => 'Stellen Sie sicher, dass die konfigurierte Node-Binärdatei läuft, das Generator-Skript existiert, die JavaScript-Abhängigkeiten installiert sind und die Playwright-Browser-Programmdatei für den Generierungs-Worker installiert ist.',
    ],
    'manifest_storage' => [
        'failed' => 'Der lokale Speicherdatenträger ist für Render-Profile-Manifeste nicht beschreibbar.',
        'label' => 'Frontend Optimiser: Speicher für Render-Profile beschreibbar',
        'passed' => 'Der lokale Speicherdatenträger ist für Render-Profile-Manifeste beschreibbar.',
        'remediation' => 'Machen Sie den konfigurierten Manifest-Pfad für den Generierungs-Worker beschreibbar, damit Render-Profile-Manifeste gespeichert werden können.',
    ],
    'queue_driver' => [
        'failed' => 'Die automatische Generierung von Critical CSS erfordert eine dauerhafte Worker-Queue; der konfigurierte Treiber wird nicht unterstützt.',
        'label' => 'Frontend Optimiser: Hintergrund-Queue für die Generierung konfiguriert',
        'passed' => 'Die automatische Generierung von Critical CSS ist deaktiviert oder nutzt eine dauerhafte Worker-Queue.',
        'remediation' => 'Konfigurieren Sie eine Queue-Verbindung (database, redis, sqs oder beanstalkd) samt Worker, oder deaktivieren Sie die automatische Generierung von Critical CSS.',
    ],
    'renderer_binding' => [
        'failed' => 'Der Renderer für das öffentliche Asset-Manifest ist nicht an den Frontend Optimiser gebunden; Seiten werden mit dem Standard-Renderer ausgegeben und nicht optimiert.',
        'label' => 'Frontend Optimiser: Renderer für optimierte Assets aktiv',
        'passed' => 'Der Renderer für das öffentliche Asset-Manifest ist an den Frontend Optimiser gebunden.',
        'remediation' => 'Stellen Sie sicher, dass das Paket Frontend Optimiser installiert ist, damit sein Service Provider den Contract FrontendResourcePlanRenderer neu bindet.',
    ],
];
