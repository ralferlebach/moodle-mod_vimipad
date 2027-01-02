#!/usr/bin/env python3
"""Probes for release_sbom.py: a good package, and every way not to fit."""

import contextlib
import io
import json
import os
import tempfile
import unittest
import zipfile

import release_sbom

SHA = "a" * 40
VERSION = """<?php
$plugin->component = '{}';
$plugin->version = 2027010200;
$plugin->release = '1.2.0';
$plugin->requires = 2024100700;
$plugin->maturity = MATURITY_STABLE;
$plugin->dependencies = [
    'mod_vimipad' => 2027010200,
];
"""
LIBRARIES = """<libraries><library><location>amd/build/x.min.js</location><name>ReactDOM</name>
<version>19.3.1</version><license>MIT</license></library></libraries>"""
BUNDLE = "/*! x. Bundled third-party components: ReactDOM 19.3.1 (MIT); upstream y. */"
LOCK = {"packages": {"node_modules/react-dom": {"version": "19.3.1"}}}
GOOD = {"version.php": VERSION.format("mod_vimix"), "form/a/version.php": VERSION.format("vimipadform_a"),
        "thirdpartylibs.xml": LIBRARIES, "amd/build/x.min.js": BUNDLE, "lib.php": "<?php"}


class BillTest(unittest.TestCase):
    """A package written for the occasion."""

    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.folder = folder.name

    def pack(self, root="vimix/", name="p.zip", **changes):
        """Write the good package with some files changed. None leaves a file out."""
        path = os.path.join(self.folder, name)
        with zipfile.ZipFile(path, "w") as archive:
            for file, text in {**GOOD, **changes}.items():
                if text is not None:
                    archive.writestr(root + file, text)
        return path

    def bill(self, package, **change):
        """Write the bill of a package, changed or not."""
        bill = release_sbom.create(package, SHA, "v1.2.0", "2027-01-02T00:00:00+01:00", LOCK)
        bill.update(change)
        path = os.path.join(self.folder, "b.cdx.json")
        with open(path, "w", encoding="utf-8") as handle:
            json.dump(bill, handle)
        return path

    def test_what_is_in_it(self):
        package = self.pack()
        bill = release_sbom.create(package, SHA, "v1.2.0", "", LOCK)
        kinds = {kind: [part["name"] for part in bill["components"] if part["type"] == kind]
                 for kind in ("library", "application", "file")}
        self.assertEqual({"library": ["ReactDOM"], "application": ["vimipadform_a"], "file": sorted(GOOD)}, kinds)
        self.assertEqual("pkg:npm/react-dom@19.3.1", bill["components"][0]["purl"])
        self.assertEqual(release_sbom.checksum(release_sbom.read(package)),
                         bill["metadata"]["component"]["hashes"][0]["content"])
        values = {item["name"]: item["value"] for item in bill["metadata"]["component"]["properties"]}
        self.assertEqual("2027010200", values["moodle:dependency:mod_vimipad"])
        self.assertEqual(bill, release_sbom.create(package, SHA, "v1.2.0", "", LOCK))

    def test_a_bill_fits_only_its_package_commit_and_tag(self):
        package = self.pack()
        bill = self.bill(package)
        release_sbom.validate(package, bill, SHA, "v1.2.0")
        for other, commit, tag in ((self.pack(name="q.zip", **{"lib.php": "<?php // Other."}), SHA, "v1.2.0"),
                                   (package, "b" * 40, "v1.2.0"), (package, SHA, "")):
            with self.assertRaises(release_sbom.Refused):
                release_sbom.validate(other, bill, commit, tag)

    def test_a_shortened_bill(self):
        package = self.pack()
        for change in ({"components": []}, {"dependencies": []}, {"specVersion": "1.5"}):
            with self.subTest(change), self.assertRaises(release_sbom.Refused):
                release_sbom.validate(package, self.bill(package, **change), SHA, "v1.2.0")

    def test_packages_that_get_no_bill(self):
        cases = {
            "names": {"thirdpartylibs.xml": LIBRARIES.replace("19.3.1", "19.3.0")},
            "names ": {"thirdpartylibs.xml": None},
            "lacks a version": {"thirdpartylibs.xml": LIBRARIES.replace("MIT", "")},
            "defines entities": {"thirdpartylibs.xml": '<!DOCTYPE a [<!ENTITY x "MIT">]>' + LIBRARIES.replace("MIT", "&x;")},
            "is not in the package": {"thirdpartylibs.xml": LIBRARIES.replace("x.min.js", "y.min.js")},
            "release is not readable": {"version.php": VERSION.format("mod_vimix").replace("release", "name")},
            "no single root": {"version.php": None},
        }
        for reason, change in cases.items():
            with self.subTest(reason), self.assertRaisesRegex(release_sbom.Refused, reason.strip()):
                release_sbom.create(self.pack(**change), SHA, "v1.2.0", "", LOCK)
        with self.assertRaises(UnicodeDecodeError):
            release_sbom.create(self.pack(**{"thirdpartylibs.xml": LIBRARIES.encode("utf-16")}), SHA)
        with self.assertRaisesRegex(release_sbom.Refused, "pins react-dom"):
            release_sbom.create(self.pack(), SHA, "v1.2.0", "", {"packages": {}})
        with self.assertRaisesRegex(release_sbom.Refused, "the tag is v1.3.0"):
            release_sbom.create(self.pack(), SHA, "v1.3.0")
        with self.assertRaisesRegex(release_sbom.Refused, "not a full commit"):
            release_sbom.create(self.pack(), "abc")

    def test_the_command_line(self):
        package, bill = self.pack(), os.path.join(self.folder, "c.json")
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(0, release_sbom.main(["create", package, bill, "--commit", SHA]))
            self.assertEqual(0, release_sbom.main(["validate", package, bill, "--commit", SHA]))
            self.assertEqual(1, release_sbom.main(["validate", package, bill, "--commit", "b" * 40]))

    def test_checksum_files(self):
        package, listing = self.pack(), os.path.join(self.folder, "p.zip.sha256")
        for digest, fits in ((release_sbom.checksum(release_sbom.read(package)), True), ("0" * 64, False)):
            with open(listing, "w", encoding="utf-8") as handle:
                handle.write(f"{digest}  p.zip\n")
            if fits:
                release_sbom.compare_checksum(package, listing)
            else:
                with self.assertRaises(release_sbom.Refused):
                    release_sbom.compare_checksum(package, listing)


if __name__ == "__main__":
    unittest.main()
