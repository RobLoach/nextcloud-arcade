# Development

For whoever changes the code: building the app, what lives where, and
what it stores.

The rest of `docs/` is for people who use the app; which page is which is
[the table in the README](../README.md#documentation).

```sh
npm install
npm run build     # production bundles into js/
npm run watch     # rebuild on change
npm run cores     # fetch and extract the cores
npm run l10n:extract  # collect the strings to translate

composer install
composer test     # the unit test suite
composer psalm    # static analysis
```

GitHub Actions runs the same on every push to `master`, every pull
request, and every pre-release tag (one with `alpha`, `beta` or `rc` in
it): PHP linting on 8.3 and 8.4, the PHP and JavaScript test suites,
static analysis, a check that `appinfo/info.xml` validates against the
app store schema and agrees with `package.json` on the version, and a
rebuild of the bundles that fails if what is committed in `js/` differs
from it.

That last one runs every time rather than only at release: `js/` is
what a `git pull` installs, so a bundle left behind a change to `src/`
is one that ships. The chunk names carry a content hash, so any change
to `src/` renames files, and a rename is easy to leave unstaged.

None of that starts a Nextcloud server. `build/smoke-test.sh` is a smoke
test that does, and it only runs locally, by hand; CI does not run it. It
starts a real Nextcloud container (or uses one it is given), installs the
app, seeds ROMs, walks the endpoints a browser would, and does it all
again through an app upgrade. Unit tests and Psalm only see the app's own
code; the bugs this catches live in the server it runs inside.

Standing that server up is almost the whole of a run — the app's own part
of it takes seconds — so `SMOKE_REUSE=1 build/smoke-test.sh` keeps the
installed instance in a named volume and reuses it next time, putting it
back to how a run expects to find it first: around twenty seconds instead
of three minutes. Plain runs start from nothing every time, which is
what to fall back to when a failure might itself be about leftover
state. Each phase prints how long it took, so a run getting slower says
where.

The built bundles in `js/` are committed, so rebuild and commit them along
with any change to `src/` — and bump the patch version whenever the
bundles change, so browser caches roll instead of serving stale scripts.

## Project structure

```
appinfo/info.xml            App metadata, repair steps, settings registration
lib/CoreMap.php             Systems: extensions, mimetypes, cores, folder aliases
lib/CoreOptions.php         The core options offered in the settings
lib/AppInfo/Application.php Mimetype registration and event listeners
lib/Capabilities.php        The arcade key of the server's capabilities
lib/Controller/             Page, library, settings and save state endpoints
lib/Listener/               Files and Viewer script loading, Content Security Policy
lib/Middleware/             A failed request blamed on missing tables, not a bare 500
lib/Preview/                Box art as the Nextcloud preview of a ROM
lib/Migration/              The plays and games tables (Version*), and repair steps:
                            mimetypes and metadata on install and upgrade, old
                            storage converted, SNES titles read again, caches
                            dropped on disable
lib/Command/                The occ commands: bios, cleanup, cloudsync, repair, status, uninstall
lib/Activity/               What was played and saved, for the Activity stream
lib/Notification/           The word under the bell when a box art run is done
lib/BackgroundJob/          Looking for box art and reading ROMs, away from the browser
lib/Db/                     The games and plays tables, and their mappers
lib/Search/                 Search operators the library scan hands the server
lib/SetupChecks/            What the administration overview reports about the app
lib/Controls.php            What the keyboard does, and what it does by default
lib/RomHeader.php           The name a cartridge gives itself
build/translationtool.phar  Collects the strings to translate
build/smoke-test.sh         The app inside a real Nextcloud container
l10n/                       Translations, as Nextcloud reads them
lib/Service/                Settings, library, save states, thumbnails, history
lib/Settings/               The personal and administration settings pages
src/main.js                 The app page: player or games library
src/library.js              Games library views and pagination
src/librarypad.js           Browsing the library with a gamepad
src/viewer.js               The Viewer handler, loaded on every Files page
src/fileaction.js           The "Play with Arcade" entry in the file menu
src/files.js                The Arcade tab of the Files sidebar
src/session.js              Everything a running game needs, loaded on demand
src/player.js               Launcher, ROM fetching, zip extraction, SRAM
src/toolbar.js              Player control bar
src/panels/                 Save states, screenshots and resume panels
src/api.js                  Save state endpoints shared by the panels
src/dav.js                  The files over WebDAV, without the emulator along
src/paths.js                A path as the routes take it, in base64url
src/sidebar.js              Opening the Files sidebar from the app page
src/startslot.js            A game started in a slot asked for from the sidebar
src/corequeue.js            One request to the core's file system at a time
src/statecache.js           The save states of a game, held for the session
src/progress.js             The progress bar of a game on its way
src/toast.js                Everything the app says, said the one way
src/corelog.js              What the core prints, filtered down to what a player can act on
src/play.js                 Where a game opens from, shared by the Files entry points
src/icons.js                The icons of the player
src/touch.js                Virtual gamepad
src/settings.js             Personal settings page
src/picker.js               The file picker, loaded only when a folder is chosen
src/systems.js              System lookup shared by the frontend
src/keys.js                 Keys, as the browser and RetroArch each name them
src/format.js               Play times, worded the one way
src/wait.js                 Waiting for something, but not past a deadline
src/volume.js               A volume out of a hundred, as RetroArch's decibels
src/l10n.js                 Translated text, filled in as text and never as HTML
tests/unit/                 Unit tests of the PHP: controllers, services, listeners,
                            commands and repair steps, the server mocked
tests/js/                   Unit tests of the frontend modules, under vitest
templates/                  App page and settings markup
css/                        The library page, the player overlay, the settings and the Files tab
img/cores/                  Emulator cores
```

## HTTP endpoints

All of them are user-scoped and require a session.

Every route that takes a game's path takes it two ways: as `file`, the
path itself, or as `f`, the same path in base64url without padding. The
player sends `f`. ROM names carry quotes and brackets -- "Kirby's
Adventure (USA)" -- which a web application firewall in front of the
server reads as SQL and refuses in a query string, so the path travels as
nothing but letters, digits, `-` and `_`. `file` stays for old bookmarks.

| Method | Route | Purpose |
| --- | --- | --- |
| GET | `/apps/arcade/` | The app page; `?fileId=` plays a game, `?file=` still works for old bookmarks |
| GET | `/apps/arcade/arcade/library` | Games: `offset`, `limit`, `sort`, `order`, `search`, `system`, `tag`, `refresh` |
| GET/POST | `/apps/arcade/arcade/settings` | Personal settings |
| POST | `/apps/arcade/arcade/settings/admin` | The instance settings the admin page keeps |
| GET | `/apps/arcade/arcade/game` | What the app knows about one ROM, for the sidebar tab |
| GET | `/apps/arcade/arcade/suggest` | Folders that already hold ROMs, for the first run |
| GET | `/apps/arcade/arcade/states` | Save state slots of a game |
| GET/POST/DELETE | `/apps/arcade/arcade/state` | A save state slot |
| GET/POST | `/apps/arcade/arcade/state/thumbnail` | The screenshot of a slot |
| GET/POST/DELETE | `/apps/arcade/arcade/sram` | The in-game battery save |
| POST | `/apps/arcade/arcade/cloudsync` | Bring the Cloud Sync manifest in line with the saves folder; `full` hashes every file |
| POST | `/apps/arcade/arcade/recent` | Remember a game as played, and for how long |
| POST | `/apps/arcade/arcade/favorite` | Make a game a favorite, or stop |
| GET/POST | `/apps/arcade/arcade/thumbnails/fetch` | Ask for missing box art, and how it went |
| GET/DELETE | `/apps/arcade/arcade/screenshots` | The screenshots of a game |
| GET | `/apps/arcade/arcade/bios` | A BIOS file, by the name a core asks for |
| GET | `/apps/arcade/arcade/bios/status` | What is held and what is missing, admin only |
| POST/DELETE | `/apps/arcade/arcade/bios` | A BIOS file of the admin's System folder, admin only |

Rate limits are per user and generous enough that no player ever meets
one: every endpoint that writes a save, a screenshot, a BIOS file or a
play record carries one, and so do the two reads that walk a library —
the listing and the folder suggestion.

Save states and battery saves are removed by event listeners along with
the game they belong to, and with the user they belong to; what the trash
and the weekly sweep do with the rest is in
[Troubleshooting](settings.md#troubleshooting). What versions before
0.48.8 kept in the app data is not read any more; it is only counted, and
removed when asked to or when its game or user goes.

### Capabilities

A client that wants to know whether an instance has Arcade, and what it
will do, asks the server rather than the app:

```
GET /ocs/v2.php/cloud/capabilities
```

The answer carries an `arcade` key when the app is enabled, and nothing
at all when it is not — the capability is registered in
`Application::register()`, which the server only runs for enabled apps,
so there is no state to clean up on disable:

| Key | What |
| --- | --- |
| `version` | The installed version, as the app manager reports it |
| `systems` | Every system played: `id`, `name`, `extensions`, `core`, and `bios` — whether the system wants one, not whether the instance holds it |
| `features` | `saveStates`, `battery`, `screenshots`, `rewind`, `runAhead`, `gamepad`, `tags`, `activity`, as booleans |
| `limits` | `maxGames` and `maxDepth`, as the administrator has them |

It is a plain `ICapability`, so only a session gets it: every endpoint
above needs one, and a caller without a session has nothing to do with
the answer. It is also built from class constants and the two instance
bounds, which the server has already loaded, so it stays cheap enough
to be embedded in the initial state of every page.

## What the app stores

Outside of the files of a user, the app writes:

| Where | What |
| --- | --- |
| `oc_preferences` | Personal settings, how a box art run went, and whether the user's saves were moved to the current layout (and how often that was tried) |
| `oc_appconfig` | Core options, thumbnail types, the folder defaults of the instance, and a counter that makes every cached library rescan |
| `oc_arcade_plays` | When and how long each game was played, per user and file id |
| `oc_arcade_games` | The games that have save states: the path, checksum and name each was last saved under, and the core the player ran it on |
| `oc_jobs` | Queued work while it waits — a box art lookup, reading the games of a rescanned library, scanning every library, reading ROMs again after an upgrade — and the weekly cleanup sweep |
| `oc_mimetypes`, `oc_filecache` | The ROM mimetypes, and the files given them |
| `oc_files_metadata` | The system, title, region, MD5 and CRC32 of each ROM, by file id |
| `appdata_*/arcade/` | Save states and battery saves of versions before 0.48.8, only ever removed now; the BIOS store of the instance |

Favorites are not in that list: they are the favorites of the Files app,
kept in its own tables under the file id. `occ arcade:uninstall` leaves
them alone, as it leaves any other file of a user alone.

Nextcloud removes the code of an app and nothing else, so `occ app:remove`
would leave all of that behind. Run
**[`occ arcade:uninstall`](settings.md#occ-commands) first**: it puts the
ROMs back to `application/octet-stream`, drops the settings of every user
and of the instance, removes the save states kept by the app, and cancels
queued work. Games, saves, screenshots and thumbnails in the folders of a
user are their own files, and are left alone.

Disabling the app does not do any of that. Nextcloud runs uninstall repair
steps on disable, and it disables apps by itself when a server upgrade leaves
them behind — a library wiped by an upgrade would be a poor welcome back — so
the step that runs then only drops the queued lookups and the caches.

## Releasing

Move the `[Unreleased]` section of `CHANGELOG.md` under the new version,
set that version in `appinfo/info.xml` and `package.json`, commit, and push
a tag of it with a `v` in front:

```sh
git tag v0.48.32
git push origin v0.48.32
```

`.github/workflows/release.yml` then checks the tag against `info.xml`,
packs the tagged tree into `arcade-<version>.tar.gz` (leaving out what
`.gitattributes` marks `export-ignore`: sources, tests, tooling), and
publishes it as a GitHub release with the version's changelog section as
the notes. A tag with `alpha`, `beta` or `rc` in it is marked a pre-release.
