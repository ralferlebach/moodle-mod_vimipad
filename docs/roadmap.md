Roadmap
=======

This is what the maintainer intends for the ViMi Pad family (mod_vimipad, mod_vimigallery, qtype_vimipad and
datafield_vimipad) in 2027. It is a plan, not a promise. The issues on Github have the details.

| Release | Content |
|---|---|
| 1.1.1 | Corrections after an outside review. No new functions. |
| 1.2.0 | A canvas without an end, tidying up, interim states, a player for the way a map has grown, contributions for whoever grades, and maps that look the same everywhere ([#51](https://github.com/ralferlebach/moodle-mod_vimipad/issues/51) to [#56](https://github.com/ralferlebach/moodle-mod_vimipad/issues/56)). A core that is easier to maintain ([#30](https://github.com/ralferlebach/moodle-mod_vimipad/issues/30)). OpenSSF Best Practices Silver and Security Baseline level 2 for all four plugins ([#32](https://github.com/ralferlebach/moodle-mod_vimipad/issues/32)). |
| Afterwards | New Moodle releases, updates of React and the tools, translations through AMOS, corrections |

What is not planned
-------------------

* A server of its own for working together. Polling is the normal way and an existing push service the optional one.
* Merging simultaneous changes to the same element. A change that is based on an old state is refused.
* Grades given by a machine. Scorers and AI make proposals.
* OpenSSF Gold and Security Baseline level 3.
