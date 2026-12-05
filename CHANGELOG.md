# Changelog

## 1.2.0
- Datensatz-Quellen: neue Einstellung „URL-Profile von Tabelle“. Liegt das Profil des url-Addons (oder von virtual_urls) auf einer anderen Tabelle mit denselben IDs, typisch einer Datenbank-View, gelten dessen Schemata jetzt auch für die YForm-Tabelle. Vorher waren solche Datensätze nicht verlinkbar: Der Picker zeigte keine URL, `yform://`-Links lösten nicht auf.
- Datensatz-Listen: Ist die Spalte `status` eine Relation (Verweis auf eine Statustabelle), werden Datensätze nicht mehr grau als offline dargestellt.

## 1.1.0
- Medien verlinken: Button „Medium auswählen“ oben rechts im Overlay, wenn ein Editor (CKEditor 5, TinyMCE, MForm, Builder) einen Link wählt. Öffnet MediaPlace, ohne MediaPlace den klassischen Medienpool; Ergebnis ist `/media/datei`. Abbrechen führt zurück zur Linkmap. Ersetzt den Tab „Medienpool“ des alten TinyMCE-Linkpopups, der mit dem Overlay nicht mehr erreichbar war.
- TinyMCE: Durchsuchen bei einem bestehenden `/media/`-Link öffnet die Medienauswahl direkt und liefert den vollständigen Pfad. Mit MediaPlace kam vorher nur der Dateiname zurück.
- Neue Einstellung „Medien im Link-Dialog anbieten“ (Default an), sichtbar nur mit Medienpool-Recht.
- JS-API: `LM.pickMedia()`, `LM.mediaAvailable()`, Option `media`; Bridge `rex5LinkmapBridge.pickMedia()`.

## 1.0.1
- Datensatz-Quellen: Eine Bezeichnung ohne Platzhalter (z. B. „Künstler“) stand in jeder Zeile gleich – sie wird jetzt ignoriert, es gilt die automatische Bezeichnung (name/title …). Die Einstellungsseite warnt beim Speichern.
- Datensatz-Listen: Eine konfigurierte Spalte entfällt nur noch, wenn die Bezeichnung genau sie zeigt (Vorlage „{spalte}“ oder automatisch). Vorher fehlte z. B. „name“ in der Liste, obwohl die Bezeichnung gar nicht „name“ zeigte; bei „{name} {nachname}“ bleibt „name“ als Spalte erhalten.
- Einstellungen: Spalte heißt „Bezeichnung (Vorlage)“, Hilfetext mit Beispielen.

## 1.0.0
- Erlaubte URL-Schemata pro Tabelle (Datensatz-Quellen): nur angehakte Profile im Picker und bei der Auflösung
- Kategorien direkt auswählen (Startartikel) über einen Haken neben dem Pfeil, in der Mehrfachauswahl als Markierung
- Kategorie-Picker: Option `categoriesOnly`, Widget `data-lm-categories`, YForm-Option, Bridge `pickCategory()` – nur Kategorien sichtbar, Wert = Startartikel
- Kategorie-Picker: „Kategorie übernehmen“ im Footer nimmt die geöffnete Kategorie (auch nach Auswahl im Baum)
- Gesperrte Kategorien und Artikel zeigen ein rotes Schloss-Symbol (Baum, Liste, Suche, Verlauf), Offline-Elemente sind grau
- accessdenied: vererbte Sperren (Option „Kategoriestatus vererben“) werden im Picker als gesperrt angezeigt
- Classic-Bridge und Takeover-Popup: robust gegen doppelte Feld-IDs (z. B. Builder-Zähler, die je AJAX-Request bei 1001 beginnen, kopierte Blöcke) – geschrieben wird ins Feld beim zuletzt geklickten Button, sonst ins sichtbare Duplikat, statt blind per getElementById() ins erste
- Datensatz-Listen: Relationen, Auswahlfelder und andere YForm-Typen werden wie in der YForm-Datenliste aufgelöst, Datum/Datum-Zeit in der Kurzform (intlDate/intlDateTime), Sortierung bleibt auf der Rohspalte; Demo-Tableset mit Rubriken-Relation und Datum/Zeit-Feld
- „Datensatz bearbeiten“ öffnet zuverlässig ein neues Fenster, auch auf YForm-Seiten (pjax-Ausnahme)
- Datensatz-Listen: Sprachwahl nur bei Tabellen mit konfigurierter Sprachspalte, Link-Spalte zeigt nur die Art der URL (Schema-Label), alle URLs im Tooltip
- Overlay-Picker als Ersatz für das klassische Linkmap-Popup (Strukturbaum mit Live-Filter, Artikelsuche, Verlauf, Favoriten, Mehrfachauswahl, Tastaturbedienung, Dark Mode)
- yrewrite-Domain-Filter (Kopfzeile), Domain-Badges im Baum, in Suche und Verlauf
- Umleitung von `openLinkMap()`, `openREXLinklist()` und `newLinkMapWindow()` inkl. Popup-kompatiblem Rückgabeobjekt (CKE5, TinyMCE, MForm, Builder)
- Takeover von `?page=linkmap` mit Nachbildung des klassischen Opener-Vertrags
- JS-API `window.LM`, Bridge `window.rex5LinkmapBridge`, Widget `<input class="lm-widget">`
- PHP-Widget-Renderer `FriendsOfRedaxo\Linkmap\Widget::render()` als gemeinsame Basis für YForm, MForm, Builder und eigene Module
- YForm-Werttyp `linkmap` (Einzel-/Mehrfachauswahl, Startkategorie, Domain; Speicherformat wie `be_link`, inkl. Löschsperre, Listenansicht und Suche)
- Rechte `linkmap[history]` und `linkmap[all_changes]`, Favoriten pro Benutzer
- `rex:selectLink`/Callbacks liefern nur den Artikelnamen (ohne „[ID]“); das Core-Format bleibt nur in REX_LINK_NAME/REX_LINKLIST
- Status-Erweiterungen (`ART_STATUS_TYPES`/`CAT_STATUS_TYPES`, z. B. „gesperrt“ aus accessdenied) mit eigenem Label und Icon
- Datensatz-Quellen: YForm-Tabellen im Picker (Sidebar „Datensätze“, tabellarische Listenansicht mit sortierbaren Spalten, Suche, Paginierung, Tabellenkonfiguration), `SourceProviderInterface`/`SourceRegistry` für weitere Quellen
- Linkformat `yform://tabelle/id[?scheme=…]`, Schema-Auswahl im Picker bei mehreren Profilen, Bridge `pickDataset()`
- `LinkResolver` mit `SchemeRegistry` (url-Addon, virtual_urls ab 1.2.0, Extension Point `LINKMAP_RESOLVE_URL`, URL-Template), Frontend-OUTPUT_FILTER für `yform://`, optional Altformate
- lm-widget und YForm-Werttyp mit Link-Format (`redaxo://`, `yform://`) und Quellenauswahl
- Relation-Modus: Widget `data-lm-table`, `Widget::render([... 'table' => ...])`, YForm-Werttyp `linkmap_relation`, Overlay-Option `lockContainer` (feste Tabelle, Datensatz-ID, keine Struktur)
- „Neuer Datensatz“ und „Datensatz bearbeiten“ (YForm-Formular im neuen Fenster, CSRF) sowie „Liste neu laden“ in der Tabellenansicht
- Demo nutzt zufällige vorhandene Artikel und eine bestehende YForm-Tabelle
- Verwaltung als Unterseiten von „System“ (System → Linkmap: Einstellungen, Demo, Hilfe), kein eigener Menüpunkt
- Demo-Seite neu aufgebaut; optionales Demo-Tableset „REDAXO-News“ mit Installieren/Entfernen, YForm-Beispiele erst danach
