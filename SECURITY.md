Security policy
===============

Supported versions
------------------

Security fixes are made for the latest release and on the `development` branch.

Reporting a vulnerability
-------------------------

Please do not open a public issue for a security problem. Report it to the maintainer:

* on Github, under "Security" -> "Report a vulnerability" in this repository:
  https://github.com/ralferlebach/moodle-mod_vimipad/security
* if that form is not available, through the contact details at https://www.ralferlebach.de/

Helpful in a report: the plugin version and the Moodle version, the role of the acting user, the
steps that show the problem, and what an attacker could reach with it. Please leave out real
personal data and real credentials.

We acknowledge receipt of vulnerability reports and provide an initial response within seven
calendar days of receipt.

You will be told whether the report could be reproduced and when a fix is planned. Please give us
the chance to publish a fix before you publish details.

When a fix is out, the CHANGELOG and, for a serious problem, a GitHub security advisory say what was
affected. They name you, unless you prefer not to be named.

What is checked
---------------

Each change is checked automatically for known vulnerabilities in the development dependencies and
for weaknesses in the workflows. Which checks run, and which do not, is listed in CONTRIBUTING.md.

What the plugin protects, against whom and how, is described in docs/security.md. How to check that a
downloaded release is genuine is described in README.md.
