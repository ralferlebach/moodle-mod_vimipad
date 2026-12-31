Security
========

This document says what ViMi Pad protects, against whom and by what, and what it does not. It is the
assurance case of the plugin and is revised for every release with a new number in the middle
(1.2, 1.3 and so on). How to report a problem is in SECURITY.md.

What users can expect
---------------------

1. A map, a journal, a submission, a review and a grade are only shown to people who may see them by the
   roles, groups and settings of the activity.
2. Only those who may change something can change it, and what they change has their name in the log.
3. Text that somebody writes is shown as text. It never runs in the browser of others.
4. A refused or failed step leaves everything as it was.
5. Nothing leaves the site unless an administrator has switched on the push or the AI service.

What users cannot expect
------------------------

* Whoever may see a map can copy it. An export has no protection of its own.
* A teacher sees what learners wrote for teachers, and administrators see everything that is in the database.
* A learner can write names or other personal data into a map. It is stored, exported and, if a teacher asks for an
  AI draft, sent to the AI provider like any other text.
* What an AI service answers can be wrong, and a map can contain sentences that try to influence it. The
  answer is therefore a proposal that a teacher has to read and accept. It never becomes a grade by itself.
* Peer reviews name nobody, but in a small group people may guess who wrote what.

Where trust ends
----------------

| Border | What comes in | Not trusted |
|---|---|---|
| Browser to web service or form | operations, layouts, texts, ids, files | everything, also from teachers |
| File to import | a map | structure, ids, types, sizes, references |
| Backup to restore | maps, submissions, grades, rubrics | ids and settings; the restore itself needs rights in Moodle |
| Other plugin to `\mod_vimipad\api` | ids, maps | maps; the caller has to check the context, see public-api.md |
| AI service | text, a number of points | everything |
| Push service | nothing | gets no content |

Likely threats, and what stands against them
--------------------------------------------

| Threat | Countermeasure | Where | Tests |
|---|---|---|---|
| Reading or changing the map of others by guessing its number | every request binds the map to the activity and asks one class for access; checked again under the lock | `external/helper.php`, `local/access.php` | `group_access_test`, `external_returns_test`, `import_hardening_and_read_access_test` |
| Script in a label, comment or feedback | texts are kept as typed and escaped where they are shown; React and `s()`; types and ids are identifiers | `local/operation/operation_type.php`, `local/output/` | `free_text_test`, `grading_panel_test`, browser stories T3, S2, S3 |
| A link or a foreign page makes somebody do something | changes only by POST and with the session key | `local/policy/request_policy.php` | `request_policy_test`, `grading_panel_test` |
| Overwriting somebody else's work | revision number, write lock, transaction, leases | `local/service/operation_service.php`, `local/lock/` | `operation_service_test`, collaboration stories |
| Going around the lock of a submission | the lock is read inside the write lock, for every kind of change | same, `import_service.php`, `layout_service.php` | `reopened_submission_test`, story T2 |
| Damaged or malicious file | size limit, no network and no entities in XML, everything is checked before anything is changed | `import_service.php` | `import_service_test`, `import_all_groups_test` |
| Huge maps or endless lists | limits for elements, texts and files; pages for lists | `local/policy/limits.php` | `limits_test`, `pagination_test` |
| SQL injection | Moodle's database interface with bound values | everywhere | Semgrep rules, CodeQL for JavaScript |
| Requests to internal addresses through the push setting | https only, unless an administrator allows otherwise; Moodle's list of blocked hosts applies | `push_service.php`, `push_url_setting.php` | `push_service_test` |
| Personal data left behind | privacy provider, course reset, deletion of the activity | `privacy/provider.php`, `course_reset.php` | `privacy_test`, `privacy_matrix_test`, `lifecycle_test` |

Principles
----------

* **One place decides.** Pages, web services, the gallery, the file area and the tasks ask `local/access.php`.
* **Deny by default.** Unknown operations, types, modes, fields and formats are refused.
* **Least rights.** Every step has a capability of its own. The two settings for groups can only take rights away.
* **Check late.** What was allowed when the page was opened is checked again when something is stored.
* **No old rights.** The connection to the push service ends as soon as Moodle refuses to answer. For another one there has to be a new
  token, and who gets it is decided anew.
* **The past is as protected as the present.** The player and the contributions ask for the rights with every portion. Who may
  look at a map in a gallery gets neither its history nor the names in it.
* **Nothing secret in the open.** The log contains no texts, and events do not say whose map a review is about.
* **No cryptography of its own.** The token for the push service is a JWT with HMAC-SHA-256 and the key from the
  settings. The key can be kept out of the database: `$CFG->forced_plugin_settings['mod_vimipad']['pushjwtkey']`
  in `config.php`, or in a file of its own that `config.php` reads. A new key works at once.

Common weaknesses (OWASP Top 10)
--------------------------------

Access control and injection are covered above. Design: this document. Configuration: safe defaults, push and AI are off.
Outdated components: React is the only library in the package, checked by `npm audit` and Dependabot. Authentication
and sessions: Moodle's. Integrity: the bundle is built again in every pipeline and compared, and releases are
signed. Logging: [design/events.md](design/events.md). Server-side requests: the push service only, see above.

How this is checked
-------------------

PHPUnit, Behat and browser tests with the roles from the table above, including those who must be refused; PHPStan;
Semgrep with rules for Moodle; CodeQL; npm audit. Every correction has a test that fails without it.
Outside reviews by MDL Shield are linked in the README.

Remaining risks
---------------

* Polling asks the server every few seconds for each open editor. Very many people at once are a question of
  load, see "Known limits" in the README.
* The tests run on PostgreSQL and MariaDB. Other databases that Moodle supports are not tested.
