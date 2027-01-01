# ViMi Pad — Nutzerhandbuch

Handlungsorientiertes Handbuch zum Prüfen und Nutzen von `mod_vimipad`. Jeder
Abschnitt ist als **Schritt-für-Schritt-Checkliste** angelegt. Legende:
✅ umgesetzt · 🧪 experimentell/teilweise · 🔭 geplant.

## Inhalt
- [1. Einrichtung](#1-einrichtung)
  - [1.1 Plugin installieren (Linux)](#11-plugin-installieren-linux)
  - [1.2 Globale Admin-Einstellungen](#12-globale-admin-einstellungen)
  - [1.3 Kollaboration & „WebSocket"](#13-kollaboration--websocket)
  - [1.4 KI-Subsystem aktivieren](#14-ki-subsystem-aktivieren)
  - [1.5 Aktivität anlegen](#15-aktivität-anlegen)
- [2. Darstellungsformen](#2-darstellungsformen)
  - [2.1 Zeichenfläche und Aufräumen](#21-zeichenfläche-und-aufräumen)
  - [2.2 Zwischenstände und Wiedergabe](#22-zwischenstände-und-wiedergabe)
- [3. Bewertung](#3-bewertung)
  - [3.1 Bewertung einrichten](#31-bewertung-einrichten)
  - [3.2 Rubrik / Bewertungsleitfaden](#32-rubrik--bewertungsleitfaden)
  - [3.3 Automatische Bewertungsmechanismen](#33-automatische-bewertungsmechanismen)
  - [3.4 Peer-Review](#34-peer-review)
  - [3.5 KI-gestütztes Feedback](#35-ki-gestütztes-feedback)
  - [3.6 Beiträge zu einer Abgabe](#36-beiträge-zu-einer-abgabe)
- [Verwandte Dokumente](#verwandte-dokumente)

---

## 1. Einrichtung

### 1.1 Plugin installieren (Linux)

`mod_vimipad` ist ein reines Moodle-Aktivitätsmodul — **keine Zusatz-Server-
Software**, kein Node/Python/Rust-Dienst, keine Datenbank außer der von Moodle.

```bash
# 1. Plugin nach mod/vimipad legen (Git-Clone oder ZIP entpacken)
cd /pfad/zu/moodle/mod
git clone https://github.com/ralferlebach/moodle-mod_vimipad vimipad
# oder: unzip vimipad-0.8.x.zip -d /pfad/zu/moodle/mod/

# 2. Upgrade fahren (installiert Schema + Subplugins)
php /pfad/zu/moodle/admin/cli/upgrade.php --non-interactive

# 3. Moodle-Cron sicherstellen (Gradebook, Completion, Events)
php /pfad/zu/moodle/admin/cli/cron.php
```
Die Subplugins (`vimipadform_*` Darstellungsformen, `vimipadassess_*` Scorer)
werden beim Upgrade automatisch mitinstalliert.

**Prüfen:** *Website-Administration → Plugins → Plugin-Übersicht* listet
`mod_vimipad` und darunter die `vimipadform`- und `vimipadassess`-Subplugins.

### 1.2 Globale Admin-Einstellungen

*Website-Administration → Plugins → Aktivitätsmodule → ViMi Pad*:

| Einstellung | Wirkung |
|-------------|---------|
| `arrangeiterations` ✅ | Wie lange ein Netz bei „Neu anordnen" verbessert wird (Default 500). |
| `arrangeshrink` ✅ | Ob „Neu anordnen" zu große Container auf ihre Mitglieder schrumpfen darf (Default an). |
| `pollinterval`, `polladaptive`, `pollmin`, `pollmax`, `leasetimeout` ✅ | Kollaborations-Polling (siehe 1.3). |
| `enableai` ✅ | Globaler KI-Schalter (siehe 1.4). |

### 1.3 Kollaboration & Push/WebSocket

**Basis: Polling, kein Zusatzserver nötig.** Die Zusammenarbeit läuft über
serverautoritative Operationen + adaptives Polling über den normalen
Moodle-Web-Service. Für den Regelbetrieb ist **nichts zusätzlich einzurichten**
— nur Moodle.

**So funktioniert die Zusammenarbeit:**
- Jeder Client fragt periodisch neue Operationen ab (`get_operations`) und wendet
  sie an; Positionen werden weich getweent, Presence/Locks über kurze Leases.
- Das Intervall passt sich an: aktiv → `pollmin`, ruhig → bis `pollmax`
  (wenn `polladaptive` an).
- In einem verdeckten Browser-Tab ruht die Abfrage, solange dort niemand gerade etwas
  bearbeitet. Beim Zurückkehren wird sofort nachgeholt.

**Optionaler Echtzeit-Push über Mercure (SSE) ✅.** Für niedrige Latenz kann ein
**Mercure-Hub** angebunden werden: bei aktiviertem Push publiziert der Server nach
jeder gespeicherten Änderung ein „neue Revision"-Ereignis an ein pro-Workspace-Thema; der
Editor abonniert es per `EventSource` und **weckt sofort ein Poll**, statt aufs
Intervall zu warten. Es ist rein additiv: fällt der Hub aus oder ist Push aus,
pollt der Editor normal weiter (Rückfallebene). Nur Server→Client — der Client
publiziert nie — daher **SSE, kein WebSocket**. Das Ereignis trägt nur die
Revisionsnummer; die eigentlichen Operationen holt der Client weiterhin über den
serverautoritativen `get_operations`-Pfad (dem Hub wird nicht vertraut). Die
Ereignisse sind als privat gekennzeichnet: Der Hub gibt sie nur an Abonnenten
weiter, deren Token genau diese Map nennt. Ein solches Token bekommt nur, wer die
Map öffnen darf; es gilt eine Stunde. Bricht die Verbindung ab, meldet sich der Editor ohne
Neuladen wieder an, zuerst nach zwei Sekunden, dann in wachsenden, zufällig gestreuten Abständen
bis zu einer Minute. Für jeden Versuch holt er bei Moodle ein neues Token. Wer die Map nicht
mehr öffnen darf, bekommt keines, und eine bestehende Verbindung endet. Antwortet der Hub nicht, wartet der Server
höchstens zwei Sekunden, und die Änderung ist trotzdem gespeichert. Gemeldet wird erst,
wenn alles gespeichert ist: ein Import meldet jede Map einmal am Ende, ein abgebrochener
gar nichts.

**Lohnt sich das?** Push macht das gemeinsame Arbeiten schneller, entlastet den Server aber nicht: Beim Arbeiten fallen
etwas mehr Abfragen an. Treffen viele Hinweise kurz nacheinander ein, holt eine Abfrage alles zusammen, und je langsamer
der Server antwortet, desto größer werden die Abstände. Sinnvoll für kleine Gruppen, die gleichzeitig an einer Map arbeiten,
wenn der Server Reserven hat. **Empfehlung:** Push ausgeschaltet lassen, bis die eigene Anlage gemessen ist. Auf einem Server mit zwei
Kernen und acht PHP-Prozessen war bei 40 Personen, die im selben Moment schreiben, die Grenze von 1500 ms gerade noch eingehalten, für mehr
ist keine Reserve da. Messung: [`tests/load/README.md`](../tests/load/README.md).

**Warum Mercure:** ein einzelnes, eigenständiges Go-Binary (Caddy-basiert, mit
eigenem TLS) — **keine Abhängigkeit von nginx oder Apache**, keine mitgelieferte
Server-Software. Das Plugin publiziert per HTTP-POST, der Browser abonniert per
`EventSource`.

**Mercure unter Linux einrichten:**
```bash
# 1. Mercure-Binary holen (Beispiel; aktuelle Release-URL prüfen)
curl -sSL -o mercure.tar.gz \
  https://github.com/dunglas/mercure/releases/latest/download/mercure_Linux_x86_64.tar.gz
tar xzf mercure.tar.gz && sudo mv mercure /usr/local/bin/

# 2. Als systemd-Dienst betreiben (eigenes TLS via Caddy, eigener Port, Hostname von Moodle)
sudo tee /etc/systemd/system/mercure.service >/dev/null <<'EOF'
[Service]
Environment=MERCURE_PUBLISHER_JWT_KEY=DEIN_GEHEIMNIS
Environment=MERCURE_SUBSCRIBER_JWT_KEY=DEIN_GEHEIMNIS
Environment=SERVER_NAME=moodle.example.com:8443
Environment="MERCURE_EXTRA_DIRECTIVES=protocol_version_compatibility 8\ncors_origins https://moodle.example.com"
ExecStart=/usr/local/bin/mercure run
Restart=always
[Install]
WantedBy=multi-user.target
EOF
sudo systemctl enable --now mercure
```
- **`MERCURE_PUBLISHER_JWT_KEY` = `MERCURE_SUBSCRIBER_JWT_KEY` = dasselbe Geheimnis**,
  das du unten als Plugin-`pushjwtkey` einträgst (HS256).
- **`protocol_version_compatibility 8`** ist bei Mercure 1.x nötig. Das Plugin verwendet
  Token, Abfrageparameter und Cookie der 0.x-Schnittstelle. Ohne diese Einstellung lehnt
  ein Hub der Version 1.x alles ab, und der Editor fragt weiter im Intervall ab. Die
  fertigen Programme des Mercure-Projekts können das; wer selbst baut, braucht die
  Build-Tags `deprecated_topic` und `deprecated_claim`. Geprüft ist das Zusammenspiel mit
  Mercure 1.1.10.
- Die Direktive **`anonymous`** nicht setzen; das Plugin braucht sie nicht. Ist sie gesetzt,
  bekommt jemand ohne Token trotzdem keine Ereignisse des Plugins, weil sie privat sind.
- **`cors_origins`** auf die Moodle-Herkunft setzen (für das `EventSource`-Abo mit
  Credentials), wenn der Hub einen anderen Port hat als Moodle.
- Der Subscriber-Token wird als Cookie `mercureAuthorization` gesendet, und der Browser
  schickt es nur an den Hostnamen von Moodle. Der Hub muss daher **unter demselben
  Hostnamen** erreichbar sein: per Reverse-Proxy unter der Moodle-Herkunft oder auf einem
  eigenen Port. Eine Subdomain wie `hub.example.com` genügt nicht. Die Wahl des
  Reverse-Proxys (falls genutzt) ist deine Infrastruktur; das Plugin ist davon unabhängig.

**Im Plugin konfigurieren** (*Website-Administration → … → ViMi Pad*):

| Einstellung | Wert |
|-------------|------|
| `pushenabled` | an |
| `pushendpoint` | öffentliche Hub-URL zum **Abonnieren**, z. B. `https://moodle.example.com:8443/.well-known/mercure` |
| `pushpublishurl` | optional: interne **Publish**-URL (z. B. `http://127.0.0.1:PORT/.well-known/mercure`); leer → nutzt `pushendpoint` |
| `pushpublishinsecure` | nur anhaken, wenn `pushpublishurl` im eigenen Netz ohne Verschlüsselung erreicht wird |
| `pushjwtkey` | dasselbe Geheimnis wie die JWT-Keys des Hubs |

`pushendpoint` muss mit `https://` beginnen, weil der Browser dorthin ein Token schickt.
`http://localhost` geht nur, wenn auch Moodle selbst unter `localhost` läuft, also zum
Ausprobieren. Auch `pushpublishurl` braucht `https://`, denn Moodle schickt dorthin ein
Token, mit dem sich Änderungen melden lassen (fünf Minuten gültig). Ausnahmen: Der Hub läuft
auf dem Moodle-Server (`127.0.0.1`), oder `pushpublishinsecure` ist angehakt, etwa für
`http://mercure:3000/…` zwischen zwei Containern. Moodle prüft das Zertifikat und folgt keiner
Weiterleitung. Passt etwas nicht, bleibt Push aus, und der Editor fragt im Intervall ab.
Moodle legt das Geheimnis lesbar in
seiner Konfiguration ab, wie andere Passwörter für Dienste. Das Thema einer Map enthält eine
Kennung der Moodle-Instanz (`vimipad/<Kennung>/workspace/<Nummer>`), sodass sich zwei
Instanzen einen Hub teilen können.

Moodle sperrt von sich aus Anfragen an interne Adressen und an andere Ports als 80 und
443 (*Website-Administration → Sicherheit → HTTP-Sicherheit*). Liegt die Publish-URL
dort, zum Beispiel auf `127.0.0.1`, müssen Adresse und Port freigegeben sein.

**Prüfen:** Zwei Nutzer in einer geteilten Map; eine Änderung des einen erscheint
beim anderen **nahezu sofort** (statt erst nach dem Poll-Intervall). Bei
gestopptem Mercure-Dienst funktioniert die Zusammenarbeit unverändert weiter,
nur wieder mit Poll-Latenz. Läuft der Dienst wieder, ist der Editor spätestens nach gut
einer Minute neu angemeldet, ohne dass jemand die Seite neu lädt.

### 1.4 KI-Subsystem aktivieren

ViMi Pad ruft KI **ausschließlich über Moodles AI-Subsystem** auf (kein direkter
Provider-Zugriff im Plugin).

1. *Website-Administration → KI (AI) → Anbieter*: einen Provider einrichten
   (z. B. den von Moodle mitgelieferten) und die Aktion **generate text**
   erlauben.
2. Im Plugin `enableai` global anschalten (1.2).
3. Pro Aktivität `aienabled` setzen (1.5).

**Prüfen:** In einer Bewertung erscheint der Button für den KI-Feedback-Entwurf
(3.5). Ist eine der drei Ebenen aus (Provider / `enableai` / `aienabled`), bleibt
er verborgen.

### 1.5 Aktivität anlegen

*Kurs → Material/Aktivität anlegen → ViMi Pad*. Relevante Felder:

| Feld | Bedeutung |
|------|-----------|
| **Name** | Titel der Aktivität. |
| **Standard-Profil** (`defaultprofile`) ✅ | Darstellungsform (siehe [2](#2-darstellungsformen)). |
| **Bearbeitungsmodus** (`collaborationmode`) ✅ | Einzeln / Gruppe / ganzer Kurs. Siehe [Wechsel des Bearbeitungsmodus](#wechsel-des-bearbeitungsmodus). |
| **KI aktiv** (`aienabled`) ✅ | KI-Feedback-Entwurf in der Bewertung erlauben. |
| **Peer-Review** (`peerreviewmode`) ✅ | Peer-Review-Ebene einschalten (siehe [3.4](#34-peer-review)). |
| **Mindestknoten / -relationen** (`minnodes`, `minrelations`) ✅ | Umfangsvorgaben; Grundlage für Abschlussregeln. |
| **Verfügbarkeit** ✅ | Standard-Moodle: Fristen/Sichtbarkeit. |

Bewertungsmethode (Punkte/Rubrik/Leitfaden) wird wie bei anderen Aktivitäten im
Abschnitt **Bewertung** des Formulars bzw. über *Erweiterte Bewertung* gesetzt
(siehe [3.2](#32-rubrik--bewertungsleitfaden)).

#### Wechsel des Bearbeitungsmodus

Eine Map behält ihre Art: Sie gehört einer Person, einer Gruppe oder allen. Wird der
Bearbeitungsmodus geändert, bleiben die bisherigen Maps erhalten, lassen sich aber nur
noch lesen. Das gilt für alle, auch für Administratorinnen und Administratoren, und für
jeden Weg: Bearbeiten, Anordnen, Sperren, Journal, Import und Abgabe. Lesen darf eine
solche Map, wem sie gehört, und wer bewertet; die frühere gemeinsame Map eines Kurses nur,
wer bewertet. Eine eigene Seite dafür gibt es nicht. Lehrende sehen im Bericht,
dass es sie gibt; den Inhalt liefert der Export unter
`/mod/vimipad/export.php?cmid=…&workspaceid=…`, die Nummer steht in der Adresse des Berichts. Bereits abgegebene Maps können weiter bewertet werden. Wird der alte Modus
wieder eingestellt, geht es mit den alten Maps weiter wie zuvor.

#### Einzelne Maps bei getrennten Gruppen

Gelten für die Aktivität getrennte Gruppen, erreicht eine bewertende Person ohne Zugriff auf
alle Gruppen (`moodle/site:accessallgroups`) nur die Mitglieder der eigenen Gruppen: in der
Auswahl, beim Ansehen, beim Export, in der Liste der Abgaben und beim Bewerten. Personen
ohne Gruppe erreicht sie nicht. Das Formular setzt den Gruppenmodus bei Einzelarbeit auf
„Keine Gruppen“; getrennte Gruppen entstehen dort durch eine Änderung auf der Kursseite
oder durch einen Gruppenmodus, den der Kurs vorschreibt.

#### Abgaben von Gruppen bei getrennten Gruppen

Dasselbe gilt für die Abgaben gemeinsamer Maps. Wer bewertet und keinen Zugriff auf alle
Gruppen hat, sieht und bewertet nur, was die eigenen Gruppen abgegeben haben. Die Bewertung
bekommen die Mitglieder, für die abgegeben wurde, auch wenn jemand die Gruppe inzwischen
verlassen hat. Eine Abgabe, deren Gruppe gelöscht wurde, erscheint für alle mit Zugriff auf
alle Gruppen als „Gelöschte Gruppe“ mit den Namen der damaligen Mitglieder.

#### Termine und Zurücksetzen

Abgabetermin und letzter Abgabetermin stehen im Kalender und auf dem Dashboard, solange noch
etwas abzugeben ist. Mit einem neuen Kursbeginn verschieben sie sich, auch beim
Wiederherstellen einer Sicherung.

Beim Zurücksetzen eines Kurses gibt es vier Möglichkeiten. Jede schließt ein, was von ihr
abhängt. Einstellungen, Musterlösung und Rubrik bleiben immer.

| Auswahl | Weg ist | Es bleibt |
|---|---|---|
| Alle Maps | Maps, Verlauf, Journale, Abgaben, Bewertungen, Peer-Reviews | – |
| Alle Abgaben | Abgaben, Bewertungen, Peer-Reviews | Maps, wieder bearbeitbar |
| Bewertungen und Rückmeldungen | Punkte, Rückmeldungen, ausgefüllte Rubriken, Kommentare zur Map, KI-Entwürfe | Abgaben, neu bewertbar, und Peer-Reviews |
| Alle Peer-Reviews | Peer-Reviews | alles andere |

„Alle Bewertungen löschen“ im Abschnitt zu den Bewertungen wirkt wie die dritte Zeile, denn
Moodle holt sich die Bewertungen aus der Aktivität.

---

## 2. Darstellungsformen

Jede Form ist ein `vimipadform`-Subplugin und deklariert Verbinderstil,
Bifurkation und ihr Layout-Verhalten (Richtung/Ordnung) selbst.

**Umgesetzt ✅**

| Profil | Charakter | Layout-Verhalten |
|--------|-----------|-----------------------------|
| **Concept Map** | Begriffe + benannte Relationen | Geschwisterordnung horizontal, keine erzwungene Richtung |
| **Mindmap** | zentraler Knoten, radiale Äste | zyklischer Ordnungserhalt um Hubs |
| **Strukturbaum** | Hierarchie | gerichtet abwärts, Geschwister links→rechts |
| **Semantisches Netz** | frei vernetzt | frei (nur Kante + Abstoßung) |
| **Bubble Map** | zentraler Begriff, Attribut-Bläschen | zyklischer Ordnungserhalt |
| **Timeline** (Zeitstrahl) | Ereignisse auf einer Zeitachse | gerichtet →, 1D-Linien-Confinement |
| **Argument Map** (Argumentkarte) | Behauptung + Stütz-/Angriffsgründe | gerichtet ↑, Ordnung →, Angriffe repellieren |
| **Flow chart** (Flussdiagramm) | gerichteter Prozess in Ebenen | gerichtet ↓, Rang-Layering, orthogonale Verbinder |
| **Affinity board** (Affinitätsdiagramm) | Notizen in Clustern | ungerichtet, Cluster-Kohäsion je Container |
| **Fishbone** (Fischgrätendiagramm) | Ursache-Wirkung mit Rückgrat | gerichtete Spine →, alternierende Gräten |
| **Causal / system map** (Wirkungsdiagramm) | gerichtetes Netz mit Rückkopplungen | frei, gerichtete Relationen, geschwungen |
| **Venn / Mengen** | Elemente in (überlappenden) Mengen | Mengen = Container, Cluster-Kohäsion, Schnittmengen |
| **Ontologie** (Wissensnetz) | typisierte Wissensrelationen | is-a gerichtet, part-of eng gebunden, assoziiert neutral |
| **System dynamics** (Bestands-Fluss-Diagramm) | Bestände, Raten und Einflüsse nach Meadows | Flüsse eng gekoppelt →, Einflüsse locker, Rollen-Palette |

**Typisierte Relationen:** Mehrere Formen bieten feste Relationstypen: Argumentkarte *Stütze*/*Angriff*,
Wirkungskarte *positiv (+)*/*negativ (−)*, Ontologie und semantisches Netz
*is-a*/*Instanz-von*/*part-of*/*hat-Eigenschaft*/*assoziiert*, Flussdiagramm
*Abfolge*/*Ja*/*Nein*. Einige wirken beim Aufräumen: Welche Relationen die Anordnung führen und wie lang sie
werden, legt das Subplugin der Form fest ([`design/tidying-up.md`](design/tidying-up.md)).

**So wählen/prüfen Sie eine Form:**
1. Beim Anlegen unter **Standard-Profil** wählen (1.5).
2. Im Editor Knoten/Relationen anlegen; **Aufräumen → Neu anordnen** ordnet gemäß dem Profil.
3. In der **Container-Formleiste** lassen sich Container-Formen (Rechteck/
   abgerundet/Ellipse) einstellen.

---

### 2.1 Zeichenfläche und Aufräumen

- Die Zeichenfläche hat **keinen Rand**. Wird ein Element an die Kante gezogen, läuft der Ausschnitt mit.
- **Einpassen** zeigt die gesamte Map. **100 %** stellt die reguläre Größe her, die Bildmitte bleibt, wo sie ist. Beides
  gibt es auch bei Maps, die nur angezeigt werden. Umsehen ändert weder die Map noch die Ansicht anderer.
- **Aufräumen** gibt es in zwei Arten, jeweils für die gesamte Map oder die Auswahl:

| Art | Wirkung |
|---|---|
| **Behutsam aufräumen** | verschiebt nur, was anderem im Weg ist |
| **Neu anordnen** | berechnet die Anordnung aus der Struktur der Map |

- Auswählen: Klick mit Umschalt oder Strg, oder die Schaltfläche **Mehrere Elemente auswählen** (auch mit Tastatur und Finger).
- Inhalte von Containern bleiben darin, Gesperrtes bleibt liegen. Geht etwas nicht auf, ändert sich nichts, und die
  Meldung nennt die Elemente, an denen es liegt.
- Aufräumen ist **ein** Schritt und lässt sich mit einem Klick zurücknehmen.

### 2.2 Zwischenstände und Wiedergabe

1. Reiter **Journal & Abgabe** → **Aktuellen Stand festhalten**. Das ist keine Abgabe: Nichts wird gesperrt, bewertet
   oder abgeschlossen, und in einer Galerie erscheint der Stand nicht. Je Map sind 200 Zwischenstände möglich.
2. In der Liste **Stände der Map** lässt sich jeder Stand anzeigen oder bis zu ihm abspielen, auch von einem anderen
   Stand aus.
3. Die Wiedergabe geht Schritt für Schritt vor, nennt, wer etwas getan hat, und hebt hervor, was sich geändert hat.
   Bis zu 60 Sekunden zwischen zwei Schritten laufen in der gewählten Geschwindigkeit. Längere Abstände werden durch eine
   Pause ersetzt: keine, 1 Sekunde, 3 Sekunden oder flexibel.

Lehrende finden die Wiedergabe auch bei der Abgabe im Reiter **Bewertung**. In einer Galerie gibt es keine Wiedergabe.

---

## 3. Bewertung

Grundprinzip: **snapshot-basiert**. Bewertet wird ein eingefrorener Stand (Nodes,
Relationen, Container, Layout, Autor, Metadaten), damit spätere Bearbeitung den
Bewertungsgegenstand nicht verändert. KI bewertet **nicht** endgültig — sie
unterstützt die Formulierung.

### 3.1 Bewertung einrichten

1. **Bewertungsmethode** im Aktivitätsformular wählen: Punkte, Rubrik oder
   Bewertungsleitfaden (siehe [3.2](#32-rubrik--bewertungsleitfaden)).
2. Optional **Mindestumfang** (`minnodes`/`minrelations`) und **Abschlussregeln**
   (z. B. „bewertet") setzen.
3. Optional **KI** ([1.4](#14-ki-subsystem-aktivieren)) und/oder **Peer-Review**
   ([3.4](#34-peer-review)) einschalten.
4. Lernende bearbeiten und **reichen ein** → es entsteht ein Snapshot.

**Bewerten (Lehrende):** Registerkarte **Grading** der Aktivität → Einreichung
öffnen → Note + Feedback vergeben → speichern. Note fließt ins **Gradebook**;
mit den Abschlussregeln verknüpfbar. Lehrende können eine Einreichung zur
Weiterbearbeitung wieder **freigeben**.

**Gemeinsam einreichen (Gruppen):** Wenn die Aktivität eine Bestätigung aller
Mitglieder verlangt, zählen dabei nur Mitglieder, die einreichen dürfen und deren
Einschreibung aktiv ist. Mindestumfang und andere Einreichungsvorgaben gelten auch
hier; eine zu kleine Map lässt sich nicht einreichen. Zugestimmt wird immer dem Stand, der
zu sehen ist. Ändert danach jemand die Map, verfallen alle Zustimmungen, und die Gruppe
beginnt neu. Verschieben zählt nur als Änderung, wenn dadurch ein Element in einen anderen
Container gerät. Auch eine andere Diagrammform der Aktivität nimmt Zustimmungen zurück.
Wer die Seite vorher geöffnet hat und dann starten, zustimmen oder abbrechen will, bekommt
eine Meldung und sieht zuerst den neuen Stand. Webservices schicken dafür den Wert
`statetoken` mit, den `get_consensus_status` liefert; ohne ihn gibt es keine Zustimmung.
Eine abgegebene Map lässt sich auch nicht mehr verschieben. Das Journal zeigt dazu die Map,
um die es geht, als Zeichnung und in Worten. Wer im Editor noch einen älteren Stand vor Augen
hatte, sieht dort den aktuellen und stimmt diesem zu, keinem anderen.

**Punkte:** Punkte müssen eine Zahl zwischen 0 und dem Höchstwert sein. Ein leeres Feld
heißt „keine Bewertung“ und ist etwas anderes als 0. Alles andere wird mit einer Meldung
abgelehnt, und nichts ändert sich. Feedback ohne Punkte ist möglich und erreicht die
Lernenden. Bei einer gemeinsamen Map bekommen nur Mitglieder eine Bewertung, die abgeben
dürfen; wer eine Gruppe nur betreut, bekommt keine.

**Wieder öffnen:** Öffnet eine Lehrkraft eine Abgabe wieder, ist sie keine Abgabe mehr. Sie
fehlt in der Abgabenliste, in Live-Galerien und bei den offenen Peer-Reviews, bis die Map neu
abgegeben wird. Eine Galerie mit gespeicherten Kopien folgt bei der nächsten Aktualisierung.
Ohne Note lässt sie sich so lange nicht bewerten; eine vergebene Note bleibt und lässt sich
berichtigen. Jede Abgabe wird mit ihrem Zeitpunkt für sich gespeichert, auch frühere bleiben
erhalten. Als Abgabe zählt immer nur die letzte.

**Gesperrte Elemente (Vorlagen):** Lehrende können Elemente sperren, zum Beispiel in
einer vorgegebenen Map. Lernende können gesperrte Elemente nicht ändern und die Sperre
nicht aufheben, auch nicht über einen Import. Ein Element mit einer gesperrten
Relation lässt sich nicht löschen, weil die Relation mit verschwände. Wenn die
Einstellung `lockmodeforlearners` an ist, dürfen auch Lernende sperren und entsperren.

**Bericht:** Der Bericht zeigt nur Maps, deren Gruppe die betrachtende Person öffnen
darf. Wer alle Gruppen sehen darf, sieht alle.

### 3.2 Rubrik / Bewertungsleitfaden

ViMi Pad baut **keine eigenen Rubriken** — es nutzt Moodles Kern
`gradingform` (Rubric/Marking Guide):

1. Aktivität → *Bewertung* → **Bewertungsmethode = Rubrik** (oder
   Bewertungsleitfaden).
2. *Erweiterte Bewertung* → Rubrik-Kriterien und Punktstufen definieren (oder
   Vorlage laden).
3. Beim Bewerten (3.1) erscheint die Rubrik im Grading-Panel; die Gesamtpunktzahl
   geht ins Gradebook.

### 3.3 Automatische Bewertungsmechanismen

Automatische Verfahren sind `vimipadassess`-Subplugins („Scorer"). Sie liefern
**Hilfsanzeigen/Vorschläge**, keine endgültige KI-Benotung. Jeder Scorer
deklariert, welche Profile er unterstützt.

| Scorer (`vimipadassess_*`) | Verfahren | Braucht Musterlösung |
|----------------------------|-----------|----------------------|
| **reference** ✅ | F1 über Begriffe + Propositionen gegen eine Musterlösung | ja |
| **structure** ✅ | Strukturmetriken (Knoten/Tiefe/Cross-Links/isolierte Knoten) | nein |
| **tree** ✅ | Tree-Edit-Distanz (nur Baum-Profile) | ja |
| **text** ✅ | textbasierter Abgleich | ja |
| **sms** ✅ | SMS-nahe Struktur-Metrik | teils |
| **llm** 🧪 | KI-Scoring über Moodles AI-Subsystem (on demand) | optional |

**So nutzen Sie sie:**
1. Eine Einreichung als **Musterlösung markieren** (Referenz-Snapshot) — für die
   referenzbasierten Scorer.
2. Im Grading-Panel einen Scorer anstoßen (einzeln oder „alle bewerten"); das
   Ergebnis erscheint als Kennzahl neben der Einreichung.
3. Die Zahlen sind **Entscheidungshilfe** für die manuelle Note/Feedback, nicht
   die Note selbst.

**Grenzen der KI-Bewertung (`llm`):** Der Text der Map geht an den KI-Dienst der
Website, und Lernende haben ihn geschrieben. Er wird als fremdes Material
gekennzeichnet, trotzdem kann er die KI beeinflussen. Deshalb setzt die KI nie eine
Note; sie macht einen Vorschlag, und die Lehrperson entscheidet. Angenommen wird nur
eine Antwort mit genau einer ganzen Zahl von 0 bis 100. Bei jeder anderen Antwort
steht in der Bewertung, dass es keinen Vorschlag gibt und warum. Ein Vorschlag von
0 Punkten ist davon klar zu unterscheiden.

Fachlicher Hintergrund und weitere geplante Verfahren:
[`design/assessment_architecture.md`](design/assessment_architecture.md).

### 3.4 Peer-Review

Ebenen-Modell auf Snapshots (kein eigenes Modul):

1. In der Aktivität **`peerreviewmode`** einschalten (1.5).
2. Nach der Einreichungsphase **Reviewer zuteilen** (Snapshots werden Gutachtenden
   zugewiesen; Status *allocated*).
3. Gutachtende vergeben je Snapshot **Score + Kommentar** (Status *submitted*).
4. Lehrende sehen das **Aggregat** (Anzahl, Mittelwert, Median, offene Reviews)
   im Peer-Review-Panel und beziehen es in die Note ein.

Bei getrennten Gruppen begutachten sich nur Mitglieder derselben Gruppe. Früher über Gruppen
hinweg zugeteilte Reviews lassen sich dann nicht mehr öffnen; einfach neu zuteilen.

> 🔭 Der Vollausbau (5-Phasen-Modell Einrichtung→Bearbeitung→Begutachtung→
> Bewertung→geschlossen, Kalibrierung, Gewichtung) ist als Premium-Subplugin
> `vimipadreview_peerplus` nach 1.0 vorgesehen.

### 3.5 KI-gestütztes Feedback

Der KI-Workflow **unterstützt** das Schreiben elaborierter Rückmeldungen; die KI
sendet **nie** ungeprüft an Lernende.

1. Voraussetzung: Provider + `enableai` + `aienabled` aktiv ([1.4](#14-ki-subsystem-aktivieren)).
2. Lehrende öffnen einen Snapshot, vergeben ggf. Rubrik-Punkte/Notizen.
3. Das System extrahiert eine **datensparsame** Textrepräsentation der Map und
   erzeugt über Moodles AI-Subsystem einen **Feedback-Entwurf**.
4. Lehrende **prüfen, editieren, übernehmen** — erst die freigegebene Version wird
   als Feedback gespeichert.

**Prüfen:** Ohne konfigurierten Provider bzw. bei ausgeschaltetem `enableai`/
`aienabled` ist der Entwurfs-Button nicht verfügbar; mit allen drei aktiv liefert
er einen editierbaren Textvorschlag.

### 3.6 Beiträge zu einer Abgabe

Wer eine Abgabe bewerten darf, kann darunter die **Beiträge** abrufen: Schritte nach Art, Tage, Elemente und Texte jeder
Person bis zu dieser Abgabe, dazu der Vergleich mit der Gruppe und den anderen Maps der Aktivität. Import und
Aufräumen zählen als je ein Schritt.

Die Zahlen sind Einträge eines Protokolls. Sie sagen nichts über Qualität und nichts darüber, wessen Idee etwas war. Eine
Note wird daraus nicht berechnet. Lernende sehen die Auswertung nicht.

---

## Verwandte Dokumente
- Roadmap & Versionsplanung: [`roadmap.md`](roadmap.md)
- Bewertungs-Architektur (Scorer, Verfahren): [`design/assessment_architecture.md`](design/assessment_architecture.md)
- Öffentliche API / abgeleitete Plugins: [`design/public-api.md`](design/public-api.md)
- Aufräumen: [`design/tidying-up.md`](design/tidying-up.md)
- Nicht-CI-Tests (JMeter/k6/Playwright): [`testing/non-ci-tests.md`](testing/non-ci-tests.md)
- Testumgebung aufsetzen: [`dev/moodle-test-environment-setup.md`](dev/moodle-test-environment-setup.md)
- Barrierefreiheit: [`design/barrierearmut.md`](design/barrierearmut.md)
