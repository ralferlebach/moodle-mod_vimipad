moodle-mod_vimipad
==================

[![Moodle Plugin CI](https://github.com/ralferlebach/moodle-mod_vimipad/actions/workflows/moodle-release.yml/badge.svg?branch=main)](https://github.com/ralferlebach/moodle-mod_vimipad/actions/workflows/moodle-release.yml?query=branch%3Amain)
[![MDL Shield](https://img.shields.io/endpoint?url=https%3A%2F%2Fmdlshield.com%2Fapi%2Fbadge%2Fmod_vimipad)](https://mdlshield.com/plugins/mod_vimipad)
[![Coverage Status](https://coveralls.io/repos/github/ralferlebach/moodle-mod_vimipad/badge.svg?branch=main)](https://coveralls.io/github/ralferlebach/moodle-mod_vimipad?branch=main)
[![OpenSSF Baseline](https://www.bestpractices.dev/projects/18892/baseline)](https://www.bestpractices.dev/projects/18892)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18892/badge)](https://www.bestpractices.dev/projects/18892)
[![ViMi Pad: Project site](https://img.shields.io/badge/ViMi%20Pad-Project%20site-0f6cbf)](https://ralferlebach.github.io/Moodle-ViMiPad-Plugins/)

The ViMi Pad activity lets learners build knowledge maps - concept maps, mind maps, trees, semantic networks, flowcharts and more - alone or together, and lets teachers grade a frozen snapshot of that work.

ViMi Pad is not a single plugin but a family of four that work as one system. They are released
together, carry the same version number and the three satellites declare the activity as a
dependency, so a satellite is only ever as current as the activity it was qualified against.

* **mod_vimipad** is the editor and the data model: it owns the map itself - nodes, relations, containers, revisions, snapshots, annotations and grades - and exposes the public map API that the other three build on.
* **mod_vimigallery** is the reading view: it shows a set of maps as an album, one at a time, embedded on the course page or behind a link.
* **qtype_vimipad** turns a map into a quiz question: learners answer by drawing, and the answer is marked automatically against a reference map.
* **datafield_vimipad** adds a map as a field type in the Database activity, so a map can be one column of a collection.

This README documents **mod_vimipad** - the first bullet point above. The other three plugins are
documented in their own repositories.

Because the responsibilities are split this way, the rules that decide what a valid map is exist in
exactly one place. The satellites never parse map data themselves; they hand it to this plugin's map
API and get back either a validated map or a reason why it was refused.


Requirements
------------

This plugin requires Moodle 4.5 and supports Moodle 4.5 to 5.3, the range declared as `$plugin->supported` in version.php.

These combinations are tested automatically for every release:

| Moodle | PHP | Database |
|---|---|---|
| 4.5 | 8.2, 8.3 | MariaDB, PostgreSQL |
| 5.0 | 8.2, 8.3 | PostgreSQL, MariaDB |
| 5.1 | 8.3 | PostgreSQL, MariaDB |
| 5.2 | 8.3 | PostgreSQL |
| 5.3 | 8.3 | PostgreSQL |

Other PHP versions that your Moodle release accepts may work, but are not tested here.

It has no dependencies on other plugins. The three satellites depend on it, not the other way round,
so this activity can be installed on its own:

* **mod_vimigallery (ViMi Gallery)** - optional, shows ViMi Pad maps as an album\
  https://github.com/ralferlebach/moodle-mod_vimigallery
* **qtype_vimipad (ViMi Pad question type)** - optional, map questions in the Quiz\
  https://github.com/ralferlebach/moodle-qtype_vimipad
* **datafield_vimipad (ViMi Pad database field)** - optional, maps inside the Database activity\
  https://github.com/ralferlebach/moodle-datafield_vimipad


Motivation for this plugin
--------------------------

Drawing a concept map is one of the few activities where arranging the material is the learning, not
a way of presenting it afterwards. Moodle had no place for that: a map drawn in an external tool
arrives as a flat image, so a teacher can look at it but not grade the structure behind it, and a
learner cannot continue where they left off.

This plugin keeps the map as data rather than as a picture. That one decision is what makes the rest
possible - collaborative editing, replaying how a map grew, structural checks against a reference
solution, and a snapshot that stays fixed while the learner keeps working.


Installation
------------

Install the plugin like any other plugin to folder
/mod/vimipad

See http://docs.moodle.org/en/Installing_plugins for details on installing Moodle plugins

Verifying a download
--------------------

Next to the ZIP every release has its SHA-256 checksum and, from 1.2.0 on, a signed statement about which commit
and which workflow it was built from. GitHub signs it by means of Sigstore, so there is no key to download. With the
command line tool of GitHub:

`gh attestation verify moodle-mod_vimipad-<version>.zip --repo ralferlebach/moodle-mod_vimipad`

The command fails if the file was changed or was not built by the pipeline of this repository. Without
the tool, `sha256sum -c moodle-mod_vimipad-<version>.zip.sha256` tells whether the file has arrived complete.



Quick start
-----------

1. Turn on editing in a course and add the activity "ViMi Pad". Give it a name, leave everything else as it is and save.
2. Open it. Type a word under "Add concept" and press Add. Do that twice.
3. Drag from the dot at the edge of one concept to the other, or choose both under "Add relation" and type how they belong together.
4. If the map has become untidy, press "Tidy up". "Tidy up gently" moves only what is in the way, "Arrange anew" works out the whole map from its structure. Both can be undone.
5. Learners hand in their map in the tab "Journal & submission". You find it in the tab "Grading".


Usage & Settings
----------------

After installing the plugin, it is ready to use. Add a ViMi Pad activity to a course and choose a
diagram form; learners then edit the map directly in the course.

The activity settings decide how the work is done: whether learners work alone, in groups or on one
shared course map, which diagram form applies, what a map must contain before it can be submitted,
and how it is graded.

With group maps, two activity settings decide whether people who look after several groups may view or
edit the maps of groups they do not belong to. Which roles that applies to is decided by the
capabilities below, so a tutor role can help every group without being able to grade. A map file can
also be imported into all groups at once.

To configure the site-wide defaults, please visit:
Site administration -> Plugins -> Activity modules -> ViMi Pad

There, you find settings in two groups:

* **Editor** - what happens when somebody has a map arranged anew: how long a net is improved, and whether containers may shrink to fit their contents.
* **Collaboration** - how co-editing is kept in step: the polling interval and its adaptive range, how long an element stays locked while someone edits it, and an optional push endpoint for sites that would rather not poll. AI feedback is switched on here as well, together with whether the prompts sent to the AI are stored for transparency.

If you want to learn more about using activity plugins in Moodle, please see https://docs.moodle.org/en/Activities.


Capabilities
------------

This plugin also introduces these additional capabilities:

* **mod/vimipad:addinstance** - Add a ViMi Pad activity to a course. By default, this is assigned to managers and editing teachers.
* **mod/vimipad:view** - View a ViMi Pad activity. By default, this is assigned to all participating roles.
* **mod/vimipad:editown** - Edit one's own map. By default, this is assigned to students and teachers.
* **mod/vimipad:editgroup** - Edit the shared map of one's own group. By default, this is assigned to students and teachers.
* **mod/vimipad:viewallgroups** - View the maps of all groups, without being a member. By default, this is assigned to teachers and managers.
* **mod/vimipad:editallgroups** - Edit the maps of all groups; includes viewing them. By default, this is assigned to editing teachers and managers.
* **mod/vimipad:comment** - Annotate nodes, relations and whole maps. By default, this is assigned to students and teachers.
* **mod/vimipad:submit** - Submit a snapshot for grading. By default, this is assigned to students.
* **mod/vimipad:peerreview** - Review maps submitted by other learners. By default, this is assigned to students.
* **mod/vimipad:grade** - Grade a submitted snapshot and write feedback. By default, this is assigned to teachers and managers.
* **mod/vimipad:useai** - Generate an AI feedback draft. By default, this is assigned to teachers and managers.
* **mod/vimipad:export** - Export maps and snapshots. By default, this is assigned to students and teachers.
* **mod/vimipad:manageprofiles** - Manage diagram forms. By default, this is assigned to managers.


Scheduled Tasks
---------------

This plugin also introduces these additional scheduled tasks:

* **\mod_vimipad\task\purge_expired_locks** - Removes editing locks whose holder disconnected without releasing them.\ By default, the task is enabled and runs on a short schedule.


How this plugin works / Pitfalls
--------------------------------

A map is stored as nodes and relations, not as a drawing. Every edit is an operation applied on the
server against a revision number, so two people editing the same map cannot silently overwrite each
other: an edit based on a stale revision is refused rather than merged by chance. While someone is
editing one element, that element is locked for a short lease which renews itself and expires on its
own if the browser goes away.

The diagram form is a subplugin. It decides which node shapes and relation types a map may use and
how a map is tidied up - a fishbone is built from a spine with alternating ribs, a flowchart from
process symbols, a system dynamics model from accumulations and rates. Adding a form does not touch
the editor; it declares its vocabulary and its layout rules, and the editor follows them.

Learners can keep interim states of a map. They are for looking back: from any state to any other the
map can be played, step by step, with who has done what. An interim state is no submission. It locks
nothing and nobody grades it.

Grading works on a snapshot. When a learner submits, the current state is frozen, and that frozen
state is what the teacher sees and marks. The learner can be allowed to continue afterwards without
the graded artefact changing underneath the grade.

Whoever grades a submission can call up how many steps each person has contributed. These figures count
entries in a log. Somebody who talks an idea through with the group and lets another person type it has no steps,
and a lot of small corrections are a lot of steps. No grade is derived from them.

**Pitfall:** the automatic scorers suggest, they do not decide. A structural match against a
reference map says how much of the expected structure is present, which is a useful starting point
and a misleading verdict - a map can reproduce every expected relation and still show a
misconception. The grade is always the teacher's.

**Pitfall:** the optional push endpoint needs a separate service. Without one, co-editing still
works; it falls back to polling, which is the default.


**Pitfall:** both addresses of the push service have to start with https://, with a certificate that
the Moodle server trusts. Otherwise push stays off and the editor polls. To publish within your own
network without encryption, switch that on in the settings. A service on the Moodle server itself needs no https.


Data and privacy
----------------

* The plugin stores the maps, every change to them with its author and time, submissions, annotations, peer reviews, grades and feedback in the Moodle database. It sends nothing to other services by itself.
* If push is switched on, the hub learns that a map has changed and its revision number, not what is in it.
* If AI feedback is switched on, the content of a submitted map and the teacher's notes go to the AI provider that is set up in Moodle, when a teacher asks for a draft. Names are not sent by the plugin, but a map can contain some.
* The plugin supports Moodle's privacy tools. When the data of one person is deleted, a map that others worked on stays, without that person's name.


Backup, reset and removal
-------------------------

* A backup of a course with user data contains the maps with their history, submissions, grades and reviews. Without user data it contains the settings and the reference map.
* Resetting a course offers to delete the maps, or only the submissions, or only the grades and the feedback, or only the peer reviews.
* Uninstalling the plugin deletes all maps. The satellites have to be uninstalled first, and their folders removed from the server.
* An upgrade cannot be undone. Back up the database before. If it is interrupted, start it again.


Known limits
------------

* A map holds up to 1000 elements, 2000 relations and 200 containers. A file to import may have up to 5 MB.
* The editor needs a current browser with JavaScript. The list view is the way to work with a keyboard or a screen reader. It has been checked once with the screen reader Orca and Chrome, not with NVDA, JAWS or VoiceOver. No external accessibility audit has been made.
* One map is meant for a group, not for a lecture. In a load test ten people changed the same map without a pause and all changes got through. With 25 people some changes were refused again and again, though nothing was lost.
* Text from right to left is not supported.
* Apart from English, the texts of the interface are machine translations that no native speaker has checked. German was revised.
* The push service has been checked with Mercure 1.1.10 only.


Theme support
-------------

This plugin is developed and tested on Moodle Core's Boost theme.
It should also work with Boost child themes, including Moodle Core's Classic theme. However, we can't support any other theme than Boost.


Plugin repositories
-------------------

This plugin is not published in the Moodle plugins repository.

The latest development version can be found on Github:
https://github.com/ralferlebach/moodle-mod_vimipad

An overview of the whole plugin family is published at:
https://ralferlebach.github.io/Moodle-ViMiPad-Plugins/


Security reports and contributions
----------------------------------

Please do not report a security problem in a public issue; see SECURITY.md. How to contribute a change, and which checks it has to pass, is described in CONTRIBUTING.md.


Bug and problem reports / Support requests
------------------------------------------

This plugin is carefully developed and thoroughly tested, but bugs and problems can always appear.

Please report bugs and problems on Github:
https://github.com/ralferlebach/moodle-mod_vimipad/issues

We will do our best to solve your problems, but please note that due to limited resources we can't always provide per-case support.


Feature proposals
-----------------

Due to limited resources, the functionality of this plugin is primarily implemented for our own local needs and published as-is to the community. We are aware that members of the community will have other needs and would love to see them solved by this plugin.

Please issue feature proposals on Github:
https://github.com/ralferlebach/moodle-mod_vimipad/issues

Please create pull requests on Github:
https://github.com/ralferlebach/moodle-mod_vimipad/pulls

We are always interested to read about your feature proposals or even get a pull request from you, but please accept that we can handle your issues only as feature _proposals_ and not as feature _requests_.


Moodle release support
----------------------

Due to limited resources, this plugin is only maintained for the most recent major release of Moodle as well as the most recent LTS release of Moodle. Bugfixes are backported to the LTS release. However, new features and improvements are not necessarily backported to the LTS release.

Apart from these maintained releases, previous versions of this plugin which work in legacy major releases of Moodle are still available as-is without any further updates in the Moodle Plugins repository.

There may be several weeks after a new major release of Moodle has been published until we can do a compatibility check and fix problems if necessary. If you encounter problems with a new major release of Moodle - or can confirm that this plugin still works with a new major release - please let us know on Github.

This plugin is designed to be compatible with all currently supported versions of Moodle, leveraging its latest APIs. However, if you are using a legacy version of Moodle, we kindly advise against installing or using this plugin. Instead, we strongly recommend updating your Moodle instance to a supported version to ensure security and compliance with current technological standards. Thank you for your understanding.


Translating this plugin
-----------------------

The released package of this plugin contains English only. The repository also keeps translations into 15 languages, for testing and as a starting point. Translations into other languages must be managed through AMOS (https://lang.moodle.org), where they will become part of Moodle's official language pack.

As the plugin creator, we continue to maintain the German translation. For all other languages, we kindly ask you to contribute your translations directly in AMOS. These contributions will be reviewed by Moodle's official language pack maintainers before being included in the official repository.

Thank you for supporting the global Moodle community!


Right-to-left support
---------------------

This plugin has not been tested with Moodle's support for right-to-left (RTL) languages.
If you want to use this plugin with a RTL language and it doesn't work as-is, you are free to send us a pull request on Github with modifications.


Maintainers
-----------

The plugin is maintained by\
Ralf Erlebach


Copyright
---------

The copyright of this plugin is held by\
Ralf Erlebach

Individual copyrights of individual developers are tracked in PHPDoc comments and Git commits.
