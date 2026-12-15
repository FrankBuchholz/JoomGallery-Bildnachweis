# JoomGallery-Bildnachweis

Ein Joomla-Task-Plugin für **JoomGallery 4.4+**, das automatisch Rückverweise („Verwendet in: …“) in JoomGallery-Bildbeschreibungen pflegt und eine aktuelle Übersicht aller ungenutzten Bilder in einem Joomla-Beitrag generiert.

*A Joomla task plugin for **JoomGallery 4.4+** that automatically maintains backlinks ("Used in: …") in JoomGallery image descriptions and generates an up-to-date list of all unused images in a Joomla article.*

---

## Features

* **Dual Task Integration:** Erscheint sowohl im **Joomla-Task-Scheduler** (*System → Geplante Aufgaben*) als auch direkt im **JoomGallery Task Manager** (*JoomGallery → Aufgaben*).
* **Umfassende Verweiserkennung / Comprehensive Reference Detection:**
  * `{joomplu:ID}` Tags in Beiträgen
  * `{joomplucat:ID}` Kategorie-Tags in Beiträgen
  * Die Codes `joomplu:ID` und `joomplucat:ID` werden auch in html-Tags (img) erkannt.
  * Einleitungs- und Beitragsbilder (`image_intro`, `image_fulltext` – erkannt über URL/ID oder Dateiname)
* **Nicht-destruktive Bildbeschreibungen / Non-destructive Descriptions:** Ergänzt oder aktualisiert ausschließlich einen `<div id="crossref">`-Container in der Bildbeschreibung – bestehende Texte bleiben erhalten.
* **Übersicht ungenutzter Bilder / Unused Images Overview:** Schreibt eine nach Kategorien sortierte Liste aller nicht referenzierten Bilder (inkl. `joomplulink:`-Verlinkung und Zeitstempel) in einen definierbaren Zielbeitrag.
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
   * Notiere dir die **Beitrags-ID**.
   * Wenn keine ID angegeben wird oder der Beitrag den Platzhalter nicht enthält, dann wird keine Liste erstellt.

2. **Aufgabe anlegen / Create Scheduled Task:**
   * Navigiere zu **System → Verwalten → Geplante Aufgaben → Neu** (Danach ist die Aufgabe auch bei **JoomGallery → Aufgaben** zu sehen und kann auch dort ausgeführt werden.)
   * Wähle den Aufgabentyp **„JoomGallery: Bildnachweis aktualisieren“** (*JoomGallery: Update Image References*).
   * Konfiguriere die Parameter:
     * **Probelauf (Dry-Run):** Für den ersten Test auf *Ja* belassen.
     * **Sicherung anlegen:** *Ja* empfohlen (legt Datenbanktabelle `#__bildnachweis_bak` an).
     * **Beitrags-ID für ungenutzte Bilder:** ID des zuvor vorbereiteten Beitrags eintragen.
     * **Protokolldatei festlegen:** (Optional) Bei **Erweitert** kann eine individuelle Protokolldatei angegeben werden, z.B. task_JoomGallery_cross_reference.log.php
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
| `typ` | `VARCHAR(12)` | `bild` oder `artikel` |
| `objekt_id` | `INT UNSIGNED` | ID des Bildes (`#__joomgallery`) oder Beitrags (`#__content`) |
| `text1` | `MEDIUMTEXT` | Ursprüngliche Bildbeschreibung bzw. `introtext` |
| `text2` | `MEDIUMTEXT` | `NULL` bei Bildern bzw. ursprünglicher `fulltext` bei Artikeln |


---

## Referenzen

Blog-Post bei JoomGalleryfriends: [joomgallery-bildnachweis](https://www.forum.joomgalleryfriends.net/forum/index.php?thread/633-joomgallery-bildnachweis/)

---

## Lizenz / License

Dieses Projekt steht unter der **GNU General Public License v3.0 oder höher** – siehe [LICENSE](LICENSE) für Details.