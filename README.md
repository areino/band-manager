# Band Manager

A small, self-hosted band manager for musicians who play in more than one band. It keeps your practices, gigs, setlists and repertoires in one place, publishes them as a calendar feed, and exposes them to an AI assistant (Claude) through an MCP server, including two-way Spotify playlist support.

No database, no framework, no build step: plain PHP and one JSON file.

<!-- screenshot: home / "Upcoming" view -->

## Features

- **Multiple bands** in one app, each with an optional link (typically Instagram).
- **Practices**: place, date, time, duration, notes, and a "same slot every week" option for fixed rehearsals.
- **Gigs**: venue, date, time, duration, notes and an ordered **setlist** built from the band's repertoire.
- **Repertoire**: per song title, key, notes (artist, capo, tempo, anything you like) and links to Spotify, YouTube, Moises and Songsterr.
- **Calendar feed (.ics)**: subscribe from Proton Calendar or any calendar app that can subscribe to a URL; one feed for all bands, or one per band.
- **MCP server**: ask Claude things like "what's coming up this month?" or "add a gig at Sala X on 12 March with these songs".
- **Spotify**: create a playlist from a setlist or a whole repertoire, or import a Spotify playlist into a repertoire, each in a single tool call.
- **Local audio analysis**: a script on your computer detects key, tempo and a chord chart from any audio or video file and pushes them into a song, no cloud service and no AI involved.
- **Mobile-friendly** web UI with a single password login and a long-lived session.

<!-- screenshot: gig with setlist -->

## How it fits together

```
 Browser (you)  ──►  index.php  ──┐
                                  ├──►  data/data.json   (all your data)
 Calendar app   ──►  index.php?feed=TOKEN   (.ics)       │
                                  │                       │
 Claude (MCP)   ──►  mcp.php  ────┴──►  spotify.php  ──►  Spotify Web API
```

| File | Purpose |
|---|---|
| `index.php` | The web app (UI, login, calendar feed) |
| `mcp.php` | MCP server (JSON-RPC over HTTP) |
| `spotify.php` | Spotify client and the two Spotify tools |
| `spotify_auth.php` | One-time Spotify login |
| `api.php` | Small JSON API used by the local analysis script |
| `bm_analyze.py` | Local tool (runs on your computer, not on the server) |
| `config.php` | Loads `data/config.json` and defines the settings as constants |
| `data/config.json` | **All settings and secrets** (you create this) |
| `data/data.json` | Your data (created automatically) |
| `data/spotify_token.json` | Spotify refresh token (created by the one-time login) |
| `data/mcp.log` | Optional log of MCP tool calls |
| `data/sessions/` | Login sessions (created automatically) |

## Requirements

- PHP 8.1 or newer with the `curl` and `mbstring` extensions
- A web server with HTTPS (Apache, nginx, any shared hosting)
- Write permission on the `data/` folder
- For Spotify: a Spotify account (the developer app owner needs Premium)
- For the MCP server: an MCP client that supports remote servers with a bearer token (for example Claude)

## Installation

1. **Copy the files** to a folder on your hosting, for example `https://example.com/bands/`:
   `index.php`, `mcp.php`, `spotify.php`, `spotify_auth.php`, `config.php`, `api.php`.
2. **Create the `data/` folder** next to them (the app creates it if it can, but create it yourself to be safe).
3. **Block web access to `data/`.** It will contain your password, tokens and all your data. See [Protecting `data/`](#protecting-data).
4. **Create `data/config.json`** (see [Configuration](#configuration)).
5. Open `https://example.com/bands/` and log in with the password you set.
6. Create your first band, then add songs, practices and gigs.

### Protecting `data/`

Apache (`data/.htaccess`):

```apache
Require all denied
```

nginx (in your server block):

```nginx
location /bands/data/ { deny all; }
```

Then check it works: opening `https://example.com/bands/data/config.json` in a browser must return 403 or 404.

## Configuration

Everything lives in `data/config.json`. Each key becomes a constant used by the PHP files, so there is one place to change a password or token.

```json
{
  "TZ": "Europe/Madrid",
  "PASSWORD": "choose-a-strong-password",
  "FEED_TOKEN": "long-random-string-for-the-calendar-feed",
  "MCP_URL": "https://example.com/bands/mcp.php",
  "MCP_TOKEN": "long-random-string-for-the-mcp-server",
  "API_TOKEN": "long-random-string-for-the-local-analysis-tool",
  "ALLOW_WRITES": true,
  "LOG_CALLS": true,
  "SP_CLIENT_ID": "from the Spotify dashboard",
  "SP_CLIENT_SECRET": "from the Spotify dashboard",
  "SP_REDIRECT": "https://example.com/bands/spotify_auth.php",
  "SP_AUTH_KEY": "long-random-string-to-start-the-spotify-login",
  "SP_SCOPES": "playlist-modify-private playlist-modify-public playlist-read-private playlist-read-collaborative"
}
```

| Key | What it does |
|---|---|
| `TZ` | Time zone for dates, the calendar feed and logs |
| `PASSWORD` | Password for the web app |
| `FEED_TOKEN` | Secret that protects the calendar feed URL |
| `MCP_URL` | Public URL of `mcp.php`, shown in the app for convenience |
| `MCP_TOKEN` | Bearer token the MCP client must send |
| `API_TOKEN` | Bearer token for `api.php` (used by `bm_analyze.py`) |
| `ALLOW_WRITES` | `false` makes the MCP server read-only (no add/import tools) |
| `LOG_CALLS` | Append every MCP tool call to `data/mcp.log` |
| `SP_CLIENT_ID`, `SP_CLIENT_SECRET` | Credentials of your Spotify developer app |
| `SP_REDIRECT` | Redirect URI, must match the one registered at Spotify exactly |
| `SP_AUTH_KEY` | Secret needed once to start the Spotify login |
| `SP_SCOPES` | Spotify permissions requested (leave as is) |

Generate random values with, for example, `openssl rand -hex 24`. Spotify keys are only needed if you use the Spotify tools.

## Integrations

### Calendar (Proton Calendar or any compatible app)

The app publishes a standard iCalendar (`.ics`) feed that includes practices (weekly ones as recurring events) and gigs (with the setlist in the description). It works with any calendar that can subscribe to a URL: Proton Calendar, Google Calendar, Apple Calendar, Outlook, Thunderbird and others.

Open the **Integrations** tab to find your links:

| Link | Content |
|---|---|
| `…/index.php?feed=FEED_TOKEN` | All bands |
| `…/index.php?feed=FEED_TOKEN&b=BAND_ID` | One band |
| `…/index.php?feed=FEED_TOKEN&dl=1` | Download a `.ics` file (one-off import) |

**Proton Calendar (web):** click "+" next to *My calendars* → *Add calendar from URL*, paste a link.

Notes:

- The subscription is **read-only** and refreshes on the calendar provider's schedule, not instantly (anywhere from minutes to a day, depending on the app).
- Your site must be reachable over HTTPS for most providers.
- Anyone with the link can read your schedule, so treat it like a password. Change `FEED_TOKEN` to invalidate it.

<!-- screenshot: Integrations tab -->

### MCP server (Claude and other MCP clients)

`mcp.php` is a minimal, stateless MCP server (Streamable HTTP, JSON-RPC 2.0). It lets an AI assistant read and update your band data through tools, so you can manage your schedule in plain language.

- **Endpoint:** your `MCP_URL`
- **Authentication:** `Authorization: Bearer <MCP_TOKEN>` on every request
- **Transport:** HTTP POST only

Add it to your MCP client as a remote/custom server using the URL and token (the Integrations tab shows both). In Claude, that is a custom connector; check your client's documentation for where to enter a bearer token.

**Tools**

| Tool | Type | What it does |
|---|---|---|
| `list_bands` | read | Bands with ids and repertoire sizes |
| `list_upcoming` | read | Upcoming practices (weekly ones expanded) and gigs, optionally filtered by band and window |
| `list_songs` | read | A band's repertoire with keys, notes and links |
| `get_gig` | read | Full gig details with the ordered setlist |
| `add_practice` | write | Add a practice (optionally weekly) |
| `add_gig` | write | Add a gig, optionally with a setlist |
| `add_song` | write | Add a song to a repertoire |
| `set_gig_setlist` | write | Replace a gig's setlist |
| `spotify_create_playlist` | Spotify | Create a Spotify playlist from a setlist or repertoire |
| `spotify_import_playlist` | write | Import a Spotify playlist into a repertoire |

Set `ALLOW_WRITES` to `false` for a read-only server. With `LOG_CALLS` on, each call is appended to `data/mcp.log` as one JSON line (time, tool, arguments, error, duration); the log rotates at about 1 MB. Note that the server only sees tool calls, never your actual chat messages.

Quick test from a terminal:

```bash
curl -s https://example.com/bands/mcp.php \
  -H "Authorization: Bearer YOUR_MCP_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

### Spotify

Spotify support is built into the MCP server and does the heavy lifting in PHP, so a whole setlist or playlist is handled in **one tool call** with minimal AI usage.

**One-time setup**

1. Go to <https://developer.spotify.com/dashboard> and create an app (the owner account needs Spotify Premium).
2. Add your `SP_REDIRECT` URL as a Redirect URI, exactly as written in `config.json`.
3. Copy the Client ID and Client Secret into `config.json`, and set a random `SP_AUTH_KEY`.
4. Open `https://example.com/bands/spotify_auth.php?key=YOUR_SP_AUTH_KEY` in a browser and approve. The refresh token is stored in `data/spotify_token.json`, and tokens refresh automatically from then on.

**What it does**

- `spotify_create_playlist`: pass a `gig_id` (setlist, in order) or a `band` (whole repertoire). Songs with a stored Spotify link are used directly; the rest are searched by title plus the artist in the song's notes. The playlist is private by default. The result lists the songs matched by search (so you can check for wrong versions) and any not found. With `save_links: true`, found links are saved to the songs so the next playlist needs no searching.
- `spotify_import_playlist`: pass a playlist URL, URI or id and a band. Every track is added to the repertoire with its title, the artist(s) in the notes and the Spotify link. Songs already present (same link, or same title) are skipped.

Things to know:

- New Spotify apps start in a restricted "Personal" tier meant for non-commercial use. All Spotify calls use your own account, so band members do not need to connect anything.
- Reading playlists you do not own may be restricted by Spotify; if an import fails, copy the playlist into your own account first.
- Matching quality depends on what you write in the notes. Put the artist there.

### Local analysis tool (key, tempo, chords)

`bm_analyze.py` runs on **your own computer**. It reads an audio or video file, works out the key, the tempo and a chord chart with open-source tools, and sends the result to the song in Band Manager through `api.php`. Nothing leaves your machine except the small result (text), and no AI model or paid service is involved.

**What it does**

- Decodes any file `ffmpeg` can read (mp3, wav, flac, m4a, mp4, mov, mkv...).
- **Key**: Krumhansl-Schmuckler profile matching on the harmonic content.
- **Tempo**: beat tracking on the percussive part.
- **Chords**: one chord per beat (major, minor, optionally dominant/minor 7th), smoothed over time, grouped into bars, aligned so chord changes fall on bar lines, and printed as a text chart with repeated lines collapsed (`x3`).
- Stores `key`, `bpm` and `chords` on the song, creating the song if it does not exist. Existing values are kept unless you pass `--overwrite`. The artist goes in the song's notes, as everywhere else in the app.

**Install (on your computer)**

```bash
# ffmpeg: https://ffmpeg.org  (macOS: brew install ffmpeg, Debian/Ubuntu: apt install ffmpeg)
pip install librosa numpy scipy
```

Create `~/.config/bandmanager.json` (or use the `BM_URL` / `BM_TOKEN` environment variables, or the `--url` / `--token` flags):

```json
{ "url": "https://example.com/bands/api.php", "token": "your API_TOKEN from config.json" }
```

**Use**

```bash
./bm_analyze.py --list-bands

# analyse and look at the result first, nothing is sent
./bm_analyze.py song.mp3 --title "Jolene" --dry-run

# analyse and push
./bm_analyze.py song.mp3 --band "Blue Roses" --title "Jolene" --artist "Dolly Parton"

# from a video of your own rehearsal, a section of it only
./bm_analyze.py rehearsal.mp4 --band "Blue Roses" --title "Jolene" --start 12 --end 190
```

| Option | Use |
|---|---|
| `--bpm N` | Force the tempo. Fixes the common half-time / double-time mistake |
| `--key Am` | Force the key instead of detecting it |
| `--sevenths` | Also try dominant 7th and minor 7th chords (less reliable than triads) |
| `--beats-per-bar N` | For 3/4, 6/8 and similar (default 4) |
| `--offset-beats N` | Override the automatic bar alignment |
| `--bars-per-line N` | Layout of the chart (default 4) |
| `--no-chords` | Only key and tempo |
| `--overwrite` | Replace values already stored on the song |
| `--dry-run` | Print the result and do not send it |

Processing takes roughly 10-20 seconds for a typical song.

**How to read the result.** This is automatic analysis, so treat the chart as a **draft to check by ear**, not a transcription:

- Relative major/minor pairs (C and Am) are the classic mix-up; the script says when the key is a close call.
- Tempo can come out at half or double speed; use `--bpm`.
- Simple, clearly played songs come out best. Dense mixes, heavy distortion, key changes and tempo changes are harder.
- Chords are triads by default. Inversions, extensions and slash chords are not detected.
- A recording that starts abruptly may get its first bar wrong.

The chords and BPM appear on the song (in **Songs** and inside gig setlists, under a collapsible "Chords"), can be edited by hand in the song form, and Claude sees `bpm` and a `has_chords` flag in `list_songs` (not the chart itself, to keep token use low).

**The API** (`api.php`) is deliberately small: `GET ?action=bands` and `POST {"action":"song", ...}` with `Authorization: Bearer <API_TOKEN>`. It validates every field (key, 20-300 BPM, URLs, chart length) before writing anything and uses the same file locking as the MCP server. See the comments at the top of `api.php` for the fields.

## Usage

### Web app

| Tab | What you do |
|---|---|
| **Next** (Upcoming) | See the next practices and gigs across your bands |
| **Practice** | Add and edit practices; tick "Same slot every week" for fixed rehearsals |
| **Gigs** | Add gigs and build the setlist from the repertoire |
| **Songs** | Manage the repertoire: key, notes and Spotify / YouTube / Moises / Songsterr links |
| **Integrations** | Calendar feed links and MCP connection details |
| **⚙ Bands** | Create and edit bands, including an optional link (e.g. Instagram) |

The band selector at the top switches the active band; it is disabled on tabs that show all bands.

### Example prompts for Claude (via MCP)

- "What do I have in the next two weeks?"
- "Add a Blue Roses practice every Tuesday at 20:00 at the usual place."
- "Add a gig for Pechabares at Sala Sol on 2027-02-13 at 22:30, 90 minutes."
- "Set the setlist for the Sala Sol gig to: Bad Moon Rising, The Weight, Jolene."
- "Create a Spotify playlist from the Sala Sol setlist."
- "Make a playlist with the whole Blue Roses repertoire and save the links it finds."
- "Import this Spotify playlist into Palabras Necias: https://open.spotify.com/playlist/…"
- "List the songs in Blue Roses that have no Spotify link."

<!-- screenshot: Claude using the MCP tools -->

### Data format

Everything is stored in `data/data.json`:

```json
{
  "bands": [
    {
      "id": "12723c298e03",
      "name": "Example Band",
      "link": "https://instagram.com/example",
      "songs": [
        { "id": "e9157d356e65", "title": "Song", "key": "A", "notes": "Artist",
          "bpm": 100, "chords": "| Am | F | C | G |",
          "spotify": "https://open.spotify.com/track/…", "youtube": "", "moises": "", "songsterr": "" }
      ]
    }
  ],
  "practices": [
    { "id": "…", "band": "<band id>", "place": "Studio", "date": "2027-01-12", "time": "20:00",
      "dur": 120, "weekly": true, "notes": "" }
  ],
  "gigs": [
    { "id": "…", "band": "<band id>", "place": "Venue", "date": "2027-02-13", "time": "22:30",
      "dur": 90, "songs": ["<song id>"], "notes": "" }
  ]
}
```

`bpm` and `chords` are optional and only present when set. Dates are `YYYY-MM-DD`, times `HH:MM` (24 h). Because it is a plain file, you can read it from other scripts or pages, for example to list your gigs on a personal website.

## Security notes

- Everything sensitive is in `data/`: keep it unreachable from the web and out of version control.
- Use long random values for `FEED_TOKEN`, `MCP_TOKEN` and `SP_AUTH_KEY`, and a strong `PASSWORD`.
- Anyone with `API_TOKEN` can add and change songs; anyone with `MCP_TOKEN` can read and change your band data (unless `ALLOW_WRITES` is `false`); anyone with `FEED_TOKEN` can read your schedule.
- The web login uses a long-lived session cookie (one year) stored in `data/sessions/`. Use "Out" on shared devices.
- If a secret leaks, change it in `config.json` and, for `MCP_TOKEN`, update your MCP client too.

## Troubleshooting

| Problem | Likely cause |
|---|---|
| "Server config missing or invalid" | `data/config.json` is missing or is not valid JSON |
| Calendar link returns 403 | Wrong `FEED_TOKEN` in the URL |
| MCP returns 401 | Missing or wrong bearer token |
| MCP client does not show new tools | The client caches the tool list: reconnect it and start a new chat |
| "Spotify is not connected yet" | Run the one-time `spotify_auth.php?key=…` login |
| Spotify login says redirect URI mismatch | `SP_REDIRECT` differs from the URI registered in the Spotify dashboard |
| `bm_analyze.py`: "API said 401" | `API_TOKEN` in `data/config.json` does not match the token you gave the script |
| `bm_analyze.py`: "ffmpeg not found" | Install ffmpeg, or set `FFMPEG=/path/to/ffmpeg` |
| Spotify 403 on playlist actions | Account or app restrictions of Spotify's Personal tier; check the app settings in the dashboard |
| Logged out too often | Make sure `data/` is writable so `data/sessions/` can be created |
