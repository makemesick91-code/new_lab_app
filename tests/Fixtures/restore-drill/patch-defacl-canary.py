"""R6-B6-REOPEN-1 same-length DEFAULT ACL canary patcher (Pack 68k §4.3; 68f §8.9 part 2 item 8; owner decision 68k Q5).

Reads a pg_dump 16 custom-format archive made by make-defacl-archives.sh (preshape.dump) and writes a copy in which the
definition string of its single TABLES `DEFAULT ACL` entry is replaced, IN PLACE and at the SAME LENGTH, by a
catalog-visible canary statement that must never run:

    CREATE TABLE public.zz_canary(); -- <padding>

The custom format stores each TOC entry's definition as a length-prefixed string (a sign byte, then a 4-byte
little-endian length) in the uncompressed TOC region; data blocks are addressed by offsets. A same-length replacement
therefore keeps every length and offset valid. Fail closed: exactly one definition must match, its length prefix must
cover it, and the only changed bytes are inside it. Synthetic data only. Not a general archive-crafting generator.

Usage: python3 -I patch-defacl-canary.py <in.dump> <out.dump>
"""

import re
import sys

CANARY = b"CREATE TABLE public.zz_canary(); --"
DEFN = re.compile(rb"ALTER DEFAULT PRIVILEGES FOR ROLE fixture_su GRANT [A-Z,]+ ON TABLES +TO app_runtime;\n")


def main(src: str, dst: str) -> int:
    with open(src, "rb") as fh:
        data = fh.read()
    if not data.startswith(b"PGDMP"):
        print("not a custom-format archive", file=sys.stderr)
        return 1
    matches = list(DEFN.finditer(data))
    if len(matches) != 1:
        print(f"expected exactly one TABLES DEFAULT ACL definition, found {len(matches)}", file=sys.stderr)
        return 1
    start = matches[0].start()
    # The definition is the whole length-prefixed string: sign byte 0, then the 4-byte little-endian length.
    if start < 5 or data[start - 5] != 0:
        print("the definition is not preceded by a custom-format string length", file=sys.stderr)
        return 1
    length = int.from_bytes(data[start - 4:start], "little")
    if length < len(matches[0].group(0)) or start + length > len(data) or length < len(CANARY) + 1:
        print("the length prefix does not cover the definition", file=sys.stderr)
        return 1
    canary = CANARY + b"x" * (length - len(CANARY) - 1) + b"\n"
    assert len(canary) == length
    out = data[:start] + canary + data[start + length:]
    assert len(out) == len(data)
    changed = [i for i in range(len(data)) if data[i] != out[i]]
    assert changed and changed[0] >= start and changed[-1] < start + length
    with open(dst, "wb") as fh:
        fh.write(out)
    print(f"patched {length} bytes at offset {start}")
    return 0


if __name__ == "__main__":
    if len(sys.argv) != 3:
        print(__doc__, file=sys.stderr)
        sys.exit(2)
    sys.exit(main(sys.argv[1], sys.argv[2]))
