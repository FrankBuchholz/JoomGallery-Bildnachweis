# JoomGallery-Bildnachweis

Ein Joomla-Task-Plugin für **JoomGallery 4.4+**, das automatisch Rückverweise („Verwendet in: …“) in JoomGallery-Bildbeschreibungen pflegt und eine aktuelle Übersicht aller ungenutzten Bilder in einem Joomla-Beitrag generiert.

*A Joomla task plugin for **JoomGallery 4.4+** that automatically maintains backlinks ("Used in: …") in JoomGallery image descriptions and generates an up-to-date list of all unused images in a Joomla article.*

---

## Features

* **Dual Task Integration:** Erscheint sowohl im **Joomla-Task-Scheduler** (*System → Geplante Aufgaben*) als auch direkt im **JoomGallery Task Manager** (*JoomGallery → Aufgaben*).
* **Umfassende Verweiserkennung / Comprehensive Reference Detection:**
  * `{joomplu:ID}` / `{joomgallery:ID ...}` Tags in Beiträgen
  * `{joomplucat:ID}` / `{joomgallerycat:ID ...}` Kategorie-Tags in Beiträgen
  * JoomGallery-Bild-URLs in `href`/`src` von Beiträgen, z. B. `index.php?option=com_joomgallery&view=image&id=11` (auch mit `&amp;`/`&amp;amp;`) oder SEF-URLs wie `/image/11` / *JoomGallery image URLs in article links and images (plain, entity-escaped or SEF)*
  * Einleitungs- und Beitragsbilder (`image_intro`, `image_fulltext` – erkannt über URL/ID oder Dateiname)
* **Nicht-destruktive Bildbeschreibungen / Non-destructive Descriptions:** Ergänzt oder aktualisiert ausschließlich einen `<div id="crossref">`-Container in der Bildbeschreibung – bestehende Texte bleiben erhalten.
* **Übersicht ungenutzter Bilder / Unused Images Overview:** Schreibt eine nach Kategorien sortierte Liste aller nicht referenzierten Bilder (inkl. `joomplulink:`-Verlinkung und Zeitstempel) in einen definierbaren Zielbeitrag.
* **Ungenutzte Bilder / Unused images (Auswahl / choice):** *Liste in Beitrag schreiben* (Standard) oder *Bilder unveröffentlichen*. Beim Unveröffentlichen werden nur aktuell veröffentlichte, ungenutzte Bilder deaktiviert (nicht automatisch wieder veröffentlicht; Backup mit `typ` = `bild_pub`); der Beitrag wird dann nicht verwendet. Die „Verwendet in“-Verweise in den Beschreibungen sind über die Option *„Verwendet in“-Verweise aktualisieren* (Standard: Ja) abschaltbar; der Text davor („Verwendet in:“) ist einstellbar (Platzhalter `{links}`). / *Write list in article (default) or unpublish unused images; the article is only used for the list. The "Used in" backlinks can be switched off with the option "Update Used in backlinks" (default: yes).*
* **Probelauf / Dry-Run Mode:** Standardmäßig aktiv – simuliert den kompletten Durchlauf und schreibt detaillierte Statistiken ins Task-Log, ohne die Datenbank zu verändern.
* **Automatisches Backup / Automatic Backup:** Sichert vor jedem Schreibvorgang den ursprünglichen Zustand geänderter Bildbeschreibungen und des Zielbeitrags in der Tabelle `#__bildnachweis_bak`.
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
3. Aktiviere das Plugin unter **System → Verwalten → Plugins** (`Task - JoomGallery Bildnachweis`).

---

## Einrichtung / Configuration

1. **Zielbeitrag vorbereiten / Prepare Target Article:**
   * Lege einen Joomla-Beitrag für die Übersicht der ungenutzten Bilder an (oder öffne einen bestehenden Beitrag).
   * Füge im HTML-/Quelltext-Editor an der gewünschten Stelle folgenden Platzhalter ein:
     ```html
     <div id="crossref"></div>
     ```
   * Der Zielbeitrag wird nur bei „Liste in Beitrag schreiben“ benötigt und ist dort optional: ohne Beitrag wird keine Liste geschrieben (kein Fehler). / *The target article is only used for "Write list in article" and is optional.*
   * Wähle den Beitrag später in der Aufgabe über **Auswählen** oder lege ihn dort direkt mit **Neu** an (*select or create the article in the task form*).
   * Wenn keine ID angegeben wird, wird keine Liste erstellt. Enthält der Beitrag den Platzhalter nicht (z. B. ein neu angelegter leerer Beitrag), wird die Liste beim ersten echten Lauf (kein Probelauf) am Ende des Einleitungstextes eingefügt; später wird sie dort ersetzt.
   * *The "placeholder" is this empty `<div id="crossref"></div>` in the target article: the plugin replaces it with the list of unused images on each run. The article itself is not scanned for image usage. Without an article ID no list is written. If the article has no placeholder (e.g. a newly created empty article), the list is appended to its introtext on the first real run (not dry run) and replaced there afterwards.*

2. **Aufgabe anlegen / Create Scheduled Task:**
   * Die Aufgabe muss **zuerst** unter **System → Geplante Aufgaben → Neu** angelegt werden. Erst danach erscheint sie unter **JoomGallery → Aufgaben**; dort kann sie nicht direkt neu angelegt werden.
   * *The task must be created **first** via **System → Scheduled Tasks → New**. Only then it appears in **JoomGallery → Tasks**; it cannot be created from there directly.*
   * Wähle den Aufgabentyp **„JoomGallery: Bildnachweis aktualisieren“** (*JoomGallery: Update Image References*).
   * Konfiguriere die Parameter:
     * **Probelauf (Dry-Run):** Für den ersten Test auf *Ja* belassen.
     * **Sicherung der Bildbeschreibungen** (nur sichtbar bei „Verwendet in“-Verweise = Ja) und **Sicherung der Aktion für ungenutzte Bilder** (Zielbeitrag bzw. Veröffentlichungsstatus): *Ja* empfohlen (legt Datenbanktabelle `#__bildnachweis_bak` an). / *Two separate backup options.*
     * **Beitrags-ID für ungenutzte Bilder:** ID des zuvor vorbereiteten Beitrags eintragen.
   * Speichere die Aufgabe und führe sie über **Ausführen** testweise aus. Prüfe anschließend das Ausführungsprotokoll.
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