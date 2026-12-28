Static analysis with PHPStan
============================

PHPStan reads the plugin together with a real Moodle site, so calls into the Moodle API are checked
against Moodle's own code. Install the plugin in a site first (a copy that includes `.github`), then
run from the plugin's folder:

    phpstan analyse -c .github/phpstan/phpstan.neon --memory-limit 4G

* **Version:** 2.1.56 in the pipeline. **Moodle:** 4.5, because the findings depend on the PHPDoc of the core.
* **Level:** 5. Level 8 is the aim. Most of its extra findings come from Moodle API functions that are
  documented too loosely, so they need annotations first and not changes to the code.
* **Scope:** all PHP code that runs on a site. Left out are tests, tools, language files and version.php.
* **baseline.neon:** findings that were looked at and are no defects, nearly all of them parameter types
  that the core documents differently from how it uses them. A new finding is not in the baseline and
  fails the check. Do not add to the baseline to get a green result: fix the code, or give the reason
  in the pull request.
