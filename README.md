# Saves

The saves and worlds of game servers that keep one: see them, switch, copy, upload, download and wipe them, without knowing folders.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The saves of a server](art/page.webp)

## What you get

- **A page for each server** with every save as a card: size, number of files, when it was last played, version where the file says it, and which one is in use.
- **Switch** to another save, make a **new** one, **copy**, **rename**, **download** as one archive, **upload** a save file, `.zip` or `.tar.gz`.
- **Wipe in degrees**, with the list of exactly what will be moved before you press. **Delete** saves that are not in use.
- **A way back.** What is deleted, wiped, switched or replaced by a new save waits on the page and comes back with one press.
- **Wipes by plan**: weekly, every two weeks or monthly (for example the first Thursday), with warnings in the game where the game can be told something.
- Nothing is moved under a running server. You are asked first; then it saves, stops, does the work and starts again. It is never forced to stop.
- Long work runs in the queue with progress on the page and can be stopped until something is moved. When it fails, files are put back.

## Every feature in pictures

### Copy, rename, download

Each save is a card with its buttons. A copy gets a name of its own and never replaces another save.

![Copying a save under a new name](art/copy.webp)

Long work shows how far it is. It can be cancelled until something is moved; the server starts again by itself.

![A copy at work, with a bar and a button to cancel](art/progress.webp)

### Bring a save of your own

Upload a save file, a `.zip` or a `.tar.gz`. It is checked before it is unpacked, and nothing is overwritten.

![Uploading a save](art/new.webp)

### Wipe, and see before what goes

You see each file that will be moved away and what stays. Nothing is deleted: it goes into a safety copy.

![What a wipe takes and what stays](art/wipe.webp)

### Delete with a way back

![Deleting a save, which can come back](art/delete.webp)

What was removed waits on the page, by name and date. One press brings it back.

![The safety copies of a server](art/kept.webp)

### Wipe by plan

Every week, every two weeks or every month, for example the first Thursday at seven in the evening.

![Planning a wipe](art/plan.webp)

### Say which game it is

The game is recognised from the start command. When it is not, choose it, or describe a game of your own.

![Choosing the game](art/game.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The page in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The page on a phone">

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese.

## Games

Each game is one small file in `games/`, with the pages its facts were read from.

| Game | Wipe | Notes |
|---|---|---|
| Palworld | whole save, players | save folder taken from hosting guides |
| Valheim | whole world | characters live on the players' computers |
| Terraria, tModLoader | whole world | worlds in `saves/Worlds` |
| 7 Days to Die | whole save | a save is `world/name` |
| Satisfactory | whole save | the save that loads is chosen in the game |
| Factorio | whole save | |
| Enshrouded | whole save | one fixed place, others wait in `saves-shelf` |
| V Rising | whole save | |
| Conan Exiles | whole save | the database name is not confirmed by the maker |
| Don't Starve Together | all, surface, caves | |
| DayZ | whole save | `storage_1` of each mission |
| Unturned | none | which folders hold the map is not documented |
| Mindustry | whole save | |

Minecraft stays with Worlds. Rust, ARK and Project Zomboid have their own tools; the page links to them when they are installed.
Arma Reforger is left out: where it keeps its saves could not be confirmed. For any game not listed, the owner of the server can describe it:
one folder per save, one file per save, or one fixed place.

**Not tried with a real game server.** Everything was run against a pretended one on a real panel and node, with made-up files in the documented
places. Look at your list of saves before the first wipe: if your save is not in it, do not wipe, and describe the game yourself.

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/saves/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/saves

The panel's queue worker and its scheduler (cron) have to run.

## Settings

Admin, Extensions, Saves.

| Setting | At first | What it does |
|---|---|---|
| Largest archive | 2048 MB | For uploads. The upload limit of the node counts as well |
| Largest content of an archive | 10240 MB | What may come out of an archive |
| Keep safety copies for | 14 days | 0: until somebody deletes them |

## Rights

The owner of a server and administrators may do everything. For subusers there are six rights. Each needs the panel's own rights for the same thing as well.

| Right | Allows | Needs as well |
|---|---|---|
| `ext.saves.view` | see saves and what a wipe would take | read files |
| `ext.saves.switch` | choose the save in use | read and update files; where a startup variable picks the save, also change startup variables |
| `ext.saves.change` | copy, rename, upload, bring back | read, create and update files; a new save also needs `switch` |
| `ext.saves.delete` | delete, wipe, delete safety copies for good | read and delete files |
| `ext.saves.download` | download a save | read files and their contents, archive files |
| `ext.saves.plan` | plan wipes | `delete`, start and stop the server; warnings also need the console |

Choosing or describing the game is for the owner and administrators only. Everything is written into the server's activity log.

## With Plans

[Plans](https://github.com/bloxent/plans) decides per game and egg where the page is open, how many saves a server may hold, how large an
upload may be, whether saves can be downloaded here and how many wipes can be planned. These are limits of this page, not of the files. Plans knows the
games of the table above except Mindustry; with Plans installed, Mindustry and games you describe yourself follow what Plans says for unknown games.

## Good to know

- What has to come back lies in the folder `.saves` of the server. The file manager does not show or open it. That is order, not a lock: SFTP reaches it.
  It takes space of the server and is part of its backups; add `/.saves/` to `.pteroignore` if you do not want that.
- Archives are checked before the node unpacks them: paths that lead outside, links, programs and archives over the limits are refused.
- A planned wipe the panel missed by more than an hour is left out, not done late. The page is locked from five minutes before the hour;
  earlier warnings are said without locking anything. A server that somebody stopped before the hour stays stopped.
- A folder with more than 50,000 entries is not listed, and an archive with more than 30,000 in one folder is refused.
- While the node cannot be reached, work waits for it (half an hour), and taking back is tried until it answers.
- A new owner of a server is not shown what the one before deleted, and cannot bring it back.
- The owner and administrators have the page on every server, so that they can describe a game of their own; others do not on web servers,
  bots and Java servers.

## What leaves your panel

Nothing.

## Remove it

    php artisan saves:forget
    blx remove saves

The first command removes the safety copies, the plans and the history; your saves stay. It asks before it does. Without it they all stay.

The four tables `savex_own`, `savex_jobs`, `savex_kept` and `savex_plans` stay in the panel's database after `blx remove`, empty if you ran the first
command, and are used again after a new install. `DROP TABLE savex_plans, savex_kept, savex_jobs, savex_own;` and
`DELETE FROM migrations WHERE migration LIKE '%savex%';` remove them.

## Build it yourself

    blx dev

`tests/run.sh <panel>` runs everything on a test panel: `units.php`, then on a pretended server `run.php`, `ask.php` and `audit.php`;
`node tests/visible.mjs` checks who has the page.

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
