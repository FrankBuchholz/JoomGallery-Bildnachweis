# JoomGallery-Bildnachweis

Ein Joomla-Task-Plugin für **JoomGallery 4.4+**, das automatisch Rückverweise („Verwendet in: …“) in JoomGallery-Bildbeschreibungen pflegt und eine aktuelle Übersicht aller ungenutzten Bilder in einem Joomla-Beitrag generiert.

*A Joomla task plugin for **JoomGallery 4.4+** that automatically maintains backlinks ("Used in: …") in JoomGallery image descriptions and generates an up-to-date list of all unused images in a Joomla article.*

---

## Features

* **Dual Task Integration:** Erscheint sowohl im **Joomla-Task-Scheduler** (*System → Geplante Aufgaben*) als auch direkt im **JoomGallery Task Manager** (*JoomGallery → Aufgaben*).
* **Umfassende Verweiserkennung / Comprehensive Reference Detection:**
  * `{joomplu:ID}` / `{joomgallery:ID ...}` Tags in Beiträgen
  * `{joomplucat:ID}` / `{joomgallerycat:ID ...}` Kategorie-Tags in Beiträgen
  * Die Codes `joomplu:ID`, `joomgallery:ID`, `joomplucat:ID` und `joomgallerycat:ID` werden auch in html-Tags (img, a) erkannt.
  * JoomGallery-Bild-URLs in `href`/`src` von Beiträgen, z. B. `index.php?option=com_joomgallery&view=image&id=11` (auch mit `&amp;`/`&amp;amp;`) oder SEF-URLs wie `/image/11` / *JoomGallery image URLs in article links and images (plain, entity-escaped or SEF)*
  * Einleitungs- und Beitragsbilder (`image_intro`, `image_fulltext` – erkannt über URL/ID oder Dateiname)
* **Nicht-destruktive Bildbeschreibungen / Non-destructive Descriptions:** Ergänzt oder aktualisiert ausschließlich einen `<div id="crossref">`-Container in der Bildbeschreibung – bestehende Texte bleiben erhalten.
* **Übersicht ungenutzter Bilder / Unused Images Overview:** Schreibt eine nach Kategorien sortierte Liste aller nicht referenzierten Bilder (inkl. `joomplulink:`-Verlinkung und Zeitstempel) in einen definierbaren Zielbeitrag.
* **Ungenutzte Bilder / Unused images (Auswahl / choice):** *Liste in Beitrag schreiben* (Standard) oder *Bilder unveröffentlichen*. Beim Unveröffentlichen werden nur aktuell veröffentlichte, ungenutzte Bilder deaktiviert (nicht automatisch wieder veröffentlicht; Backup mit `typ` = `bild_pub`); der Beitrag wird dann nicht verwendet. Wird in keinem Beitrag auch nur eine Verwendung gefunden, wird sicherheitshalber nichts unveröffentlicht. Die „Verwendet in“-Verweise in den Beschreibungen sind über die Option *„Verwendet in“-Verweise aktualisieren* (Standard: Ja) abschaltbar; der Text davor („Verwendet in:“) ist einstellbar (Platzhalter `{links}`). / *Write list in article (default) or unpublish unused images; the article is only used for the list. The "Used in" backlinks can be switched off with the option "Update Used in backlinks" (default: yes).*
* **Probelauf / Dry-Run Mode:** Standardmäßig aktiv – simuliert den kompletten Durchlauf und schreibt detaillierte Statistiken ins Task-Log, ohne die Datenbank zu verändern.
* **Automatisches Backup / Automatic Backup:** Sichert vor jedem Schreibvorgang den ursprünglichen Zustand geänderter Bildbeschreibungen, des Zielbeitrags und des Veröffentlichungsstatus unveröffentlichter Bilder in der Tabelle `#__bildnachweis_bak`. Die Tabelle bleibt bei der Deinstallation erhalten.
* **Mehrsprachig / Multilingual:** Vollständig lokalisiert für Deutsch (`de-DE`) und Englisch (`en-GB`).

---

## Systemvoraussetzungen / Requirements

* **Joomla!:** 5.x / 6.x
* **JoomGallery:** 4.4.0 oder höher
* **PHP:** 8.1 oder höher

---

## Installation

1. Lade das aktuelle Installationspaket (`plg_task_bildnachweis_vX.X.X.zip`) aus den [Releases](../../releases) herunter.
2. Öffne im Joomla-Backend **System → Installieren → Erweiterungen** und lade die ZIP-Datei hoch.
3. Das Plugin (`Task - JoomGallery Bildnachweis`) wird bei der Erstinstallation **automatisch aktiviert** und legt direkt eine vorkonfigurierte Aufgabe im Joomla-Task-Scheduler (im sicheren Probelauf-Modus) an.

---

## Einrichtung / Configuration

1. **Zielbeitrag vorbereiten / Prepare Target Article:**
   * Lege einen Joomla-Beitrag für die Übersicht der ungenutzten Bilder an (oder öffne einen bestehenden Beitrag).
   * Füge im HTML-/Quelltext-Editor an der gewünschten Stelle folgenden Platzhalter ein:
     ```html
     <div id="crossref"></div>
     ```
   * Der Zielbeitrag wird nur bei „Liste in Beitrag schreiben“ benötigt und ist dort optional: ohne Beitrag wird keine Liste geschrieben (kein Fehler). / *The target article is only used for "Write list in article" and is optional.*
   * Wähle den Beitrag später in der Aufgabe über **Auswählen** oder lege ihn dort direkt mit **Neu** an. / *Select or create the article in the task form.*
   * Enthält der Beitrag den Platzhalter nicht (z. B. ein neu angelegter leerer Beitrag), wird die Liste beim ersten echten Lauf (kein Probelauf) am Ende des Einleitungstextes eingefügt; später wird sie dort ersetzt.
   * *The "placeholder" is this empty `<div id="crossref"></div>` in the target article: the plugin replaces it with the list of unused images on each run. The article itself is not scanned for image usage. Without an article no list is written. If the article has no placeholder, the list is appended to its introtext on the first real run (not dry run) and replaced there afterwards.*

2. **Aufgabe konfigurieren / Configure Scheduled Task:**
   * Öffne die bei der Installation automatisch angelegte Aufgabe **„JoomGallery Bildnachweis“** unter **System → Verwalten → Geplante Aufgaben** (oder direkt unter **JoomGallery → Aufgaben**). *(Falls du weitere Aufgaben benötigst, lege sie **zuerst** über **System → Geplante Aufgaben → Neu** mit dem Typ „JoomGallery: Bildnachweis aktualisieren“ an. Erst danach erscheint sie unter **JoomGallery → Aufgaben**; dort kann sie nicht direkt neu angelegt werden. / The task must be created first via System → Scheduled Tasks → New, only then it appears in JoomGallery → Tasks.)*
   * Konfiguriere die Parameter:
     * **Probelauf (Dry-Run):** Für den ersten Test auf *Ja* belassen.
     * **„Verwendet in“-Verweise aktualisieren:** *Ja* (Standard) pflegt den Verweisblock in den Bildbeschreibungen. Mit **Text vor den Beitragslinks** lässt sich der Text ändern (Platzhalter `{links}`, leer = Standardtext der Website-Sprache).
     * **Sicherung der Bildbeschreibungen** (nur sichtbar bei „Verwendet in“-Verweise = Ja) und **Sicherung Beitrag / unveröffentlichte Bilder:** *Ja* empfohlen (legt Datenbanktabelle `#__bildnachweis_bak` an). / *Two separate backup options.*
     * **Ungenutzte Bilder:** *Liste in Beitrag schreiben* oder *Bilder unveröffentlichen*. Achtung: Unveröffentlichte Bilder verschwinden auch aus der Galerie selbst und werden nicht automatisch wieder veröffentlicht, wenn sie später in einem Beitrag verwendet werden.
     * **Beitrag für ungenutzte Bilder:** (nur bei „Liste in Beitrag schreiben“, optional) Beitrag über **Auswählen** oder **Neu** festlegen.
     * **Ausführungsintervall:** Standardmäßig auf täglich (03:00 Uhr UTC) eingestellt – bei Bedarf im Tab **Ausführungsregeln** anpassen.
     * **Protokolldatei festlegen:** (Optional) Bei **Erweitert** kann eine individuelle Protokolldatei angegeben werden, z. B. `task_JoomGallery_cross_reference.log.php`.
   * Speichere die Aufgabe und führe sie über **Ausführen** testweise aus. Prüfe anschließend das Ausführungsprotokoll im Verzeichnis `/administrator/logs`.
   * Stelle **Probelauf (Dry-Run)** auf *Nein*, sobald das Ergebnis im Log passt.

---

## Styling (Optional)

Das Plugin erzeugt semantisches HTML mit eindeutigen Klassen/IDs, das du in deiner `user.css` / `custom.css` gestalten kannst:

```css
/* Verweisblock unterhalb der JoomGallery-Bildbeschreibung */
.jg-image-caption p.crossref {
    margin-top: 1rem;
    padding: 0.5rem 0.75rem;
    font-size: 0.9em;
    border-left: 3px solid currentColor;
}
```

---

## Backup-Tabelle / Database Backup Table

Bei aktivierter Backup-Option wird automatisch die Datenbanktabelle `#__bildnachweis_bak` angelegt:

| Spalte | Typ | Beschreibung |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED` | Primärschlüssel |
| `lauf` | `DATETIME` | Zeitstempel des Task-Laufs (UTC) |
| `typ` | `VARCHAR(12)` | `bild`, `bild_pub` (vorheriger Veröffentlichungsstatus in `text1`) oder `artikel` |
| `objekt_id` | `INT UNSIGNED` | ID des Bildes (`#__joomgallery`) oder Beitrags (`#__content`) |
| `text1` | `MEDIUMTEXT` | Ursprüngliche Bildbeschreibung bzw. `introtext` |
| `text2` | `MEDIUMTEXT` | `NULL` bei Bildern bzw. ursprünglicher `fulltext` bei Artikeln |


---

## Referenzen

Blog-Post bei JoomGalleryfriends: [joomgallery-bildnachweis](https://www.forum.joomgalleryfriends.net/forum/index.php?thread/633-joomgallery-bildnachweis/)

---

## Lizenz / License

Dieses Projekt steht unter der **GNU General Public License v3.0 oder höher** – siehe [LICENSE](LICENSE) für Details.