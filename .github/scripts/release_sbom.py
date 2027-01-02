#!/usr/bin/env python3
"""The bill of materials of a release package, as CycloneDX 1.6.

    release_sbom.py create PACKAGE.zip OUT.cdx.json --commit SHA [--tag TAG] [--date DATE] [--lock package-lock.json]
    release_sbom.py validate PACKAGE.zip BILL.cdx.json --commit SHA [--tag TAG]

It is made from the package alone: the plugin and its subplugins from every version.php, the libraries from
thirdpartylibs.xml, and every file with its checksum. What cannot be shown is refused: a library without version or
licence, one that the bundle names and thirdpartylibs.xml does not, or one that package-lock.json does not pin.
"validate" compares a bill with a package, a commit and a tag.
"""

import argparse
import hashlib
import json
import re
import sys
import uuid
import zipfile
# Safe here: libraries() refuses documents that define entities.
import xml.etree.ElementTree as ElementTree  # nosemgrep: python.lang.security.use-defused-xml.use-defused-xml

LICENCE = [{"license": {"id": "GPL-3.0-or-later"}}]
BUNDLED = re.compile(r"/\*![^*]*Bundled third-party components: ([^;]*);")


class Refused(Exception):
    """The package or the bill is not what it has to be."""


def need(condition, message):
    """Refuse unless the condition holds."""
    if not condition:
        raise Refused(message)


def checksum(data):
    """The SHA-256 of some bytes."""
    return hashlib.sha256(data).hexdigest()


def hashes(data):
    """The same in the form of CycloneDX."""
    return [{"alg": "SHA-256", "content": checksum(data)}]


def read(path):
    """The bytes of a file."""
    with open(path, "rb") as handle:
        return handle.read()


def compare_checksum(path, listing):
    """Compare a file with the .sha256 file next to it."""
    wanted = read(listing).decode("utf-8").split()[:1]
    need(wanted == [checksum(read(path))], f"{listing.rsplit('/', 1)[-1]} names another checksum")


def declared(text):
    """What a version.php declares. It is read, not run."""
    def value(name, pattern):
        found = re.findall(rf"^\s*\$plugin->{name}\s*=\s*{pattern}\s*;", text, re.M)
        need(len(found) == 1, f"version.php: {name} is not readable")
        return found[0]
    block = re.search(r"\$plugin->dependencies\s*=\s*\[(.*?)\]\s*;", text, re.S)
    return {
        "component": value("component", "'([a-z0-9_]+)'"),
        "release": value("release", "'([^']+)'"),
        "version": value("version", r"(\d{10})"),
        "requires": value("requires", r"(\d{10}(?:\.\d+)?)"),
        "maturity": value("maturity", "([A-Z_]+)"),
        "dependencies": dict(re.findall(r"'([a-z0-9_]+)'\s*=>\s*(\d{10}|ANY_VERSION)", block[1])) if block else {},
    }


def package(path):
    """The files of a package, without its one root folder."""
    files, roots = {}, set()
    with zipfile.ZipFile(path) as archive:
        need(archive.testzip() is None, "the package is damaged")
        for name in archive.namelist():
            root, _, rest = name.partition("/")
            roots.add(root)
            if rest and not rest.endswith("/"):
                need(rest not in files, f"{rest} is in the package twice")
                files[rest] = archive.read(name)
    need(len(roots) == 1 and "version.php" in files, "the package has no single root folder with a version.php")
    return files


def libraries(files):
    """The libraries in thirdpartylibs.xml, which have to be those the bundles name."""
    found = {}
    if "thirdpartylibs.xml" in files:
        text = files["thirdpartylibs.xml"].decode("utf-8")
        need("<!DOCTYPE" not in text and "<!ENTITY" not in text, "thirdpartylibs.xml defines entities")
        for library in ElementTree.fromstring(text).iter("library"):
            entry = {name: (library.findtext(name) or "").strip() for name in ("location", "name", "version", "license")}
            need(all(entry.values()), f"thirdpartylibs.xml: {entry['name'] or 'a library'} lacks a version, licence or place")
            need(any(name == entry["location"] or name.startswith(entry["location"] + "/") for name in files),
                 f"{entry['location']} is not in the package")
            found[entry["name"]] = entry
    for name, data in files.items():
        banner = BUNDLED.search(data[:2000].decode("utf-8", "replace")) if name.endswith(".js") else None
        if banner:
            named = set(re.findall(r"(\S+) (\S+) \(([^)]+)\)", banner[1]))
            listed = {(entry["name"], entry["version"], entry["license"]) for entry in found.values() if entry["location"] == name}
            need(named and named == listed, f"{name} names {sorted(named)}, thirdpartylibs.xml {sorted(listed)}")
    return found


def npm_name(name):
    """ReactDOM is react-dom at npm."""
    return re.sub(r"(?<=[a-z])(?=[A-Z])", "-", name).lower()


def create(path, commit, tag="", date="", lock=None):
    """The bill of a package."""
    need(re.fullmatch("[0-9a-f]{40}", commit), f"{commit} is not a full commit id")
    files = package(path)
    plugin = declared(files["version.php"].decode("utf-8"))
    need(not tag or tag == f"v{plugin['release']}", f"the tag is {tag}, the release {plugin['release']}")
    repository = f"https://github.com/ralferlebach/moodle-{plugin['component']}"
    author = {"name": "Ralf Erlebach", "url": ["https://github.com/ralferlebach"]}
    main = f"pkg:github/ralferlebach/moodle-{plugin['component']}@{commit}"

    parts = []
    for entry in libraries(files).values():
        npm = npm_name(entry["name"])
        if lock is not None:
            pinned = lock["packages"].get(f"node_modules/{npm}", {}).get("version")
            need(pinned == entry["version"], f"package-lock.json pins {npm} {pinned}, the package has {entry['version']}")
        parts.append({
            "type": "library", "bom-ref": f"pkg:npm/{npm}@{entry['version']}",
            "name": entry["name"], "version": entry["version"],
            "licenses": [{"license": {"id": entry["license"]}}], "purl": f"pkg:npm/{npm}@{entry['version']}",
            "properties": [{"name": "moodle:location", "value": entry["location"]}],
        })
    for name in sorted(files):
        if name.endswith("/version.php"):
            sub = declared(files[name].decode("utf-8"))
            parts.append({
                "type": "application", "bom-ref": f"subplugin:{sub['component']}", "supplier": author,
                "name": sub["component"],
                "version": sub["version"], "licenses": LICENCE,
                "properties": [{"name": "moodle:location", "value": name.rpartition("/")[0]}],
            })
    references = [part["bom-ref"] for part in parts]
    parts += [{"type": "file", "bom-ref": f"file:{name}", "name": name, "hashes": hashes(files[name])} for name in sorted(files)]

    values = {"vimipad:commit": commit, "vimipad:tag": tag,
              "moodle:version": plugin["version"], "moodle:requires": plugin["requires"]}
    values.update({f"moodle:dependency:{name}": build for name, build in sorted(plugin["dependencies"].items())})
    data = read(path)
    bill = {
        "$schema": "http://cyclonedx.org/schema/bom-1.6.schema.json",
        "bomFormat": "CycloneDX", "specVersion": "1.6", "version": 1,
        # The same package gives the same bill.
        "serialNumber": f"urn:uuid:{uuid.uuid5(uuid.NAMESPACE_URL, f'{repository}#{commit}:{checksum(data)}')}",
        "metadata": {
            "component": {
                "type": "application", "bom-ref": main, "supplier": author, "name": plugin["component"],
                "version": plugin["release"], "hashes": hashes(data), "licenses": LICENCE, "purl": main,
                "externalReferences": [{"type": "vcs", "url": repository}],
                "properties": [{"name": name, "value": value} for name, value in values.items() if value],
            },
        },
        "components": parts,
        "dependencies": [{"ref": main, "dependsOn": references}] + [{"ref": reference} for reference in references],
    }
    if date:
        bill["metadata"]["timestamp"] = date
    return bill


def validate(path, bill, commit, tag=""):
    """Refuse a bill that is not the one of this package, commit and tag."""
    with open(bill, encoding="utf-8") as handle:
        found = json.load(handle)
    wanted = create(path, commit, tag, found["metadata"].get("timestamp", ""))
    for what in ("metadata", "components", "dependencies"):
        need(found.get(what) == wanted[what], f"the bill of materials is about something else ({what})")
    need(found == wanted, "the bill of materials is not complete")


def main(arguments):
    """Command line."""
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("command", choices=["create", "validate"])
    parser.add_argument("package")
    parser.add_argument("bill")
    parser.add_argument("--commit", required=True)
    parser.add_argument("--tag", default="")
    parser.add_argument("--date", default="")
    parser.add_argument("--lock")
    args = parser.parse_args(arguments)
    try:
        if args.command == "create":
            lock = json.loads(read(args.lock)) if args.lock else None
            bill = create(args.package, args.commit, args.tag, args.date, lock)
            with open(args.bill, "w", encoding="utf-8") as handle:
                json.dump(bill, handle, indent=2, ensure_ascii=False)
                handle.write("\n")
        validate(args.package, args.bill, args.commit, args.tag)
    except (Refused, OSError, ValueError, KeyError, zipfile.BadZipFile, ElementTree.ParseError) as error:
        print(f"::error::Bill of materials refused: {error}")
        return 1
    print(f"{args.bill} fits {args.package}.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
