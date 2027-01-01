# Public API (stable contract)

> Stand: 0.7.27. Diese Oberfläche ist ab 0.7.27 als *stabil* zugesagt: die
> Signaturen werden über Minor-Releases hinweg nicht brechend geändert.
> Alles unter `\mod_vimipad\local\*` ist Implementierung ohne Stabilitäts-
> garantie und darf sich frei ändern.

Abgeleitete Plugins (`qtype_vimipad`, `datafield_vimipad`, Block-/Kursformat-
Viewer, eigenständige Einbettungen) dürfen ausschließlich gegen die hier
beschriebene Oberfläche programmieren und müssen
`$plugin->dependencies = ['mod_vimipad' => ...]` in ihrer `version.php`
deklarieren.

## PHP: `\mod_vimipad\api\*`

Dünne, stabile Fassaden, die an die internen Services delegieren.

### `\mod_vimipad\api\ids`

Erzeugung und Validierung stabiler Element-Ids (Präfix + 12 Hex).

- `ids::new_node_id(): string`
- `ids::new_relation_id(): string`
- `ids::new_container_id(): string`
- `ids::is_valid(string $value, ?string $kind = null): bool`

### `\mod_vimipad\api\map`

Rekonstruktion eines Map-Zustands aus dem Operation-Log. Führt bewusst *keine*
Zugriffskontrolle durch: wer die Fassade über das Web anbietet, muss vorher
selbst Kontext/Capability prüfen.

- `map::state_at(int $workspaceid, int $revision): array`
  liefert `['nodes' => [...], 'relations' => [...], 'containers' => [...]]`
  (jeweils lebende stdClass-Records bei dieser Revision).
- `map::current_value(int $workspaceid, string $profile): array`
  liefert den **aktuellen** normalisierten Wert einer vorhandenen Map, mit
  derselben Struktur wie Snapshot und Export (alle drei entstehen im selben
  Code): `profile`, `revision`, `nodes`, `relations`, `containers`,
  `memberships`, `layout` (Positionen **und** Größen, sonst `null`), `metadata`.
  Direkt JSON-kodierbar und für die Nur-Lese-Anzeige geeignet. Rein lesend: legt
  weder Workspace noch Snapshot an und ändert Revision, Layout und
  Operationslog nicht. Ein unbekannter Workspace löst eine Exception aus.

### `\mod_vimipad\api\workspaces`

Beantwortet, welche Maps jemand nach den Regeln der Aktivität sehen darf
(Zusammenarbeitsmodus, Gruppenmodus, Gruppierung, Rechte, Aktivitätsschalter).
Abgeleitete Plugins fragen hier, statt diese Regeln nachzubauen, und rufen erst
danach `map::current_value()` auf.

- `workspaces::viewable(int $cmid, int $userid, int $limit = 0): stdClass[]`
  liefert die vorhandenen sichtbaren Maps (`id`, `userid`, `groupid`,
  `revision`, `timemodified`, `profile`), legt aber nie eine an.
- `workspaces::can_view(int $workspaceid, int $userid): bool`
  ist genau dann wahr, wenn `viewable()` die Map aufführt.
- `workspaces::existing(int $cmid, int[] $ids): int[]`
  sagt, welche der genannten Maps es noch gibt, ohne Rücksicht auf Rechte. Damit
  entscheidet ein anderes Plugin, was es von sich aus löscht.

Maps von Gruppen außerhalb der Gruppierung der Aktivität sind geschlossen, hier wie
in der Aktivität selbst und auch für ihre Mitglieder. Sie bleiben gespeichert und
öffnen sich wieder, sobald die Gruppe wieder teilnimmt.
Das Bewertungsrecht allein öffnet keine aktuelle Map einer fremden Gruppe; bewertet
wird der eingereichte Stand.

### `\mod_vimipad\api\submissions`

Dieselbe Frage für Abgaben. Wer Abgaben anderswo zeigt, fragt hier und baut keine
eigene Regel, damit eine Map nicht an einer Stelle verborgen und an der anderen offen ist.

- `submissions::visible(int $cmid, int $userid, int $limit = 0): stdClass[]`
  liefert die Abgaben, die jemand sehen darf (`id`, `userid`, `groupid`, `mapjson`), bei
  einem Limit die neuesten. Ohne `mod/vimipad:view` ist die Liste leer. Ob die Aktivität
  verborgen oder gesperrt ist, prüft der Aufrufer am Kursmodul.
- `submissions::existing(int $cmid, int[] $ids, ?int $userid): int[]`
  sagt, welche der genannten Abgaben es aus Sicht dieser Person noch gibt. Eine Abgabe, die
  durch eine neuere ersetzt wurde, ist für alle fort, die die neuere sehen dürfen.
- `submissions::reference(int $cmid, int $userid): ?string` liefert die Musterlösung, wenn
  die Person bewerten darf, sonst `null`; `submissions::has_reference(int $cmid): bool`.

### `\mod_vimipad\api\score`

Kontextfreie Bewertung einer Map gegen eine Referenz-Map. Die öffentliche Naht
über die interne Assessment-Engine (die `vimipadassess_*`-Subplugins): ein
abgeleitetes Plugin (Fragetyp, Peer-Review) bewertet damit identisch zur
Aktivität, ohne interne Klassen anzufassen und ohne Scoring zu duplizieren.
Beide Maps sind die serialisierte Snapshot-JSON, die der ViMi-Pad-Editor
exportiert (Knoten mit `stableid`/`label`/`content`, Relationen mit
`sourceid`/`targetid`/`label`, optional Container/Memberships). Kein Kontext,
keine Aktivitätsinstanz, kein DB-Zugriff nötig.

- `score::against_reference(string $responsejson, string $referencejson, string $scorerkey = 'reference', int $matchmode = self::MATCH_EXACT): ?array`
  liefert `['score' => float, 'partscores' => [...], 'concepts' => [...],
  'propositions' => [...], 'metrics' => [...], 'informational' => bool]` oder
  `null`, wenn die Eingaben unbrauchbar sind (ungültiges JSON oder Scorer nicht
  installiert).
  Verlangt wird nur, was die Referenz enthält: Ohne Relationen in der Referenz
  zählen allein die Begriffe. Eine identische Map erreicht immer die volle Wertung.
  Wer zwei gleichrangige Maps vergleicht, sollte beide Richtungen bewerten.
- `score::fraction(string $responsejson, string $referencejson, string $scorerkey = 'reference', int $matchmode = self::MATCH_EXACT): ?float`
  Bequemer Wrapper, der nur die Gesamtzahl (0.0-1.0) zurückgibt. `null`, wenn die
  Eingaben unbrauchbar sind oder der Scorer keine Wertung abgibt, sondern nur eine
  Übersicht (`informational`).
- `score::reference_scorers(): string[]` - Keys der installierten,
  referenzbasierten Scorer (ohne referenzfreie und ohne KI-Scorer).
- Konstanten `MATCH_EXACT`, `MATCH_FUZZY`, `MATCH_TOKEN` wählen die
  Label-Matching-Strategie.

## Das Feld `content` eines Knotens

Jeder Knoten hat neben `label` ein Feld `content` (Text, höchstens 50 000 Zeichen, `contentformat` ist
immer `FORMAT_HTML`). Der Editor bietet dafür keine Eingabe an. Das Feld ist trotzdem Teil des Vertrags und
bleibt es bis mindestens zur nächsten Hauptversion:

- **Woher es kommt:** aus Importdateien, aus Webservice-Aufrufen (`node_create`, `node_update`) und aus
  Sicherungen.
- **Wer es liest:** der Bewerter `text` (Textähnlichkeit von Erläuterungen), die Suche des Datenbankfelds, die
  Datenschutzauskunft sowie `map::current_value()`, Snapshot, Export und Sicherung.
- **Was zugesichert ist:** Es geht bei Bearbeitung, Duplizieren, Rückgängigmachen, Wiederherstellen des Verlaufs,
  Export und Import nicht verloren und wird nie still gelöscht. Wer es ausgibt, behandelt es als nicht
  vertrauenswürdiges HTML und reinigt es mit `format_text()`; ViMi Pad selbst gibt es nirgends aus.
- **Wie es enden dürfte:** nur mit einem Upgrade-Schritt, der vorhandene Inhalte übernimmt, und einer Ankündigung
  im CHANGELOG eine Version vorher.

## PHP: `\mod_vimipad\profile\*`

Kontextfreie Profilvalidierung: benötigt *keinen* Moodle-Aktivitätskontext
und keine gespeicherte vimipad-Instanz.

### `\mod_vimipad\profile\profiles`

- `profiles::all(): string[]` - alle bekannten Profil-Keys.
- `profiles::exists(string $profile): bool`
- `profiles::form_configs(string $expected, string ...$maps): array` - die Formkonfigurationen zu den Maps, die
  gleich gezeigt werden, nach Profil. Jede Map wird damit nach ihrer eigenen Form gezeichnet, auch wenn der
  Host eine andere erwartet hat (seit 1.2.0).
- `profiles::form_config(string $profile): array` - vollständige Formkonfig
  (`profile`, `name`, `allowedshapes`, `defaultshape`, `line`, `bifurcation`);
  für unbekannte Profile ein sicherer Fallback.
- `profiles::is_shape_allowed(string $profile, string $shape): bool`
- `profiles::clamp_shape(string $profile, ?string $shape): string` - erzwingt
  eine für das Profil gültige Form (Default, wenn unzulässig/null).

## JavaScript: einbettbarer Editor

AMD-Modul `mod_vimipad/editor_lazy`, Default-Export mit drei Entrypoints. Jeder
nimmt ein DOM-Element und eine Config.

### `mount(element, config)`

Vollständiger Editor. `config`:

- `cmid: number` (erforderlich)
- `groupid?: number`, `initialView?: 'canvas' | 'list'`, `readonly?: boolean`,
  `targetUserid?: number`
- `callService?: ServiceTransport` - **austauschbarer Persistenz-Adapter**;
  fehlt er, wird der eingebaute fetch-Client gegen `service.php` genutzt.
- `getString?: (key: string) => string | undefined` - i18n-Resolver.

### `mountValue(element, config)`

Für Hosts, die die ganze Map als **einen selbst-enthaltenen Wert** speichern
(Fragetyp-Attempt, Datenbankfeld) statt als lebende Aktivitäts-Workspace. Der
Editor wird an einen In-Memory-Transport gebunden; der Host bekommt den
serialisierten Wert per `onChange` und spiegelt ihn typischerweise in ein
verstecktes Formularfeld. `config`: `value` (Start-Map), `onChange`
(nach jeder Änderung), optional `profile`, `readonly`, `initialView`,
`getString`. Rückgabe: ein Handle mit `getValue()` / `getState()`.

Der serialisierte Wert hat dieselbe Snapshot-Form wie der Aktivitaets-Export,
läuft also durch diesen Transport zurück und ist direkt ueber
`\mod_vimipad\api\score` bewertbar.

### `mod_vimipad/editor_strings`

Single source of truth der Editor-String-Schlüssel. Exportiert `STRING_KEYS`
(die Liste) und `load(): Promise<(key) => string>` — einen fertigen getString-
Resolver. Einbettende Hosts können ihn nutzen, statt die Liste zu duplizieren
(alternativ laden sie die Strings serverseitig via `strings_for_js`).

### `createValueTransport(valuejson, options)`

Die Primitive hinter `mountValue`: liefert `{transport, getValue, getState}`.
`options`: `profile`, `onChange`, `readonly`.

### `mountRevision(element, config)` / `mountPlayer(element, config)`

Schreibgeschützte Einzel-Revisions-Ansicht bzw. animierter Replay. `config`:
`cmid`, `workspaceid`, `revision` (Player zusätzlich `maxRevision`), plus
optional `callService`/`getString` wie oben.

### Persistenz-Adapter: `ServiceTransport`

```ts
type ServiceTransport = (methodname: string, args: Record<string, unknown>) => Promise<unknown>;
```

Ein Host, der den Editor außerhalb einer normalen Aktivitätsseite einbettet,
stellt diese eine Funktion bereit und beantwortet damit die
`mod_vimipad_*`-Serviceaufrufe (mindestens `get_workspace`; für schreibende
Nutzung zusätzlich `apply_operation`, `save_layout`, Lock-Aufrufe). So lässt
sich die Persistenz frei austauschen (eigener Endpoint, In-Memory, Test-Stub),
ohne den Editor selbst zu ändern.

## Teststatus

Der Contract ist durch Tests abgesichert: `api_profiles_test`, `api_map_test`,
`api_score_test`
(PHP) sowie `embed_mount.test.ts` und `value_transport.test.ts` (wertgebundene Persistenz).


**Peer review on the scoring facade.** Peer comparison needs no new entry point:
`\mod_vimipad\api\score::fraction($reviewermap, $authormap)` scores one map
against another (reviewer-vs-author or peer-vs-peer). To combine several peer
fractions into one grade, `score::aggregate_fractions(array $fractions, string
$method)` offers `AGG_MEAN`, `AGG_MEDIAN` and `AGG_TRIMMED` (drop one lowest and
one highest, then mean); values are clamped to 0.0-1.0 and non-numeric entries
ignored, empty input yields null.
