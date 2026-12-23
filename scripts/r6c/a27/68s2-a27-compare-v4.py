#!/usr/bin/env python3
"""Pack 68s2 — A27 off-host comparison, v4 (OD-R6-2 v15 row A27, method (a)). Run with `python3 -I`.

Usage: python3 -I 68s2-a27-compare-v4.py <capture> <baseline fixture> <delta file> <step-P sha256>

v4 (review 68q, R14-L3): between BEGIN and the first header line only the six SET lines and blank lines are allowed.
v3 (review 68l): the capture's sha256 must equal the value recorded in sheet step P (N-L7); an unknown header key and
any line outside the expected structure are CANNOT VERIFY (I1); a NOT COVERED result names its cause class (I4).

<capture> is the raw terminal capture of sheet 68s step R (CRLF from a pseudo-terminal is accepted). The fixture and
the delta file are R6-B3c's committed files; their sha256 must equal the pins below (config/runtime_privilege_classes.php
at 0cfe0e35). Nothing is written. Exit: 0 MATCH, 1 FAIL, 2 CANNOT VERIFY (also for any unexpected error).

v2 (review 68i, A27-M1, A27-L5): the capture must show the host's pack self-check, BEGIN, exactly six SET lines,
ROLLBACK after the listing and `psql exit=0` after ROLLBACK; the session must be the superuser (B1 form); the minor must
be at or above `base` and at or below `reviewed-through`; the extension versions must equal the fixture's
`# Extensions:` line (otherwise FAIL, cause C-d). Semantics of the delta file are RuntimePrivilegeSurface::baseline():
a delta item keyed at or below the server's minor is OPTIONAL ('+' may be present, '-' may be absent).
"""
import hashlib
import re
import sys

PIN_FIXTURE = "178dad6499b5f8fc1028860364408049e5927db567b83ad4b778415e95497bce"
PIN_DELTAS = "2668ae2f455932d28b585cb4497f16539cbe00dac19f9be3edb99c487761fa62"
PIN_PACK = "2ea8dacf1772611abe6e3366cbd7c9339674b4cbdf4df8260d74cae5d028dbdb"
PACK_ID = "68g1 v2"
SET_LINES = 6
HEADER_KEYS = ("pack", "server_version_num", "transaction_read_only", "session_is_superuser",
               "application_database_marker", "pg_stat_statements", "plpgsql", "items", "sha256")
PRE_BEGIN_OK = ("Pager usage is off.", "Output format is unaligned.", "Tuples only is on.", "Default footer is off.")
SUDO_PROMPT = re.compile(r"\A\[sudo\] password for [A-Za-z0-9_.-]{1,32}: ?\Z")
LINE_RE = re.compile(r"\A[^|\x00-\x1F]+(\|[^|\x00-\x1F]+){3}\|(YES|NO)\Z")


class CannotVerify(Exception):
    pass


def doc_lines(text):
    return [line for line in text.split("\n") if line != "" and not line.startswith("#")]


def run(cap_path, fix_path, delta_path, p_sha):
    if not re.fullmatch(r"[0-9a-f]{64}", p_sha):
        raise CannotVerify("the step-P sha256 is not 64 lower-case hex characters")
    cap_bytes = open(cap_path, "rb").read()
    cap_sha = hashlib.sha256(cap_bytes).hexdigest()
    print(f"A27 capture sha256: {cap_sha}")
    if cap_sha != p_sha:
        raise CannotVerify("the capture's sha256 differs from the one recorded in step P (the capture changed)")
    fix_bytes = open(fix_path, "rb").read()
    delta_bytes = open(delta_path, "rb").read()
    if hashlib.sha256(fix_bytes).hexdigest() != PIN_FIXTURE:
        raise CannotVerify("the baseline fixture does not match its pin")
    if hashlib.sha256(delta_bytes).hexdigest() != PIN_DELTAS:
        raise CannotVerify("the delta file does not match its pin")
    fix_text = fix_bytes.decode("utf-8")
    base = doc_lines(fix_text)
    base_set = set(base)
    ext_line = [line for line in fix_text.split("\n") if line.startswith("# Extensions: ")]
    if len(ext_line) != 1:
        raise CannotVerify("the fixture has no single '# Extensions:' line")
    expected_ext = {}
    for item in ext_line[0][len("# Extensions: "):].split(", "):
        name, _, version = item.partition(" ")
        expected_ext[name] = version

    base_ver = reviewed = None
    items = []
    for entry in doc_lines(delta_bytes.decode("utf-8")):
        f = entry.split("|", 2)
        if len(f) == 2 and f[0] in ("base", "reviewed-through"):
            if f[0] == "base":
                base_ver = int(f[1])
            else:
                reviewed = int(f[1])
            continue
        if len(f) != 3 or not re.fullmatch(r"16\d{4}", f[0]) or f[1] not in ("+", "-"):
            raise CannotVerify("malformed delta line")
        if (f[1] == "+") == (f[2] in base_set):
            raise CannotVerify("a delta item's sign contradicts the base")
        items.append((int(f[0]), f[1], f[2]))
    if base_ver is None or reviewed is None or base_ver > reviewed:
        raise CannotVerify("delta base/reviewed-through missing")

    raw = cap_bytes.decode("utf-8", errors="strict")
    lines = [line.rstrip("\r") for line in raw.replace("\r\n", "\n").split("\n")]
    if any(re.search(r"\bERROR:|\bFATAL:|A27 ABORT", line) for line in lines):
        raise CannotVerify("the capture holds an ERROR, FATAL or A27 ABORT line")
    host = [line for line in lines if line.startswith("A27-HOSTCHECK|")]
    if host != [f"A27-HOSTCHECK|{PIN_PACK}|OK"]:
        raise CannotVerify("no single host self-check line for the pinned pack")
    if lines.count("A27-BEGIN") != 1 or lines.count("A27-END") != 1:
        raise CannotVerify("A27-BEGIN/A27-END markers missing or repeated")
    b, e = lines.index("A27-BEGIN"), lines.index("A27-END")
    first_hdr = next((i for i, line in enumerate(lines) if line.startswith("A27|")), None)
    if first_hdr is None or not first_hdr < b < e:
        raise CannotVerify("header and markers out of order")
    if lines.index(host[0]) > first_hdr:
        raise CannotVerify("the host self-check comes after the pack's output")
    if lines[:first_hdr].count("BEGIN") != 1:
        raise CannotVerify("no single BEGIN before the pack's output")
    begin = lines.index("BEGIN")
    if [line for line in lines[begin + 1:first_hdr] if line.strip()] != ["SET"] * SET_LINES:
        raise CannotVerify(f"between BEGIN and the header: not exactly {SET_LINES} SET lines and nothing else")
    tail = lines[e + 1:]
    if "ROLLBACK" not in tail:
        raise CannotVerify("no ROLLBACK after the pack's output")
    after_rb = tail[tail.index("ROLLBACK") + 1:]
    exits = [line for line in lines if line.startswith("psql exit=")]
    if exits != ["psql exit=0"] or "psql exit=0" not in after_rb:
        raise CannotVerify("no single 'psql exit=0' after ROLLBACK")
    # I1: nothing outside the expected structure.
    hc = lines.index(host[0])
    if any(line.strip() for line in lines[:hc]):
        raise CannotVerify("a stray line before the host self-check")
    pre = [line for line in lines[hc + 1:begin] if line.strip()]
    if any(not (line in PRE_BEGIN_OK or SUDO_PROMPT.match(line)) for line in pre) or len(set(pre)) != len(pre):
        raise CannotVerify("a stray line between the host self-check and BEGIN")
    rb = e + 1 + tail.index("ROLLBACK")
    if lines[e + 1:rb] or lines[rb + 1] != "psql exit=0" or any(line.strip() for line in lines[rb + 2:]):
        raise CannotVerify("a stray line after A27-END, between ROLLBACK and psql exit, or after psql exit")

    hdr = {}
    for line in lines[first_hdr:b]:
        if not line.startswith("A27|"):
            raise CannotVerify("an unexpected line inside the header")
        k, _, v = line[4:].partition("|")
        if k in hdr:
            raise CannotVerify(f"header {k} repeated")
        hdr[k] = v
    for k in HEADER_KEYS:
        if k not in hdr:
            raise CannotVerify(f"header {k} missing")
    unknown = sorted(set(hdr) - set(HEADER_KEYS))
    if unknown:
        raise CannotVerify(f"unknown header key(s): {', '.join(unknown)}")
    if hdr["pack"] != PACK_ID:
        raise CannotVerify(f"not the {PACK_ID} pack")
    if hdr["transaction_read_only"] != "on":
        raise CannotVerify("the transaction was not read-only")
    if hdr["session_is_superuser"] != "true":
        raise CannotVerify("not the B1 form (session is not the superuser)")
    if hdr["application_database_marker"] != "true":
        raise CannotVerify("not the application database")
    listing = lines[b + 1:e]
    if not re.fullmatch(r"\d+", hdr["items"]) or len(listing) != int(hdr["items"]):
        raise CannotVerify("item count differs from the server's count (truncated or altered capture)")
    digest = hashlib.sha256("".join(x + "\n" for x in listing).encode("utf-8")).hexdigest()
    if digest != hdr["sha256"]:
        raise CannotVerify("listing sha256 differs from the server's sha256 (altered capture)")
    if sorted(listing, key=lambda s: s.encode("utf-8")) != listing or len(set(listing)) != len(listing):
        raise CannotVerify("listing not sorted bytewise or not unique")
    if any(not LINE_RE.match(x) for x in listing):
        raise CannotVerify("a listing line is not a baseline-format line")
    if not re.fullmatch(r"16\d{4}", hdr["server_version_num"]):
        raise CannotVerify("not PostgreSQL 16")
    ver = int(hdr["server_version_num"])

    optional = {line: sign for (v, sign, line) in items if v <= ver}
    required = [x for x in base if x not in optional]
    have = set(listing)
    missing = [x for x in required if x not in have]
    extra = [x for x in listing if x not in base_set and optional.get(x) != "+"]
    print(f"A27 capture: pack {hdr['pack']}; server_version_num {ver}; read-only {hdr['transaction_read_only']}; "
          f"superuser session {hdr['session_is_superuser']}; pg_stat_statements {hdr['pg_stat_statements']}; "
          f"plpgsql {hdr['plpgsql']}")
    print(f"A27 listing: {len(listing)} items, sha256 {digest} (equals the server's)")
    print(f"Baseline: fixture {PIN_FIXTURE[:12]}… ({len(base)} lines), deltas {PIN_DELTAS[:12]}… "
          f"base {base_ver} reviewed-through {reviewed}; optional at this minor: {len(optional)}")
    for line, sign in optional.items():
        print(f"  optional {sign} {line} ({'present' if line in have else 'absent'})")
    for x in missing:
        print(f"MISSING {x}")
    for x in extra:
        print(f"EXTRA   {x}")
    reasons = []
    if ver < base_ver:
        reasons.append(f"NOT COVERED: minor {ver} below base {base_ver}; cause class C-b")
    if ver > reviewed:
        reasons.append(f"NOT COVERED: minor {ver} above reviewed-through {reviewed}; a C-a candidate (#47)")
    for name, version in expected_ext.items():
        if hdr.get(name) != version:
            reasons.append(f"C-d: extension {name} is {hdr.get(name)}, the fixture's is {version}")
    if missing or extra:
        reasons.append(f"DRIFT: {len(missing)} missing, {len(extra)} extra; classify each line C-a…C-e")
    if reasons:
        print("A27 RESULT: FAIL (" + "; ".join(reasons) + ")")
        return 1
    print("A27 RESULT: MATCH")
    return 0


def main():
    if len(sys.argv) != 5:
        print("A27 RESULT: CANNOT VERIFY (usage: capture fixture deltas step-P-sha256)")
        return 2
    try:
        return run(*sys.argv[1:])
    except CannotVerify as exc:
        print(f"A27 RESULT: CANNOT VERIFY ({exc})")
        return 2
    except Exception as exc:  # A27-L5: any unexpected error is CANNOT VERIFY, never FAIL
        print(f"A27 RESULT: CANNOT VERIFY (unexpected error: {type(exc).__name__}: {exc})")
        return 2


if __name__ == "__main__":
    sys.exit(main())
