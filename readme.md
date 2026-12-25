# MusiCat

MusiCat is a server application for content creators, YouTubers, video producers and small production teams to manage stock music and stock sound effects. It scans a music folder, stores metadata, tags and licenses in a database and provides a web interface for searching, previewing, tagging and downloading tracks.

![Logo](banner.png)



## Features



- Manage music tracks together with their license information

- Read metadata from audio files (via the getID3 library)

- Import used tracks from an editing project via EDL

- [additional feature, e.g. export of a music list / credits]

![Logo](view.png)





## Strengths



- **Overview:** Keep licenses and productions in one place instead of scattered spreadsheets.

- **Less manual work:** Import tracks from your edit instead of typing them in by hand.

- **Proof of licensing:** Show which license applied to which track if questions come up.

- [additional strength, e.g. self-hostable, open source]



## Who is it for?



MusiCat is built for content creators, YouTubers, video producers and small production teams who regularly use licensed music and want to document license terms properly.





If you use another editing program (e.g. Premiere Pro, Final Cut Pro or Avid), I can extend the import. I just need **templates**: sample EDL files exported from that program. If you'd like to help, please [open an issue](../../issues) or send me a sample file. Make sure it contains no confidential content.



## License

MusiCat is licensed under the GNU General Public License v3.0.

See the [LICENSE](LICENSE) file for the full text.



## Third-party software

This project includes [getID3()]([https://github.com/JamesHeinrich/getID3](https://github.com/JamesHeinrich/getID3))

by James Heinrich, which is available under multiple licenses (GPL, LGPL,

MPL). It is used here under the terms of the GNU General Public License v3.

The original license files are included in the `getid3/` directory and the

`licenses/` folder.



## AI disclosure

Parts of MusiCat were developed with the assistance of Perplexity (AI).

The code has been reviewed and tested by the maintainer.



## EDL import note



> **Note:** Currently, only EDL import from **DaVinci Resolve** is supported.





## Contents

1. [Environment setup](#1-environment-setup)
2. [Scanning files](#2-scanning-files)
3. [Grouping tracks with group.php](#3-grouping-tracks-with-groupphp)
4. [Roles and permissions](#4-roles-and-permissions)
5. [How it all fits together](#5-how-it-all-fits-together)

## 1. Environment setup

### Requirements

* PHP 8.0 or newer with the `pdo\_mysql` and `mbstring` extensions
* MySQL or MariaDB
* A web server (Apache, nginx or the PHP built-in server for testing)
* PHP CLI for the console tools (`scan.php`, `group.php`)
* Your music folder, readable by the PHP user
* PHP extension `gd` (needed for cover thumbnails; without it, thumbnails are disabled)

### Installation

1. Copy the project to your web server. The bundled getID3 library is located in `lib/getid3`.
2. Create a dedicated database user with rights on the MusiCat database only (do not use `root`):

```sql

CREATE USER 'musicat'@'%' IDENTIFIED BY '<password>';

CREATE DATABASE musikverwaltung CHARACTER SET utf8mb4 COLLATE utf8mb4\_unicode\_ci;

GRANT ALL PRIVILEGES ON musikverwaltung.* TO 'musicat'@'%';

```

1. Load the schema:

```bash

mysql -u musicat -p musikverwaltung < database.sql

```

1. Adjust the central parameters in `config.php`. The database values can also be set as environment variables:

| Parameter | Description |

|---|---|

| `DB\_HOST` | Database host |

| `DB\_NAME` | Database name |

| `DB\_USER` | Database user |

| `DB\_PASS` | Database password |

| `MUSIC\_ROOT` | Folder that contains your music and sound effects |

| `ADMIN\_PASSWORD` | Password of the administrator defined in `db.php` |

1. Open `index.php` in the browser. If the database is not reachable or the schema is missing, you are redirected to `setup.php`. It shows the current status and a step-by-step guide. It does not change anything.

## 2. Scanning files

### Create licenses first

Every new track receives the license you pass to the scanner. Create the licenses in the license management **before** the first scan, and note the ID of the license that applies to the folder you are scanning. A license ID that does not exist aborts the scan. Existing tracks keep their license.

### Web interface or console

The web interface offers “Scan library” (administrators only) for small changes. Large collections must be scanned with the CLI client: it has no web server time limit and runs without a browser session.

```bash

php scan.php [path] --license=ID [options]

```

| Option | Description |

|---|---|

| `path` or `--path=PATH` | Subfolder to scan, relative to `MUSIC\_ROOT` (or absolute inside it). Without it, the whole library is scanned |

| `--license=ID` | License assigned to new tracks (required) |

| `--typ=music\\|sfx\\|unknown` | Type for new tracks (default: `music`) |

| `--typ-existing` | Also sets the type on all tracks in the path |

| `--retag` | Re-reads tags and ID3 fields of known files. Only fills gaps, existing values are kept. Cannot be combined with `--quick` |

| `--quick` | Only new or changed files, no move detection, no “missing” marking (defaults: `--limit=200`, `--max-seconds=120`) |

| `--limit=N` | Analyze at most N files |

| `--max-seconds=S` | Time budget in seconds |

| `--dry-run` | Write nothing, only report |

| `--no-thumbs` | Do not create covers and thumbnails |

| `--help` | Show the options |

Examples:

```bash

# Scan a subfolder of sound effects with license 3, test first

php scan.php "sfx/Impacts" --license=3 --typ=sfx --dry-run

php scan.php "sfx/Impacts" --license=3 --typ=sfx

# Quick run for new or changed files only

php scan.php --license=3 --quick

```

Only one scan can run at a time; a second start is rejected. At the end the scanner prints statistics, for example the number of new tracks and new tags. Missing columns in the `tracks` table are added automatically; existing data is never removed by the schema check.

### Moved and missing files

A normal run (without `--quick`) recognizes files that were moved or renamed by their hash and keeps their ratings, tags and notes. Files that no longer exist are marked as missing instead of being deleted. An empty duplicate left over from an earlier scan is merged into the original entry, but only if it has no tags, rating, intensity, note or favorite.

### How tags are detected

The scanner reads the metadata embedded in each file with getID3 and creates tags and track fields without manual work.

**Style tags** come from the genre field. Multiple values separated by `;` become separate tags. A leading ID3v1 number such as `(17)` and purely numeric values are ignored.

**Mood tags** are searched in this order:

1. The ID3 frame `TMOO`, custom text frames and any field named `mood`, `moods` or `stimmung`. Values are split at `;`, `,`, `/` and `|`.
2. If none is found, the comment field is used as a fallback. It is accepted as a mood list when it starts with a prefix such as `Mood:`, `Moods:` or `Stimmung:`. Without a prefix, the comment is only accepted if it looks like a plain list: no URL, no sentence punctuation (`. ! ?`), no line breaks, at most 12 entries, each at most 40 characters.

Example comment that is detected as moods: `Mood: calm, epic, warm`.

Tag names are case-sensitive. A tag that does not exist yet is created in its category and printed as `New tag (category): name`. The number of new tags appears in the final statistics. Existing tags are only attached to the track.

**Other fields** read from the file:

* Title (fallback: file name), composer (artist or composer), album, album artist, subtitle, publisher, encoded by, year and track number
* BPM and musical key (BPM is only accepted between 1 and 399)
* Duration, sample rate, bit depth and channels

### Covers

Unless `--no-thumbs` is set, the scanner creates one small JPEG thumbnail per track:

1. The cover embedded in the file is used first (front cover preferred).
2. If there is none, the scanner looks for an image in the same folder named `cover`, `folder`, `front`, `albumart` or `album` with the extension `.jpg`, `.jpeg` or `.png`.

The image is scaled down to at most 300 px and compressed until it is no larger than 32 KB. Only JPEG and PNG sources are accepted, and sources above 5 MB are skipped. Thumbnails are named after the file content, so files with identical content share one thumbnail and existing thumbnails are never recreated. Tracks without an image show a placeholder. The final statistics list new, existing, skipped and invalid thumbnails.

**AI flag:** If a comment contains one of the terms in `AI\_COMMENT\_TERMS` (case-insensitive), the track is flagged as AI-generated. The scanner only sets this flag; it never clears it.

With `--retag`, known files are read again. Only empty fields are filled, so manual edits are never overwritten. Texts in Windows-1252 are converted to UTF-8 automatically.

## 3. Grouping tracks with group.php

`group.php` links a main file with its variants (for example a loop, a stinger or a stem) via `parentId`. Variants are then shown under the main track.

```bash

php group.php groups.csv [--dry-run] [--force]

```

### Input format

A CSV file with the separator `;`. The first row is a header and is skipped. Each following row contains two columns, both as paths relative to `MUSIC\_ROOT`:

```csv

main;child

Music/Theme/Theme\_Full.mp3;Music/Theme/Theme\_Loop\_120bpm.mp3

Music/Theme/Theme\_Full.mp3;Music/Theme/Theme\_Short.mp3

```

The file may be UTF-8 or Windows-1252. Tracks are found by their path hash or relative path, so run `scan.php` first.

### Options

* `--dry-run` shows what would change and discards all changes.
* `--force` overwrites a child that already has a different parent. Without it, such rows are reported as conflicts.

### Implicit functions

* Cycles are detected and skipped. A track cannot become a child of its own descendant.
* A row where main and child are identical is skipped.
* A child that already has the requested parent is counted as already correct.
* A file name containing `loop` sets `is\_loopable` for that track.
* A file name containing a number followed by `bpm` (for example `120 bpm`) sets the BPM, if the value lies between `GROUP\_BPM\_MIN` and `GROUP\_BPM\_MAX` (20–400).
* The whole run is one transaction. A summary lists assigned, overwritten, missing, conflicting and invalid rows.

> The input CSV can be generated by an AI from a list of file names.

## 4. Roles and permissions

MusiCat has three roles. Each role includes all permissions of the roles below it.

| Role | Level | Description |

|---|---|---|

| User | 1 | Browse, listen, download and rate |

| Editor | 2 | Everything a user can do, plus editing, tagging, grouping and license assignment |

| Administrator | 3 | Everything an editor can do, plus scanning, cleanup, user and license management |

### Permissions per role

| Permission | Lowest role | What it allows |

|---|---|---|

| `view` | User | Open the track list and track pages |

| `stream` | User | Play previews |

| `download` | User | Download tracks (a license can block downloads) |

| `rate` | User | Rate tracks |

| `edit` | Editor | Edit track data and bulk-edit selections |

| `tag` | Editor | Add and remove tags |

| `group` | Editor | Group tracks under a main track and ungroup them |

| `production\_edit` | Editor | Create and edit productions |

| `settings` | Editor | Open the settings page |

| `license\_details` | Editor | See license details |

| `license\_assign` | Editor | Assign licenses to tracks |

| `scan` | Administrator | Start a library scan from the web interface |

| `cleanup` | Administrator | Use the cleanup page |

| `users` | Administrator | Manage users |

| `license\_manage` | Administrator | Create and edit licenses |

| `production\_delete` | Administrator | Delete productio08:00 25.12.2026ns |

| `export\_permission` | Administrator | Export the track list as CSV |

Permissions that are not listed are always denied.

### Accounts

The administrator defined in `config.php` signs in with `ADMIN\_PASSWORD`; this password can only be changed in the configuration. Every user can change their own email address and password on the account page.

## 5. How it all fits together

# MusiCat

MusiCat is a server application for companies to manage stock music and stock sound effects. It scans a music folder, stores metadata, tags and licenses in a database and provides a web interface for searching, previewing, tagging and downloading tracks.

![MusiCat banner](banner.png)

## Features

- Manage music tracks together with their license information
- Read metadata from audio files (via the getID3 library)
- Import used tracks from an editing project via EDL
- [additional feature, e.g. export of a music list / credits]

![Track view](view.png)

## Strengths

- **Overview:** Keep licenses and productions in one place instead of scattered spreadsheets.
- **Less manual work:** Import tracks from your edit instead of typing them in by hand.
- **Proof of licensing:** Show which license applied to which track if questions come up.
- [additional strength, e.g. self-hostable, open source]

## Who is it for?

MusiCat is built for content creators, YouTubers, video producers and small production teams who regularly use licensed music and want to document license terms properly.

## EDL import note

> **Note:** Currently, only EDL import from **DaVinci Resolve** is supported.

If you use another editing program (e.g. Premiere Pro, Final Cut Pro or Avid), I can extend the import. I just need **templates**: sample EDL files exported from that program. If you'd like to help, please [open an issue](../../issues) or send me a sample file. Make sure it contains no confidential content.

## Contents

1. [Environment setup](#1-environment-setup)
2. [Scanning files](#2-scanning-files)
3. [Grouping tracks with group.php](#3-grouping-tracks-with-groupphp)
4. [Roles and permissions](#4-roles-and-permissions)
5. [How it all fits together](#5-how-it-all-fits-together)
6. [License](#license)

## 1. Environment setup

### Requirements

* PHP 8.0 or newer with the `pdo_mysql` and `mbstring` extensions
* MySQL or MariaDB
* A web server (Apache, nginx or the PHP built-in server for testing)
* PHP CLI for the console tools (`scan.php`, `group.php`)
* Your music folder, readable by the PHP user
* PHP extension `gd` (needed for cover thumbnails; without it, thumbnails are disabled)

### Installation

1. Copy the project to your web server. The bundled getID3 library is located in `lib/getid3`.
2. Create a dedicated database user with rights on the MusiCat database only (do not use `root`):

   ```sql
   CREATE USER 'musicat'@'%' IDENTIFIED BY '<password>';
   CREATE DATABASE musikverwaltung CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   GRANT ALL PRIVILEGES ON musikverwaltung.* TO 'musicat'@'%';
   ```

3. Load the schema:

   ```bash
   mysql -u musicat -p musikverwaltung < database.sql
   ```

4. Adjust the central parameters in `config.php`. The database values can also be set as environment variables:

   | Parameter | Description |
   |---|---|
   | `DB_HOST` | Database host |
   | `DB_NAME` | Database name |
   | `DB_USER` | Database user |
   | `DB_PASS` | Database password |
   | `MUSIC_ROOT` | Folder that contains your music and sound effects |
   | `ADMIN_PASSWORD` | Password of the administrator defined in `db.php` |

5. Open `index.php` in the brow