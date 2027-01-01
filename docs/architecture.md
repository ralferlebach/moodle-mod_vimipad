Architecture
============

ViMi Pad keeps a map as data, not as a picture. Everything else follows from that: working together,
replaying how a map grew, comparing it with a reference solution, and freezing it for grading.

Who does what
-------------

| Actor | Does | Decided by |
|---|---|---|
| Learner | edits a map alone, in a group or with the course; writes a journal; hands in, if necessary together; reviews maps of others | `editown`, `editgroup`, `comment`, `submit`, `peerreview` |
| Teacher | looks at submissions, writes annotations, grades, opens a submission again, sets the reference solution, allocates reviews, asks the AI service for a draft | `grade`, `useai`, `manageprofiles` |
| Supporter | looks at or edits the maps of all groups without grading | `viewallgroups`, `editallgroups` |
| Administrator | sets the site-wide defaults, the push service and whether AI may be used | site administration |
| Moodle | runs the task that removes expired locks, backs up, restores, resets, exports and deletes personal data | core |
| Other plugins | show maps, use them as answers and entries | `\mod_vimipad\api` |

The parts
---------

| Part | Where | Task |
|---|---|---|
| Pages | `view.php`, `report.php`, `classes/local/page/`, `classes/local/output/` | find out what somebody may do, process forms, print |
| Web services | `db/services.php`, `classes/external/` | everything the editor asks for |
| Access rules | `classes/local/access.php` | the only place that decides about maps and submissions |
| Services | `classes/local/service/` | the work itself: operations, layout, locks, import, snapshots, grading, journal, reviews |
| Editor | `js/src/`, built into `amd/build/editor_lazy.min.js` | canvas and list view, React |
| Diagram forms | `form/`, subplugins `vimipadform_*` | shapes, connectors and relation types of a form, and how it is tidied up |
| Scorers | `assess/`, subplugins `vimipadassess_*` | compare a map with a reference or describe it |
| Interface for other plugins | `classes/api/`, `classes/profile/` | see [design/public-api.md](design/public-api.md) |

A change, from the browser to the others
----------------------------------------

1. The editor sends one operation (say, `node_create`) and the revision it knows.
2. The web service checks the session, the context, the right to edit this very map, and the payload.
3. `operation_service` takes the write lock of the map. If the revision is not the current one, it refuses. It
   changes the element, writes the operation into the log and raises the revision, all in one transaction.
4. The others ask for news every few seconds, or are told by the push service that there are some. They get
   the logged operation. The history of a map is replayed from the same log.

A hint of the push service leads to one request that fetches everything there is. Hints that arrive meanwhile wait for the next one, which comes
after a second at the earliest, and later if the server answers slowly (`poll_client.ts`). The timer begins anew each time.

If the push service is away, the editor polls and tries to connect again at growing distances. For each attempt it asks
`get_push_subscription` for a new token, which only somebody gets who may read the map at that moment.

Positions, sizes and routes of lines are not revisions. They are saved apart, with a history of their own. A row of it
says which revision it belongs to and how it came about: edited, undone, redone, imported or tidied up. What
belongs together has the same `batch` in both logs.

A new node is stored together with its place: `apply_operation` takes a change of the layout along, in the same transaction and
as one step. So nobody gets to see a node without its place, or gives the same place away. Where that is, is worked out in
the browser (`js/src/graph/insertion.ts`).

Tidying up is worked out in the browser and stored by `apply_arrangement` in one transaction, containers included. The
server refuses it if the map has changed since, or if somebody holds one of the elements. See [design/tidying-up.md](design/tidying-up.md).

States and the player
---------------------

A state is a place in both histories: a revision, and a row of the layout. Interim states (`vimipad_savepoint`) and
submissions know theirs. `history_service` hands out the steps between two of them in the order in which they
happened, in portions, and the player goes through the pictures that follow from them. The first and the last picture are
the stored states themselves, so gaps in an old history can never change them. Names are looked up when
the player asks, with the rights of that moment.

`contribution_service` counts the same steps for whoever grades a submission, up to that submission. It stores nothing.

A submission is a copy: `snapshot_service` freezes elements, layout and, for a group, its members. It locks
the map. What is graded, scored, reviewed and shown in galleries is this copy. If a teacher opens it again, it is
no submission any more until the map is handed in anew.

Data
----

`db/install.xml` describes all tables. A map is a row in `vimipad_workspace`, with its elements in
`vimipad_node`, `vimipad_relation`, `vimipad_container` and `vimipad_membership`. An element that is deleted
stays as a marked row, so that undoing brings back the same one. Elements have ids that never change
(`node_` and twelve hexadecimal digits); export, backup and the other plugins refer to them.

The time comes from `\mod_vimipad\local\clock`, which asks the clock of Moodle. Tests can stop it.

How a map looks
---------------

There is one drawing component, `CanvasView`, for the editor and for everything that shows a map, in all four plugins.
Where a map is only shown, the page brings the forms along that its maps need (`form_configs()`), because an activity may have
another form by now than a map from last week. `tests/fixtures/representation/` has maps with every shape, connector and form
and what they have to look like, and PHPUnit, Jest and Playwright compare every way to the screen with it.

Interfaces to the outside
-------------------------

| Interface | Direction | Description |
|---|---|---|
| Web services `mod_vimipad_*` | in | For the editor, by way of Moodle's AJAX endpoint with session and session key. `db/services.php` lists them with the rights they need. |
| Files as JSON and XML | in and out | Format 1, at most 5 MB. An import takes all of a file or nothing. |
| Backup and restore | in and out | Moodle's format, `backup/moodle2/` |
| `\mod_vimipad\api`, `\mod_vimipad\profile` | in | For the three satellites and others |
| JavaScript `mod_vimipad/*` | in | Mounting the editor on a value, for the question type and the database field |
| Gradebook, completion, calendar, events, privacy | out | Moodle's interfaces |
| Push service (Mercure), optional | out | https; topic and revision number of a map that has changed, signed with a key from the settings. Browsers subscribe with a token for this one map. |
| AI service, optional | out | Moodle's AI subsystem; the submitted map, the task and the notes of the teacher |
| Mail to the administrator | out | Once, when the plugin is installed on a running site. See below. |

A mail after the installation
-----------------------------

`db/install.php` sends the site administrator one mail when the plugin is added to a running site. This is
on purpose: the mail says that the plugin is there and that teachers can add activities from now on, since nothing
has to be switched on for that. It goes to nobody else, contains the name and the address of the site only, and
leaves by the mail settings of the site.
No mail is sent while Moodle itself is being installed, so automatic installations are quiet, nor after an update. If it
cannot be sent, the installation goes on.
