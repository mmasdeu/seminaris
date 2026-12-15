#!/usr/bin/env python3
"""
seminaris.py - build iCalendar (.ics) feeds of the seminar talks of the UAB
Mathematics Department, from the department's public seminar page
(https://mat.uab.cat/departament/uab/seminaris_nou.php). No login is needed.

    python3 seminaris.py build      # full scan: the last 200 talks, one calendar per seminar
    python3 seminaris.py update     # quick: only the months that can still change

The public page shows one month at a time; a month is requested by sending the
page's own filter form (POST seminari=0, any=<year>, mes=<month>). That is the
only request this program makes: it never follows links and never sends
anything else.
"""
from __future__ import annotations

import argparse
import hashlib
import html as htmllib
import json
import os
import re
import sys
import time
import unicodedata
from dataclasses import asdict, dataclass, field
from datetime import date, datetime, timedelta, timezone
from pathlib import Path
from zoneinfo import ZoneInfo

import requests
import warnings

from bs4 import BeautifulSoup, MarkupResemblesLocatorWarning
from requests.adapters import HTTPAdapter
from urllib3.util.retry import Retry
from urllib.parse import quote

# --------------------------------------------------------------------------- #
# Configuration
# --------------------------------------------------------------------------- #

PUBLIC_URL = "https://mat.uab.cat/departament/uab/seminaris_nou.php"
# Since December 2026 the department serves its own installation of seminaris.php
# at PUBLIC_URL (calendars made from its database); `mirror` copies those.
DEPARTMENT_FEED = PUBLIC_URL
MAX_ENTRIES = 200
LOOKAHEAD = 6                          # always read this many months ahead
LOOKBACK_EMPTY_MAX = 24                # build: give up after this many empty months in a row

TZ = ZoneInfo("Europe/Madrid")
DURATION = timedelta(hours=1)          # the page gives no end time
RECHECK_WINDOW = timedelta(days=7)     # a month can still change until 7 days after it ends
CALENDAR_NAME = "Seminaris Matemàtiques UAB"
USER_AGENT = "seminaris-ics/2.0"
TIMEOUT = 30

CACHE_DIR = Path(os.environ.get("XDG_CACHE_HOME") or Path.home() / ".cache") / "seminaris"
CACHE_FILE = CACHE_DIR / "months.json"
CACHE_VERSION = 3

QUIET = False
warnings.filterwarnings("ignore", category=MarkupResemblesLocatorWarning)


def log(*args) -> None:
    if not QUIET:
        print(*args, file=sys.stderr)


def warn(*args) -> None:
    print("warning:", *args, file=sys.stderr)


# --------------------------------------------------------------------------- #
# Fetching the public page
# --------------------------------------------------------------------------- #

class Fetcher:
    """Sends the public page's month filter. Nothing else is ever requested."""

    def __init__(self, delay: float = 0.25):
        self.delay = delay
        self.s = requests.Session()
        self.s.headers["User-Agent"] = USER_AGENT
        retry = Retry(total=4, backoff_factor=1.0, redirect=False,
                      status_forcelist=(429, 500, 502, 503, 504),
                      allowed_methods=frozenset({"POST"}))
        self.s.mount("https://", HTTPAdapter(max_retries=retry))

    def month(self, year: int, month: int) -> str:
        time.sleep(self.delay)
        r = self.s.post(PUBLIC_URL, timeout=TIMEOUT, allow_redirects=False,
                        data={"seminari": "0", "any": str(year), "mes": str(month)})
        if r.status_code != 200:
            raise requests.HTTPError(f"HTTP {r.status_code} for {year}-{month:02d}")
        r.encoding = "utf-8"
        return r.text


# --------------------------------------------------------------------------- #
# Parsing
# --------------------------------------------------------------------------- #

def one_line(s: str) -> str:
    return " ".join(s.split())


def norm(s: str) -> str:
    """Lowercase, no accents, single spaces."""
    s = unicodedata.normalize("NFKD", s)
    return one_line("".join(c for c in s if not unicodedata.combining(c)).lower())


MONTHS = {
    # Catalan (the list writes e.g. "Mai" for May)
    "gener": 1, "febrer": 2, "marc": 3, "abril": 4, "maig": 5, "juny": 6, "juliol": 7,
    "agost": 8, "setembre": 9, "octubre": 10, "novembre": 11, "desembre": 12,
    # Spanish and English, just in case
    "enero": 1, "febrero": 2, "marzo": 3, "mayo": 5, "junio": 6, "julio": 7, "agosto": 8,
    "septiembre": 9, "noviembre": 11, "diciembre": 12,
    "january": 1, "february": 2, "march": 3, "april": 4, "may": 5, "june": 6, "july": 7,
    "august": 8, "september": 9, "october": 10, "november": 11, "december": 12,
}


def month_number(word: str) -> int | None:
    """'maig', 'mai', 'set', 'Desembre' -> month number (exact or unique prefix)."""
    word = word.strip(".")
    if word in MONTHS:
        return MONTHS[word]
    if len(word) < 3:
        return None
    hits = {n for name, n in MONTHS.items() if name.startswith(word)}
    return hits.pop() if len(hits) == 1 else None


def parse_when(text: str) -> str | None:
    """'18-11-2026 15:00' or 'Dimecres, 18 Novembre 2026 15:00' -> ISO string.

    Returns an aware ISO datetime, or an ISO date if there is no time."""
    t = norm(text)
    m = re.search(r"\b(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})\b(?:\s+(\d{1,2})[:.](\d{2}))?", t)
    if m:
        day, month, year = int(m[1]), int(m[2]), int(m[3])
    else:
        m = re.search(r"\b(\d{1,2})\s+(?:de\s+|d')?([a-z]+)\.?\s+(?:de\s+)?(\d{4})\b"
                      r"(?:\D{0,10}?(\d{1,2})[:.](\d{2}))?", t)
        if not m or not month_number(m[2]):
            return None
        day, month, year = int(m[1]), month_number(m[2]), int(m[3])
    try:
        if m[4] is None:
            return date(year, month, day).isoformat()
        return datetime(year, month, day, int(m[4]), int(m[5]), tzinfo=TZ).isoformat()
    except ValueError:
        return None


@dataclass
class Talk:
    title: str = ""
    speaker: str = ""
    location: str = ""
    seminar: str = ""
    group: str = ""
    for_undergrads: str = ""
    abstract: str = ""
    start: str | None = None       # aware ISO datetime, or ISO date if no time
    uid: str = ""                  # filled in by assign_uids()

    url = PUBLIC_URL               # the page has no per-talk links

    @property
    def all_day(self) -> bool:
        return self.start is not None and "T" not in self.start

    def start_dt(self) -> datetime | None:
        if not self.start:
            return None
        if self.all_day:
            return datetime.combine(date.fromisoformat(self.start), datetime.min.time(), TZ)
        return datetime.fromisoformat(self.start)


# The page prints the times in UTC, not in Madrid time (since its redesign in
# November 2026: a 15:00 talk shows as "Hora: 14:00" in winter, 13:00 in
# summer). If the page is fixed, set this to TZ.
PAGE_TIMEZONE = timezone.utc

DAY_RE = re.compile(r"Dia:\s*(\d{1,2})/(\d{1,2})/(\d{4})")
TIME_RE = re.compile(r"Hora:\s*(\d{1,2})[:.](\d{2})")


def clean(text: str) -> str:
    """Single-line text; some entities on the page are escaped twice ("&amp;amp;")."""
    return one_line(htmllib.unescape(text))


def block_text(el) -> str:
    """Text of an element, keeping its <br> and paragraph breaks as newlines."""
    inner = el.decode_contents()
    inner = re.sub(r"<br\s*/?>|</?(?:p|div)\b[^>]*>", "\n", inner, flags=re.I)
    text = htmllib.unescape(BeautifulSoup(inner, "html.parser").get_text())
    lines = [one_line(line) for line in text.split("\n")]
    return re.sub(r"\n{3,}", "\n\n", "\n".join(lines)).strip()


def page_when(meta: str) -> str | None:
    """'Dia: 18/11/2026 ... Hora: 14:00' (page time) -> ISO datetime in Madrid time."""
    d, t = DAY_RE.search(meta), TIME_RE.search(meta)
    if not d:
        return None
    try:
        if not t:
            return date(int(d[3]), int(d[2]), int(d[1])).isoformat()
        dt = datetime(int(d[3]), int(d[2]), int(d[1]), int(t[1]), int(t[2]), tzinfo=PAGE_TIMEZONE)
        return dt.astimezone(TZ).isoformat()
    except ValueError:
        return None


def parse_month(html: str) -> list[Talk]:
    """All talks on one month page of the public seminar list.

    Each talk is a <div class='xerrada'> under an <h2> with the seminar name:
    xerrada-titol, xerrada-conferenciant, xerrada-meta (Dia / Hora / Lloc,
    with a 'badge-grau' span when it is "apte per grau"), a "Web:" paragraph
    and xerrada-abstract."""
    soup = BeautifulSoup(html, "html.parser")
    if soup.find("select", attrs={"name": "mes"}) is None:
        raise ValueError("this does not look like the seminar page")
    talks: list[Talk] = []
    for x in soup.select("div.xerrada"):
        h2 = x.find_previous("h2")
        title = x.select_one(".xerrada-titol")
        speaker = x.select_one(".xerrada-conferenciant")
        meta = x.select_one(".xerrada-meta")
        abstract = x.select_one(".xerrada-abstract")
        location, badge = "", False
        for span in (meta.find_all("span", recursive=False) if meta else []):
            if span.get_text().strip().startswith("Lloc:"):
                for b in span.select(".badge-grau"):
                    badge = True
                    b.decompose()
                location = clean(span.get_text(" "))[len("Lloc:"):].strip()
        group = ""
        for p in x.find_all("p", recursive=False):
            if p.get_text().strip().startswith("Web:"):
                group = clean(p.get_text(" "))[len("Web:"):].strip()
        if abstract:
            for label in abstract.find_all("strong", limit=1):
                if label.get_text().strip() == "Resum:":
                    label.decompose()
        talks.append(Talk(
            seminar=clean(h2.get_text(" ")) if h2 else "",
            title=clean(title.get_text(" ")) if title else "",
            speaker=clean(speaker.get_text(" ")) if speaker else "",
            start=page_when(meta.get_text(" ") if meta else ""),
            location=location,
            group=group,
            abstract=block_text(abstract) if abstract else "",
            for_undergrads="Sí" if badge else "No",
        ))

    # Sanity check: every "Dia: dd/mm/yyyy" on the page must have become a talk.
    expected = len(DAY_RE.findall(soup.get_text(" ")))
    if expected != len(talks):
        raise ValueError(f"found {expected} talks on the page but could read only {len(talks)} "
                         "(has the page layout changed?)")
    for t in talks:
        if not t.start:
            warn(f"cannot read the date of {t.seminar!r} / {t.title!r}")
    # The same talk entered twice: keep one.
    unique, seen = [], set()
    for t in talks:
        key = (t.seminar, t.start, t.title, t.speaker)
        if key not in seen:
            seen.add(key)
            unique.append(t)
    return unique


def assign_uids(talks: list[Talk]) -> None:
    """Stable event IDs: from seminar and start time, so that editing a title or
    room updates the event instead of creating a new one."""
    groups: dict[str, list[Talk]] = {}
    for t in talks:
        groups.setdefault(f"{norm(t.seminar)}|{t.start}", []).append(t)
    for key, group in groups.items():
        group.sort(key=lambda t: (norm(t.title), norm(t.speaker)))
        for n, t in enumerate(group):
            k = key if n == 0 else f"{key}|{norm(t.title)}|{norm(t.speaker)}"
            t.uid = "seminari-" + hashlib.sha1(k.encode()).hexdigest()[:20] + "@mat.uab.cat"


# --------------------------------------------------------------------------- #
# Months and cache
# --------------------------------------------------------------------------- #

Month = tuple[int, int]


def month_add(ym: Month, k: int) -> Month:
    t = ym[0] * 12 + ym[1] - 1 + k
    return t // 12, t % 12 + 1


def month_key(ym: Month) -> str:
    return f"{ym[0]:04d}-{ym[1]:02d}"


def parse_month_key(key: str) -> Month:
    y, m = key.split("-")
    return int(y), int(m)


def this_month(d: datetime) -> Month:
    return d.year, d.month


def month_end(ym: Month) -> datetime:
    y, m = month_add(ym, 1)
    return datetime(y, m, 1, tzinfo=TZ)


@dataclass
class MonthData:
    fetched_at: str
    talks: list[Talk] = field(default_factory=list)

    def settled(self, ym: Month) -> bool:
        """Fetched long enough after the month ended that it won't change any more."""
        return datetime.fromisoformat(self.fetched_at) >= month_end(ym) + RECHECK_WINDOW


def load_cache() -> dict[Month, MonthData]:
    try:
        data = json.loads(CACHE_FILE.read_text())
        if data.get("version") != CACHE_VERSION:
            return {}
        return {parse_month_key(k): MonthData(v["fetched_at"], [Talk(**t) for t in v["talks"]])
                for k, v in data["months"].items()}
    except (FileNotFoundError, ValueError, TypeError, KeyError):
        return {}


def save_cache(months: dict[Month, MonthData]) -> None:
    CACHE_DIR.mkdir(parents=True, exist_ok=True)
    tmp = CACHE_FILE.with_suffix(".tmp")
    tmp.write_text(json.dumps(
        {"version": CACHE_VERSION,
         "months": {month_key(ym): {"fetched_at": md.fetched_at, "talks": [asdict(t) for t in md.talks]}
                    for ym, md in sorted(months.items())}},
        ensure_ascii=False, indent=1))
    os.replace(tmp, CACHE_FILE)


def start_key(talk: Talk) -> datetime:
    return talk.start_dt() or datetime.min.replace(tzinfo=TZ)


# --------------------------------------------------------------------------- #
# iCalendar output
# --------------------------------------------------------------------------- #

def ics_escape(s: str) -> str:
    return (s.replace("\\", "\\\\").replace(";", "\\;").replace(",", "\\,")
             .replace("\r\n", "\n").replace("\n", "\\n"))


def ics_fold(line: str) -> str:
    """Fold content lines at 75 octets (RFC 5545 section 3.1)."""
    if len(line.encode()) <= 75:
        return line
    parts, cur, limit = [], b"", 75
    for ch in line:
        enc = ch.encode()
        if len(cur) + len(enc) > limit:
            parts.append(cur.decode())
            cur, limit = b"", 74
        cur += enc
    parts.append(cur.decode())
    return "\r\n ".join(parts)


def utc_stamp(dt: datetime) -> str:
    return dt.astimezone(timezone.utc).strftime("%Y%m%dT%H%M%SZ")


def speaker_name(speaker: str) -> str:
    """'Joachim Kock (UAB)' -> 'Joachim Kock'"""
    return re.sub(r"\s*\([^()]*\)\s*$", "", speaker) or speaker


def talk_summary(t: Talk) -> str:
    text = t.title or "Xerrada"
    if t.speaker:
        text = f"{speaker_name(t.speaker)}: {text}"
    if t.seminar:
        text = f"[{t.seminar}] {text}"
    return text


def talk_description(t: Talk) -> str:
    lines = [t.title, t.speaker]
    if t.seminar:
        lines.append(f"Seminari: {t.seminar}")
    if t.group:
        lines.append(t.group)
    if t.for_undergrads:
        lines.append(f"Apte per grau: {t.for_undergrads}")
    if t.abstract:
        lines += ["", t.abstract]
    lines += ["", t.url]
    return "\n".join(line for line in lines if line is not None).strip()


def build_ics(talks: list[Talk], name: str = CALENDAR_NAME) -> str:
    now = utc_stamp(datetime.now(timezone.utc))
    out = [
        "BEGIN:VCALENDAR",
        "VERSION:2.0",
        "PRODID:-//seminaris-ics//mat.uab.cat//CA",
        "CALSCALE:GREGORIAN",
        "METHOD:PUBLISH",
        f"X-WR-CALNAME:{ics_escape(name)}",
        "X-WR-TIMEZONE:Europe/Madrid",
        "REFRESH-INTERVAL;VALUE=DURATION:PT1H",
        "X-PUBLISHED-TTL:PT1H",
    ]
    for t in talks:
        if not t.start:
            continue
        out += ["BEGIN:VEVENT", f"UID:{t.uid}", f"DTSTAMP:{now}"]
        if t.all_day:
            d = date.fromisoformat(t.start)
            out += [f"DTSTART;VALUE=DATE:{d:%Y%m%d}",
                    f"DTEND;VALUE=DATE:{d + timedelta(days=1):%Y%m%d}"]
        else:
            st = t.start_dt()
            out += [f"DTSTART:{utc_stamp(st)}", f"DTEND:{utc_stamp(st + DURATION)}"]
        out.append(f"SUMMARY:{ics_escape(talk_summary(t))}")
        if t.location:
            out.append(f"LOCATION:{ics_escape(t.location)}")
        out.append(f"DESCRIPTION:{ics_escape(talk_description(t))}")
        if t.seminar:
            out.append(f"CATEGORIES:{ics_escape(t.seminar)}")
        out += [f"URL:{t.url}", "END:VEVENT"]
    out.append("END:VCALENDAR")
    return "".join(ics_fold(line) + "\r\n" for line in out)


def write_atomic(path: Path, text: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(path.name + ".tmp")
    with open(tmp, "w", encoding="utf-8", newline="") as fh:
        fh.write(text)
    os.replace(tmp, path)


NO_SEMINAR = "Altres"


def slugify(name: str) -> str:
    """'Geometria Tropical' -> 'geometria-tropical', 'Col·loqui' -> 'col-loqui'"""
    return re.sub(r"[^a-z0-9]+", "-", norm(name)).strip("-") or "altres"


def write_topic_calendars(talks: list[Talk], directory: Path) -> int:
    """Write one calendar per seminar plus index.json, for seminaris.php.

    A seminar stays in the index once it has been seen, with an empty
    calendar while none of its talks are among the last 200, so that
    subscriptions to it keep working. index.json is written last, so it
    never lists a file that doesn't exist yet."""
    directory.mkdir(parents=True, exist_ok=True)
    groups: dict[str, list[Talk]] = {}
    for t in talks:
        groups.setdefault(t.seminar or NO_SEMINAR, []).append(t)
    try:
        for entry in json.loads((directory / "index.json").read_text())["topics"]:
            groups.setdefault(entry["name"], [])
    except (FileNotFoundError, ValueError, KeyError, TypeError):
        pass

    entries, used = [], set()
    for name in sorted(groups, key=norm):
        slug = base = slugify(name)
        n = 2
        while slug in used:
            slug, n = f"{base}-{n}", n + 1
        used.add(slug)
        events = sorted(groups[name], key=start_key)
        write_atomic(directory / f"{slug}.ics", build_ics(events, f"{CALENDAR_NAME}: {name}"))
        entries.append({"name": name, "file": f"{slug}.ics",
                        "events": sum(1 for t in events if t.start)})
    index = {"updated": datetime.now(timezone.utc).isoformat(timespec="seconds"),
             "calendar": CALENDAR_NAME, "topics": entries}
    write_atomic(directory / "index.json", json.dumps(index, ensure_ascii=False, indent=1) + "\n")
    return len(entries)


# --------------------------------------------------------------------------- #
# Commands
# --------------------------------------------------------------------------- #

def fetch(fetcher: Fetcher, ym: Month, dump_dir: Path | None = None) -> MonthData:
    html = fetcher.month(*ym)
    if dump_dir:
        (dump_dir / f"{month_key(ym)}.html").write_text(html, encoding="utf-8")
    talks = parse_month(html)
    log(f"{month_key(ym)}: {len(talks)} talks")
    return MonthData(datetime.now(TZ).isoformat(timespec="seconds"), talks)


def write_feed(months: dict[Month, MonthData], args) -> None:
    """Keep the max_entries most recent talks, cache the months they come from,
    and write the per-seminar calendars."""
    talks = [t for md in months.values() for t in md.talks]
    kept = sorted(talks, key=start_key, reverse=True)[:args.max_entries]
    if kept:
        oldest = this_month(start_key(kept[-1]))
        months = {ym: md for ym, md in months.items() if ym >= oldest}
    save_cache(months)
    assign_uids(kept)
    undated = [t.title for t in kept if not t.start]
    if undated:
        warn(f"no date for {undated}; left out of the calendar")
    n = write_topic_calendars(kept, Path(args.calendars_dir))
    log(f"wrote {len(kept) - len(undated)} events in {n} seminar calendars to {args.calendars_dir}/")


def look_ahead(fetcher: Fetcher, months: dict[Month, MonthData], now_ym: Month,
               dump_dir: Path | None = None) -> None:
    """Read the next LOOKAHEAD months (talks are rarely announced further ahead)."""
    for k in range(1, LOOKAHEAD + 1):
        ym = month_add(now_ym, k)
        months[ym] = fetch(fetcher, ym, dump_dir)


def cmd_build(args) -> int:
    """Full scan: the future months, then back in time until max_entries talks."""
    dump_dir = Path(args.dump) if args.dump else None
    if dump_dir:
        dump_dir.mkdir(parents=True, exist_ok=True)
    fetcher = Fetcher(args.delay)
    now_ym = this_month(datetime.now(TZ))
    months: dict[Month, MonthData] = {}
    look_ahead(fetcher, months, now_ym, dump_dir=dump_dir)

    ym, empty = now_ym, 0
    while sum(len(md.talks) for md in months.values()) < args.max_entries and empty < LOOKBACK_EMPTY_MAX:
        months[ym] = fetch(fetcher, ym, dump_dir)
        empty = 0 if months[ym].talks else empty + 1
        ym = month_add(ym, -1)
    log(f"{sum(len(md.talks) for md in months.values())} talks in {len(months)} months")
    write_feed(months, args)
    return 0


def cmd_update(args) -> int:
    """Quick update: re-read only the months that can still change. Those are
    the months from 7 days ago until now, any month that was read before it had
    settled (ended + 7 days) or is missing from the cache, and the future
    months. Older months come from the cache. A month that is read again
    replaces its cached copy, so edited and deleted talks are picked up."""
    months = load_cache()
    if not months:
        log("the cache is empty: doing a full build instead")
        args.dump = None
        return cmd_build(args)

    fetcher = Fetcher(args.delay)
    now = datetime.now(TZ)
    now_ym = this_month(now)
    first = min(this_month(now - RECHECK_WINDOW),
                min((ym for ym, md in months.items() if ym <= now_ym and not md.settled(ym)), default=now_ym))
    ym = min(min(months), first)
    while ym <= now_ym:                    # also fills months missing from the cache
        if ym >= first or ym not in months:
            months[ym] = fetch(fetcher, ym)
        ym = month_add(ym, 1)
    look_ahead(fetcher, months, now_ym)
    write_feed(months, args)
    return 0


def topic_key(name: str) -> str:
    """Same matching as seminaris.php: no case, accents, spaces or punctuation."""
    return re.sub(r"[^a-z0-9]", "", norm(name))


def cmd_mirror(args) -> int:
    """Copy the per-seminar calendars that the department publishes with its own
    seminaris.php: SOURCE?list for the seminars, then SOURCE?topic=<name> for
    each. Only these GET requests are sent. Nothing is written unless every
    calendar was downloaded and looks right."""
    session = requests.Session()
    session.headers["User-Agent"] = USER_AGENT
    session.mount("https://", HTTPAdapter(max_retries=Retry(
        total=4, backoff_factor=1.0, redirect=False, status_forcelist=(429, 500, 502, 503, 504))))

    def get(query: str) -> str:
        time.sleep(args.delay)
        r = session.get(f"{args.source}?{query}", timeout=TIMEOUT, allow_redirects=False)
        if r.status_code != 200:
            raise requests.HTTPError(f"HTTP {r.status_code} for {args.source}?{query}")
        r.encoding = "utf-8"
        return r.text

    try:
        listing = json.loads(get("list"))
        listed = [(t["name"], int(t.get("events", 0))) for t in listing["topics"]]
    except (ValueError, KeyError, TypeError) as exc:
        raise ValueError(f"{args.source}?list is not the list of seminars ({exc})")

    directory = Path(args.calendars_dir)
    try:
        previous = [e["name"] for e in json.loads((directory / "index.json").read_text())["topics"]]
    except (FileNotFoundError, ValueError, KeyError, TypeError):
        previous = []

    # One entry per seminar: names that differ only in spaces or case are the
    # same seminar (the department's list has "Models ... " and "Models ...").
    seminars: dict[str, dict] = {}
    for name, events in listed + [(n, 0) for n in previous]:
        key = topic_key(name)
        if key and key not in seminars:
            seminars[key] = {"name": one_line(name), "listed": False, "events": 0}
        if key and (name, events) in listed:
            seminars[key]["listed"] = True
            seminars[key]["events"] += events

    calendars: dict[str, str] = {}
    for key, sem in seminars.items():
        title = f"{CALENDAR_NAME}: {sem['name']}"
        if not sem["listed"]:                  # dropped by the department: keep it, empty
            calendars[key] = build_ics([], title)
            continue
        text = get("topic=" + quote(sem["name"]))
        n = text.count("BEGIN:VEVENT")
        if not text.startswith("BEGIN:VCALENDAR") or "END:VCALENDAR" not in text:
            raise ValueError(f"the calendar of {sem['name']!r} is not an iCalendar file")
        if n != sem["events"]:
            warn(f"{sem['name']}: the list says {sem['events']} talks, the calendar has {n}")
        # Use the seminar's own name as the calendar title.
        text = re.sub(r"^X-WR-CALNAME:.*?\r\n(?![ \t])", lambda m: ics_fold("X-WR-CALNAME:" + ics_escape(title)) + "\r\n",
                      text, count=1, flags=re.M | re.S)
        calendars[key] = text
        log(f"{sem['name']}: {n} talks")

    entries, used = [], set()
    for key in sorted(seminars, key=lambda k: norm(seminars[k]["name"])):
        slug = base = slugify(seminars[key]["name"])
        n = 2
        while slug in used:
            slug, n = f"{base}-{n}", n + 1
        used.add(slug)
        write_atomic(directory / f"{slug}.ics", calendars[key])
        entries.append({"name": seminars[key]["name"], "file": f"{slug}.ics",
                        "events": calendars[key].count("BEGIN:VEVENT")})
    index = {"updated": listing.get("updated") or datetime.now(timezone.utc).isoformat(timespec="seconds"),
             "calendar": CALENDAR_NAME, "topics": entries}
    write_atomic(directory / "index.json", json.dumps(index, ensure_ascii=False, indent=1) + "\n")
    log(f"mirrored {sum(e['events'] for e in entries)} talks in {len(entries)} seminar calendars "
        f"to {directory}/")
    return 0


def cmd_parse(args) -> int:
    """Debug helper: parse saved month pages and print the talks found."""
    for p in args.files:
        for t in parse_month(Path(p).read_text(encoding="utf-8")):
            print(json.dumps(asdict(t), ensure_ascii=False, indent=2))
    return 0


def main(argv: list[str] | None = None) -> int:
    global QUIET
    ap = argparse.ArgumentParser(description="Build iCalendar feeds of the UAB Mathematics seminars.")
    ap.add_argument("-q", "--quiet", action="store_true", help="only print warnings and errors")
    ap.add_argument("--delay", type=float, default=0.25, help="seconds between requests (default 0.25)")
    sub = ap.add_subparsers(dest="cmd", required=True)

    feed = argparse.ArgumentParser(add_help=False)
    feed.add_argument("-d", "--calendars-dir", default="calendars",
                      help="directory for the per-seminar calendars read by "
                           "seminaris.php (default ./calendars)")
    feed.add_argument("-n", "--max-entries", type=int, default=MAX_ENTRIES,
                      help=f"number of most recent talks to include (default {MAX_ENTRIES})")

    b = sub.add_parser("build", parents=[feed],
                       help="full scan of the last 200 talks; writes the calendars")
    b.add_argument("--dump", metavar="DIR", help="also save the raw month pages in DIR (debugging)")
    sub.add_parser("update", parents=[feed],
                   help="quick update: only the months that can still change; writes the calendars")
    m = sub.add_parser("mirror", parents=[feed],
                       help="copy the per-seminar calendars published by the department's seminaris.php")
    m.add_argument("--source", default=DEPARTMENT_FEED,
                   help=f"URL of the department's seminaris.php (default {DEPARTMENT_FEED})")
    p = sub.add_parser("parse", help="(debug) parse saved month pages and print the talks")
    p.add_argument("files", nargs="+")

    args = ap.parse_args(argv)
    QUIET = args.quiet
    try:
        return {"build": cmd_build, "update": cmd_update, "mirror": cmd_mirror,
                "parse": cmd_parse}[args.cmd](args)
    except ValueError as exc:
        print(f"error: {exc}", file=sys.stderr)
        return 1
    except requests.RequestException as exc:
        print(f"error: network problem: {exc}", file=sys.stderr)
        return 1
    except KeyboardInterrupt:
        return 130


if __name__ == "__main__":
    sys.exit(main())
