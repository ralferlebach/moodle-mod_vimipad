Governance
==========

ViMi Pad is one of the four plugins of the ViMi Pad family. They are developed, tested and released together.

How decisions are made
----------------------

The maintainer decides: what is accepted, what is released and when, and how a security problem is
handled. Everybody can propose a change or disagree with one, in an issue or a pull request on Github.
Decisions that change how the plugin works are explained there, and in CHANGELOG.md.

Roles
-----

| Role | Who | Tasks |
|---|---|---|
| Maintainer | Ralf Erlebach (@ralferlebach) | Answers issues and security reports, reviews and merges changes, keeps the supported Moodle versions, publishes releases, looks after the dependencies |
| Contributor | everybody who opens an issue or a pull request | Describes the problem or the change, follows CONTRIBUTING.md and signs off the commits |

Access
------

The maintainer is the only person with write access to the repository, its settings, its releases and
the private security reports. Contributors work in their own forks. Nobody else gets access by default.
The pipelines have the rights that are written in the workflow files.

If the maintainer is not available
----------------------------------

There is no second maintainer at present. The source, its history, the tests and the way a release is made
are public under the GNU GPL v3 or later, so somebody else can continue the work in a fork without asking.
