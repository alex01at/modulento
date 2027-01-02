<?php

declare(strict_types=1);

// What a new website's legal pages begin with, as drafts (Install\LegalPages).
// "✎" marks what has to be filled in or decided; while one is left, the
// administration keeps reminding.
return [
    'imprint' => [
        'title' => 'Impressum',
        'slug' => 'impressum',
        'body' => <<<'HTML'
            <p>✎ Das ist eine Vorlage und keine Rechtsberatung. Ergänzt alle Stellen mit einem Stift, löscht, was auf euch nicht zutrifft, und lasst den Text prüfen. Löscht danach auch diesen Absatz.</p>
            <h2>Verantwortlich für diese Website</h2>
            <p>{name}<br>✎ Straße und Hausnummer<br>✎ Postleitzahl und Ort<br>✎ Land</p>
            <h2>Kontakt</h2>
            <p>E-Mail: {email}<br>✎ Telefonnummer</p>
            <h2>Vertretung und Register</h2>
            <p>Vertreten durch: ✎ Name und Funktion, zum Beispiel Obfrau oder Vorsitzender<br>Register: ✎ Bezeichnung und Nummer, zum Beispiel ZVR-Zahl oder Vereinsregister mit Gericht<br>Umsatzsteuer-ID: ✎ Nummer, falls vorhanden</p>
            <h2>Zweck und inhaltliche Verantwortung</h2>
            <p>✎ Zweck des Vereins oder Gegenstand des Unternehmens<br>Für den Inhalt verantwortlich: ✎ Name und Anschrift</p>
            HTML,
    ],
    'privacy' => [
        'title' => 'Datenschutzerklärung',
        'slug' => 'datenschutz',
        'body' => <<<'HTML'
            <p>✎ Das ist eine Vorlage und keine Rechtsberatung. Ergänzt alle Stellen mit einem Stift, löscht, was auf euch nicht zutrifft, und lasst den Text prüfen. Löscht danach auch diesen Absatz.</p>
            <h2>Wer verantwortlich ist</h2>
            <p>{name}<br>✎ Anschrift<br>E-Mail: {email}</p>
            <h2>Besuch der Website</h2>
            <p>Beim Aufruf einer Seite verarbeitet der Server technische Angaben wie IP-Adresse, Zeitpunkt, aufgerufene Seite und Browser, damit die Website ausgeliefert werden kann und sicher bleibt. Rechtsgrundlage ist unser berechtigtes Interesse an einem sicheren Betrieb (Art. 6 Abs. 1 lit. f DSGVO). Gespeichert werden diese Angaben ✎ Dauer, beim Anbieter des Servers erfragen.</p>
            <p>Den Server betreibt in unserem Auftrag: ✎ Name und Anschrift des Anbieters.</p>
            <h2>Cookies</h2>
            <p>Die Website setzt ein technisch notwendiges Cookie, damit Formulare und die Anmeldung funktionieren. Es wird gelöscht, wenn du den Browser schließt. Wählst du „Angemeldet bleiben“, kommt ein weiteres dazu, das dich wiedererkennt.</p>
            <p>✎ Weitere Cookies und eingebundene Dienste nennen, zum Beispiel Karten, Videos oder Statistik. Sonst diesen Absatz löschen.</p>
            <h2>Konto</h2>
            <p>Für ein Konto speichern wir E-Mail-Adresse, Passwort in verschlüsselter Form und was du selbst einträgst. Wir brauchen das, damit du die Website nutzen kannst (Art. 6 Abs. 1 lit. b DSGVO). Wird das Konto gelöscht, löschen wir auch diese Angaben, soweit keine gesetzliche Aufbewahrungspflicht besteht.</p>
            <h2>Mitglieder</h2>
            <p>✎ Nur für Vereine, sonst diesen Abschnitt löschen: Von Mitgliedern verarbeiten wir die Angaben, die wir für die Mitgliedschaft brauchen, zum Beispiel Name, Anschrift, Geburtsdatum, Kontaktdaten, Beiträge und Bankverbindung (Art. 6 Abs. 1 lit. b DSGVO). Fotos und Namen veröffentlichen wir nur mit Einwilligung (Art. 6 Abs. 1 lit. a DSGVO), die jederzeit widerrufen werden kann. ✎ Nennen, an wen Daten weitergegeben werden, zum Beispiel an einen Verband, und wie lange sie nach dem Austritt gespeichert bleiben.</p>
            <h2>Kontakt und Formulare</h2>
            <p>Schreibst du uns eine E-Mail oder schickst ein Formular ab, verarbeiten wir deine Angaben, um dein Anliegen zu bearbeiten (Art. 6 Abs. 1 lit. b oder f DSGVO). ✎ Nennen, wie lange Anfragen gespeichert bleiben.</p>
            <h2>Deine Rechte</h2>
            <p>Du kannst Auskunft über deine Daten, Berichtigung, Löschung, Einschränkung der Verarbeitung und Übertragung verlangen, der Verarbeitung widersprechen und eine Einwilligung jederzeit widerrufen. Schreib uns dafür an {email}. Außerdem kannst du dich bei der Datenschutzbehörde beschweren: ✎ Name und Website der zuständigen Behörde.</p>
            <p>Stand: ✎ Datum</p>
            HTML,
    ],
];
