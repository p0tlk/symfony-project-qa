"""Import PHP files from one docker cp stream into a fresh framework directory."""

import hashlib
import os
from pathlib import Path
import sys
import tarfile
import tempfile


TARGETS = {"/framework/core", "/framework/application", "/framework/env-production"}
BLOCK = tarfile.BLOCKSIZE
ZERO_BLOCK = bytes(BLOCK)
MAX_BYTES = 512 * 1024 * 1024
MAX_MEMBERS = 100_000
MAX_FILE_BYTES = 64 * 1024 * 1024
MAX_PAX_BYTES = 64 * 1024


class ArchiveReader:
    def __init__(self, stream):
        self.stream = stream
        self.total = 0

    def read(self, size, *, allow_end=False):
        data = self.stream.read(size)
        self.total += len(data)
        if self.total > MAX_BYTES:
            raise ValueError("archive byte limit exceeded")
        if len(data) != size and not (allow_end and not data):
            raise ValueError("truncated tar archive")
        return data

    def read_padding(self, size):
        padding = self.read(-size % BLOCK)
        if padding.strip(b"\0"):
            raise ValueError("invalid tar padding")

    def finish(self):
        if self.read(BLOCK) != ZERO_BLOCK:
            raise ValueError("missing tar end marker")
        while block := self.read(BLOCK, allow_end=True):
            if block != ZERO_BLOCK:
                raise ValueError("unexpected data after the tar end marker")


def pax_path(archive, size):
    """Read the bounded per-file metadata emitted for long or non-ASCII names."""
    if not 0 < size <= MAX_PAX_BYTES:
        raise ValueError("invalid tar extended header size")
    data = archive.read(size)
    archive.read_padding(size)
    path = None
    offset = 0
    while offset < size:
        separator = data.find(b" ", offset, offset + 7)
        length = data[offset:separator] if separator >= 0 else b""
        if not length.isdigit():
            raise ValueError("invalid tar extended header record")
        end = offset + int(length)
        if end <= separator + 1 or end > size or data[end - 1] != 10:
            raise ValueError("invalid tar extended header length")
        key, equals, value = data[separator + 1 : end - 1].partition(b"=")
        if not equals:
            raise ValueError("invalid tar extended header entry")
        if key == b"path" and path is None:
            path = value.decode("utf-8")
        elif key not in {b"mtime", b"atime", b"ctime", b"uid", b"gid", b"uname", b"gname"} and not key.startswith(b"SCHILY.xattr."):
            raise ValueError(f"unsupported tar extended header field: {key!r}")
        offset = end
    return path


def entry_parts(name, root_name):
    parts = name.split("/")
    if (
        parts[0] != root_name
        or len(parts) > 64
        or len(name.encode("utf-8")) > 4096
        or "\\" in name
        or any(ord(character) < 32 or ord(character) == 127 for character in name)
        or any(part in {"", ".", ".."} or len(part.encode("utf-8")) > 255 for part in parts)
    ):
        raise ValueError(f"invalid tar path for {root_name}: {name!r}")
    return tuple(parts)


def copy_file(archive, size, destination):
    digest = hashlib.sha256()
    destination.parent.mkdir(parents=True, exist_ok=True)
    with destination.open("xb") as output:
        remaining = size
        while remaining:
            data = archive.read(min(remaining, 64 * 1024))
            output.write(data)
            digest.update(data)
            remaining -= len(data)
    return digest.digest()


def unpack_source(stream, root_name, staging):
    archive = ArchiveReader(stream)
    members = {}
    files = {}
    pending_path = None
    has_extended_header = False
    for member_index in range(MAX_MEMBERS + 1):
        header = archive.read(BLOCK)
        if header == ZERO_BLOCK:
            if has_extended_header or (root_name,) not in members:
                raise ValueError("missing tar source directory")
            archive.finish()
            return files
        if member_index == MAX_MEMBERS:
            break
        member = tarfile.TarInfo.frombuf(header, "utf-8", "strict")
        if member.type == tarfile.XHDTYPE and not has_extended_header:
            pending_path = pax_path(archive, member.size)
            has_extended_header = True
            continue
        if member.type not in {tarfile.DIRTYPE, tarfile.REGTYPE, tarfile.AREGTYPE} or member.linkname:
            raise ValueError(f"unsupported tar member type: {member.type!r}")
        name = member.name if pending_path is None else pending_path
        pending_path = None
        has_extended_header = False
        is_directory = member.type == tarfile.DIRTYPE
        parts = entry_parts(name.rstrip("/") if is_directory else name, root_name)
        if parts in members:
            raise ValueError(f"duplicate tar path: {name!r}")
        if len(parts) == 1:
            if not is_directory:
                raise ValueError("tar source root must be a directory")
        elif not members.get(parts[:-1], False):
            raise ValueError(f"tar path has no parent directory: {name!r}")
        members[parts] = is_directory
        if is_directory:
            if member.size != 0:
                raise ValueError(f"tar directory has a payload: {name!r}")
            continue
        if not 0 <= member.size <= MAX_FILE_BYTES:
            raise ValueError(f"tar member exceeds the file size limit: {name!r}")
        relative = "/".join(parts[1:])
        if relative.lower().endswith(".php"):
            files[relative] = copy_file(archive, member.size, staging.joinpath(*parts[1:]))
        else:
            remaining = member.size
            while remaining:
                remaining -= len(archive.read(min(remaining, 64 * 1024)))
        archive.read_padding(member.size)
    raise ValueError("archive member limit exceeded")


def import_source(stream, destination):
    if destination.parent.resolve(strict=True) != destination.parent:
        raise ValueError("framework destination must be a real directory")
    if os.path.lexists(destination):
        raise ValueError(f"framework destination already exists: {destination}")
    with tempfile.TemporaryDirectory(prefix=".qa-import-", dir=destination.parent) as temp_dir:
        staging = Path(temp_dir) / "source"
        staging.mkdir()
        files = unpack_source(stream, destination.name, staging)
        if os.path.lexists(destination):
            raise ValueError(f"framework destination already exists: {destination}")
        staging.rename(destination)
    digest = hashlib.sha256()
    for name in sorted(files):
        digest.update(name.encode("utf-8") + b"\0" + files[name])
    return digest.hexdigest()


def main():
    if len(sys.argv) != 2 or sys.argv[1] not in TARGETS:
        print("QA source import requires /framework/core, /framework/application, or /framework/env-production.", file=sys.stderr)
        return 2
    os.umask(0o022)
    try:
        digest = import_source(sys.stdin.buffer, Path(sys.argv[1]))
    except (OSError, ValueError, tarfile.TarError) as error:
        print(f"QA source import: {error}", file=sys.stderr)
        return 2
    print(digest)
    return 0


if __name__ == "__main__":
    sys.exit(main())
