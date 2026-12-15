# seminaris

Builds iCalendar feeds, one file per seminar in `calendars/`, with the last 200
seminar talks of the UAB Mathematics Department. The data comes from the
department's **public** seminar page
(`https://mat.uab.cat/departament/uab/seminaris_nou.php`), so no login or
password is needed.

## Setup

```sh
pip install -r requirements.txt     # requests, beautifulsoup4 (Python ≥ 3.9)
```

## Building the feed

```sh
python3 seminaris.py build                        # writes one file per seminar in ./calendars
python3 seminaris.py build -d ~/public/calendars  # write them somewhere else
python3 seminaris.py -q build                     # quiet, for cron
```

The public page shows one month at a time. `build`:

1. reads the next 6 months, then goes back month by month until it has
   200 talks (change with `-n`), about 30 requests in about 10 seconds;
2. reads each talk's seminar, title, speaker and affiliation, date and time,
   room, research group ("Web"), abstract, and the green "qG" badge (`badge-grau`),
   which means "Apte per grau";
3. writes one event per talk. Times are Europe/Madrid. Since its redesign
   (November 2026) the page prints times in UTC (a 15:00 talk shows as
   "Hora: 14:00" in winter), so they are converted. If the page is fixed,
   set `PAGE_TIMEZONE = TZ` in `seminaris.py`. Each event lasts one
   hour, because the page gives no end time.

An event looks like this:

- **Title:** `[Teoria d'Anells] Adriana Fernández Quero: Non-amenable C$^*$-superrigid groups…`
- **Location:** the Lloc field.
- **Description:** title, speaker and affiliation, seminar, research group,
  "Apte per grau", the abstract and the link to the public seminar page.
- **Category:** the seminar name, for colour coding or filtering.
- **UID:** made from the seminar and the start time, since the page has no
  talk numbers. Editing a talk's title or room updates the event; moving it
  to another time replaces it.

The months read are cached in `~/.cache/seminaris/months.json`.

## Quick update

```sh
python3 seminaris.py update        # a handful of requests, about 2 seconds
```

`update` reads again only the months that can still change:

- the months from 7 days ago until now;
- any month that was read before it had settled (its end plus 7 days), or that
  is missing from the cache;
- the next 6 months.

Older months come from the cache. A month that is read again replaces its
cached copy completely, so edited, added and deleted talks are all picked up.
If the cache is empty, `update` does a full `build` instead. A `build` from
time to time also catches late edits to old talks.

## Per-seminar calendars and the `seminaris.php` API

The calendars live in `calendars/` (change with `-d DIR`):
`geometria-tropical.ics`, `topologia.ics`, `analisi.ics`, … have one seminar
each, and `index.json` lists them. `seminaris.php` merges them on request.

`seminaris.php` serves a personalised feed from these files:

| Request | Answer |
|---|---|
| `seminaris.php` | a web page: how to subscribe, every seminar with its talks, checkboxes, and a box with the ready-made URL |
| `seminaris.php?topic=Geometria Tropical&Topologia&Analisi` | one calendar with the talks of these three seminars, and no others |
| `seminaris.php?all` | one calendar with all seminars |
| `seminaris.php?list` | JSON list of the seminars, with a ready-made URL for each |

The web page (in Catalan) needs no extra files; its wording and style are in
`seminaris.php` (`send_page()`, `PAGE_CSS`, `PAGE_JS`). From top to bottom it has:

1. a calendar (FullCalendar: month, week and list views) with all the talks,
   each seminar in its own colour, a colour legend, and a detail box when
   you click a talk, with its abstract (LaTeX is typeset with MathJax, which
   is loaded only when a talk is first opened);
2. instructions for Google Calendar, Outlook and Apple Calendar;
3. a checkbox for each seminar, with its upcoming and past talks. Ticking
   seminars also filters the calendar, and builds the subscription URL in a
   box with a Copy button, "Open in calendar app" (`webcal://`) and
   "Add to Google Calendar" links.

The colours are fixed per seminar in `SEMINAR_COLORS` (by seminar name), so they
never change when seminars are added. A new seminar gets a colour derived from
its name; add it to `SEMINAR_COLORS` to choose its colour. The page loads
FullCalendar 6.1.20 from the jsDelivr CDN, so visitors need internet access to
see the calendar (the checkbox list and links work without it). The look
follows the department's teaching-calendar page.

- Topic names ignore case, accents, spaces and punctuation: `Analisi`,
  `anàlisi` and `ANÀLISI` are the same, and so are `teoria-danells` and
  `Teoria d'Anells`. `Geometria` means only "Geometria", not
  "Geometria Tropical".
- `topic=A&topic=B` also works.
- Unknown topics are skipped and named in the `X-Seminaris-Unknown-Topics`
  header. If no requested topic exists, the answer is 404 with the list of
  seminars.
- Responses carry `ETag`/`Last-Modified`, so polling calendar apps get a
  cheap `304 Not Modified` when nothing changed.

To deploy, put `seminaris.php` on a web server with PHP ≥ 7.4 (no extensions
needed). Point `CALENDARS_DIR` at the top of the file, or the
`SEMINARIS_CALENDARS_DIR` environment variable, to the directory the Python
script writes. By default this is `calendars/` next to `seminaris.php`. The
web server only needs read access. If the PHP page runs on another machine,
copy that directory over after each update, e.g. with `rsync`.

## Static copy on GitHub Pages

Since December 2026 the department serves its own installation of
`seminaris.php` at `https://mat.uab.cat/departament/uab/seminaris_nou.php`
(the address the old talk listing had). It makes the calendars from its
database every day at 09:00 UTC. That address no longer has the talk
listing, so `build` and `update` no longer work against it.

The GitHub Actions workflow `.github/workflows/pages.yml` publishes a static
copy of the site on GitHub Pages. It runs every day at 09:30 UTC, on every
push to `main` that changes the scripts, and on demand ("Run workflow" in the
Actions tab). It:

1. unpacks the previous `gh-pages` branch, so seminars that no longer have
   recent talks stay listed and their subscription links keep working;
2. runs `python seminaris.py mirror -d site/calendars`. This reads the
   department's `?list`, then each seminar's `?topic=…` calendar (GET requests
   only). Names that differ only in spaces count as one seminar, and nothing
   is written unless every calendar downloaded correctly;
3. renders the page with PHP's command-line tool, in static mode
   (`SEMINARIS_STATIC=1 php seminaris.php > index.html`), and
   `calendars/all.ics` (`php seminaris.php all`);
4. force-pushes the result as a single commit to `gh-pages`, so the
   repository doesn't grow every day.

GitHub Pages can't run PHP, so the static page cannot offer one combined link
for several seminars. Instead, ticking seminars shows one subscription link
per seminar (`calendars/<seminar>.ics`), or `calendars/all.ics` when all are
ticked.

One-time setup: Settings → Pages → Build and deployment → Source: "Deploy
from a branch", branch `gh-pages`, folder `/ (root)`. The branch exists after
the workflow's first run.

## Safety

The program only ever sends one kind of request: the public page's own month
filter (`POST seminari=0, any=<year>, mes=<month>` to `seminaris_nou.php`).
It needs no credentials, never follows links found on the page, and never
follows redirects. Before replacing a cached month it checks that the page
really is the seminar page and that every talk on it was read; otherwise the
run stops with an error and the cache and calendars are left as they were.

## Keeping it up to date

Example crontab: a quick update every hour, and a full scan every Sunday night.

```cron
0 * * * *  cd /path/to/seminaris && python3 seminaris.py -q update -d /var/www/html/calendars
30 3 * * 0 cd /path/to/seminaris && python3 seminaris.py -q build  -d /var/www/html/calendars
```

## Debugging

```sh
python3 seminaris.py build -n 20 --dump pages/   # also saves the raw month pages
python3 seminaris.py parse pages/2026-11.html    # shows the talks read from saved pages
```
