"""Verify that the Docker tar importer stages only bounded, validated PHP source."""

import importlib.util
import io
from pathlib import Path
import tarfile
import tempfile
import unittest
from unittest.mock import patch


SPEC = importlib.util.spec_from_file_location(
    "docker_source", Path(__file__).resolve().parents[1] / "runtime" / "docker-source.py"
)
SOURCE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(SOURCE)


def directory(name):
    member = tarfile.TarInfo(name)
    member.type = tarfile.DIRTYPE
    member.mode = 0o700
    return member, b""


def file(name, payload=b"<?php\n"):
    member = tarfile.TarInfo(name)
    member.size = len(payload)
    member.mode = 0o4750
    return member, payload


def archive(*entries):
    data = io.BytesIO()
    with tarfile.open(fileobj=data, mode="w", format=tarfile.PAX_FORMAT) as tar:
        for member, payload in entries:
            tar.addfile(member, io.BytesIO(payload))
    return data.getvalue()


class DockerSourceTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.volume = Path(temporary.name).resolve()
        self.destination = self.volume / "core"

    def import_archive(self, data):
        return SOURCE.import_source(io.BytesIO(data), self.destination)

    def rejected(self, data):
        with self.assertRaises((ValueError, tarfile.TarError)):
            self.import_archive(data)
        self.assertEqual(list(self.volume.iterdir()), [])

    def test_imports_only_php_with_a_stable_digest(self):
        root = directory("core")
        root[0].mtime = 123.5
        long_name = "é" * 60 + ".php"
        nested = directory("core/space directory")
        php = file(f"core/space directory/{long_name}")
        extra = file("core/README.txt", b"non-PHP content")
        digest = self.import_archive(archive(root, nested, php, extra))
        self.assertRegex(digest, r"^[a-f0-9]{64}$")
        saved = self.destination / "space directory" / long_name
        self.assertEqual(saved.read_bytes(), php[1])
        self.assertEqual(saved.stat().st_mode & 0o7111, 0)
        self.assertFalse((self.destination / "README.txt").exists())
        second = self.volume / "second"
        second.mkdir()
        second_digest = SOURCE.import_source(
            io.BytesIO(archive(root, extra, nested, php)), second / "core"
        )
        self.assertEqual(digest, second_digest)

    def test_rejects_bad_members_without_leaving_partial_source(self):
        first = file("core/First.php")
        for name in ("../escape.php", "/core/absolute.php", "core/../escape.php",
                     "core\\outside.php", "other/Foreign.php", "core/First.php",
                     "core/no-parent/Orphan.php"):
            with self.subTest(name=name):
                self.rejected(archive(directory("core"), first, file(name)))
        for member_type in (tarfile.SYMTYPE, tarfile.LNKTYPE, tarfile.FIFOTYPE, tarfile.CHRTYPE):
            with self.subTest(member_type=member_type):
                special = tarfile.TarInfo("core/special.php")
                special.type = member_type
                special.linkname = "/outside.php" if member_type in {tarfile.SYMTYPE, tarfile.LNKTYPE} else ""
                self.rejected(archive(directory("core"), first, (special, b"")))

    def test_rejects_wrong_root_truncated_archive_and_trailing_archive(self):
        data = archive(directory("core"), file("core/Class.php"))
        self.rejected(archive(directory("application"), file("application/Class.php")))
        self.rejected(data[:1026])
        self.rejected(data + data)

    def test_enforces_member_and_byte_limits(self):
        data = archive(directory("core"), file("core/Class.php"))
        for limit, value in (("MAX_MEMBERS", 1), ("MAX_BYTES", 1024), ("MAX_FILE_BYTES", 2)):
            with self.subTest(limit=limit), patch.object(SOURCE, limit, value):
                self.rejected(data)

    def test_preserves_an_existing_destination(self):
        self.destination.mkdir()
        existing = self.destination / "existing.php"
        existing.write_text("existing", encoding="utf-8")
        with self.assertRaisesRegex(ValueError, "already exists"):
            self.import_archive(archive(directory("core"), file("core/Class.php")))
        self.assertEqual(existing.read_text(encoding="utf-8"), "existing")


if __name__ == "__main__":
    unittest.main()
