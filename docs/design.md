# Quarry: a Prism-style Minecraft manager for Pterodactyl v2

This is the plan Quarry was built from. The parts headed "As built" say where the result differs from it.

The extension id is `quarry` and the Tailwind prefix is `qy`.

## Context

Running a Minecraft server on Pterodactyl still means uploading jars and editing text files by hand. Existing tools that fix this are mostly paid, and the free one found needs Blueprint. The goal is a free, open-source extension that brings Prism Launcher's mod handling to the server page, so a normal user never needs the file manager for everyday setup.

**Goals**
- First release: mod/plugin manager, server settings forms, modpack install
- Built and tested first for Paper/Purpur/Spigot and Fabric/Quilt
- Public release, free

**Choices**
- Target Panel `^2.0.0` stable (released 2026-12-09), not the beta. Older panels must be updated before installing.
- Official Extension SDK, no Blueprint and no panel patches
- MIT license, as a fresh implementation. Prism is GPL, so we copy its ideas and none of its code.
- Modrinth first; CurseForge optional through an admin API key, mods only

**Not in the first release:** switching Minecraft version or loader, Forge/NeoForge, proxies, Hangar/SpigotMC, CurseForge modpacks, forms for individual mods' settings (a button opens their files in the panel's editor instead).

## What the user sees

Two tabs, shown only on supported Minecraft servers:

One menu entry, "Minecraft", with everything on one page:

```
[ Installed ] [ Browse ] [ Modpacks* ] | [ General ] [ World ] [ Players ] [ Advanced ]

Installed                                              Fabric 1.21.4
 [Search...]                      [Add file] [Check updates] [Update all]
 on   Lithium        0.14.3 -> 0.15.0      [Update] [...]
 on   Fabric API     0.119.2   dependency           [...]
 off  Some Mod       1.2       not recognised       [...]
 ! Changes apply after a restart                    [Restart]
                                       * Fabric/Quilt only

General
 Difficulty [Normal v]   PvP [on]   Max players [20]   MOTD [........]
 Port 25565 (managed by the panel, read-only)
```

- Install shows the required dependencies first and asks once.
- Disable renames `x.jar` to `x.jar.disabled`, as Prism does.
- Removing something that others depend on warns and names them.
- Unknown `server.properties` keys appear under Advanced and are never dropped.

## Architecture

```
React screens (SDK) -> extension PHP API -> queued jobs -> core file actions -> Wings
                              |
                              +-> Modrinth / CurseForge (cached, server-side)
```

The PHP backend does the work. A browser-only version would lose half-finished installs when the tab closes and could not keep a CurseForge key secret.

### Constraints found in the source (v2.0.0 panel, Wings 1.13.6)

| Fact | Consequence |
|---|---|
| Wings gives no file hashes | Read each jar once, store its hash, and re-hash only when size or modified time changes |
| Eggs default the version variable to `latest`; variable names differ | Detect the version from the start of `logs/latest.log`, then the egg variable if it is a real version, then ask the user |
| Wings can download a URL itself, max 3 at once; operators can disable it | Download one file at a time; if disabled, the panel downloads and writes the file |
| Rename fails if the target exists, but reports success if the source is missing | Re-list the folder after every change to confirm it |
| Core actions do not check permissions | Every route checks its own permission |
| Default queue retry is 90 s and Wings calls time out at 15 s | Long work is a chain of short jobs, each safe to repeat; downloads pass an explicit timeout below 60 s |
| Quilt's egg has no `eula` feature | Tab visibility uses the SDK's `runtime` predicate and our status endpoint, not manifest egg rules |
| `@pterodactyl/sdk` is not on npm | Build it from a pinned panel checkout, locally and in CI |

### Core pieces to reuse, not rebuild
- `Pterodactyl\Contracts\Files\*`: `ListsDirectories`, `ReadsFileContents`, `WritesFileContents`, `PullsFiles`, `RenamesFiles`, `DeletesFiles`, `CreatesDirectories`. These also write the activity log.
- `Contracts\Backups\InitiatesBackups`, `Contracts\Servers\{ReadsServerState,SendsServerCommands}`
- `ExtensionJobProgress` with the SDK's `useExtensionJobProgress` for progress bars
- SDK UI kit, `useSendServerPower`, `useNavigationBlocker`, `invalidateServerData`
- The panel's own signed upload endpoint for "Add file"

### Repository layout

```
extension.json   composer.json   package.json   vite.config.mjs
src/QuarryProvider.php
src/Platform/     PlatformDetector, Platform (loader, mc version, folder, search loaders)
src/Sources/      ContentSource (interface), ModrinthSource, CurseForgeSource
src/Content/      Inventory, DependencyResolver, Installer, UpdateChecker
src/Modpacks/     MrpackReader, PackPlanner, PackInstaller
src/Settings/     PropertiesFile, PropertySchema, PlayerLists
src/Jobs/  src/Http/  src/Models/
routes/server.php   routes/admin.php   database/migrations/
src/client/screens/{Content,Settings}   src/client/components/
tests/   docs/   .github/workflows/
```

### Data
- `quarry_files`: server uuid, path, size, modified, sha1, sha512, source, project id, version id, `is_dependency`, pack id
- `quarry_packs`: server uuid, project id, version id, files it installed with their hashes
- The files on disk are always the truth; these tables are a cache plus history. Rows are removed on the server `delete` event.

### Permissions and admin settings
- `ext.quarry.view`, `ext.quarry.content` (install, update, remove, packs), `ext.quarry.settings`
- Docs must state that `content` is as powerful as file upload, because it lets someone run code on that server.
- Admin settings: CurseForge key (secret). Size limits and an override list for unusual eggs were planned but not built; the limits are fixed in the code.

## Safety rules
1. Never overwrite a jar in place. Download to a temporary name, check the size, swap it in, then remove the old one. On failure the old jar stays.
2. One change at a time per server (cache lock). A second request gets a clear "busy" message.
3. Download only from hosts the source allows, over HTTPS. Clients send project/version ids, never URLs.
4. Reject any filename or pack path that is absolute, contains `..`, or leaves the server folder. Cap entry count and unpacked size when reading packs.
5. When the panel downloads a file itself, verify its SHA-512. When Wings downloads it, verify the exact size.
6. Show mod descriptions as plain text with a link to the project page, never as raw HTML.
7. Send Modrinth a user agent with Quarry's name, version and repository, and no user or server details.

## Phases

Each phase ends with something usable and is reviewed before the next.

### Phase 0: development environment and risk check
The panel needs Linux, so development runs in Docker.
1. Install Docker (on Windows, with WSL2).
2. Check out panel `v2.0.0`, run it with MariaDB, Redis and Wings, and create one Paper and one Fabric server from `pterodactyl/game-eggs`.
3. `git init` the project, save this design to `docs/`, and scaffold with `php artisan p:extension:make quarry`.
4. Throwaway tests that could change the design:
   - memory and time to hash a 50 MB jar through the panel, which sets the size cap
   - a foreground Wings download, and the exact error when downloads are disabled
   - real `latest.log` samples from Paper, Purpur, Spigot, Fabric and Quilt, saved as test fixtures
   - how extension PHP tests run inside the panel checkout

### Phase 1: read-only list
Platform detection, tab visibility, jar scan and hashing job, Modrinth lookup in bulk (`POST /version_files`), Installed list with icons and versions. Unrecognised jars are listed by filename.

### Phase 2: mod and plugin manager
- Browse with filters fixed to the server's version and loader. Quilt also accepts Fabric; Paper also accepts Spigot/Bukkit; Purpur accepts all of them. Client-only projects are hidden.
- Install with recursive required dependencies, cycle protection and conflict warnings
- Update one or all (`POST /version_files/update`), enable/disable, remove, add file, restart banner

**As built (2026-12-22)**
- Progress and the "one change at a time" rule share one row per server, `quarry_changes`. It holds the steps, so a stopped worker or an unreachable node is picked up where it left off. `ExtensionJobProgress` is not used.
- Instead of an `is_dependency` flag, each file stores the published version it is. "Needed by" is worked out from that, so it is also right for files that were installed by hand.
- Downloads run in the background on the node and are followed by file size. The old jar is moved aside as `x.jar.quarry-old` until the new one is in place.
- Wings answers 500, not 404, for a missing file or folder.

### Phase 3: server settings
- `server.properties` parser that keeps comments, order and unknown keys, and changes only the edited lines
- Typed form with explanations. Keys the egg rewrites at boot (port, IP) are read-only.
- Detect edits made elsewhere since the form was opened, and ask instead of overwriting
- Whitelist, operators and bans: console commands when the server is running, JSON files when it is stopped. Player UUIDs come from Mojang, or are computed for offline-mode servers.

**As built (2026-12-22)**
- Quarry keeps the comments in `server.properties`, but the game writes the file anew each time it starts and drops them.
- The game does not answer commands, so Quarry looks for the effect in the files for up to 4 seconds.
- `whitelist on` and `whitelist off` make a running game write the whole file with the values it started with. Quarry sends the command first and then writes the file, so other saved changes are not lost.
- Paper and Purpur ignore the difficulty in the file for worlds that exist. On a running server Quarry also sets it by command in the overworld, Nether and End, which works at once. On a stopped one it only counts for new worlds, and the form says so. Worlds added by plugins are left alone.
- Behind a proxy that checks accounts, the server itself is in offline mode but players have their real ids, so those are looked up.

### Phase 4: Modrinth modpacks (Fabric/Quilt)
- Read `modrinth.index.json`, skip files marked unsupported on servers, let the user choose optional ones, apply `overrides` then `server-overrides`
- **Do not trust the pack's `env` alone.** Prominence II marks all 408 listed mods as required on servers, while Modrinth marks 91 of those versions as client-only. Look every file up by hash and leave those out by default, with the list shown.
- Preview what will be added, replaced and removed before anything changes
- **Version mismatch:** a pack needs an exact Minecraft version, and version switching is out of scope. Installation is blocked with the exact values to set on the Startup page. An older loader gives a warning.
- Requires the server to be stopped. Takes a panel backup first and waits for it to finish. If the server has no backup slots, the user must explicitly confirm; existing backups are never rotated out.
- Pack updates remove files the old version installed and keep any config the user edited
- If a step fails, stop, report what was done, and offer retry

**As built (2026-12-22)**
- Everything is downloaded and unpacked in `.quarry-pack` first. Only then are the old files moved to `.quarry-old` and the new ones moved in. If that fails, the old files are moved back, and a retry reuses the downloads and the backup.
- Many packs are zipped without file permissions, and Wings then unpacks files that the server cannot open. Quarry sets them to 644.
- Wings also unpacks links, so packs with links in them are refused, as are paths outside the server and more than 4 GB of unpacked files.
- An update keeps files that changed since the last version. Mods rewrite their own settings, so that includes files the user never touched; they are listed. Another pack brings its own settings and overwrites those in folders, also listed. `server.properties` and other files next to it are always kept.
- Mods that are not part of the pack can break it, so installing or switching a pack turns them off unless they are ticked to stay. What a kept mod needs stays too. They are renamed to `.disabled`, not deleted. An update of the same pack leaves mods alone that were turned on again.
- A pack can be removed. That is the same work as installing one with nothing in it: a backup, the pack's files moved aside, and back if it fails. Files that changed, files next to `server.properties` and mods that other mods need stay. Mods of the pack that were updated since go too. Mods that were turned off for the pack stay off.
- Files of a world are never removed, also in an update or a switch. Parts nobody visited look untouched, but the world is broken without them.
- A world in the pack is not mixed with one that exists. Mod settings inside the world folder, such as `carpet.conf`, are written.
- Each installation remembers the backup made for it and the pack before it, so restoring that backup also brings back which pack is installed. After an older backup, no pack is listed.
- Quarry cannot tell whether a pack works. Simply Optimized 1.20.1-1.0.0 crashes with its own settings, because two of its mods clash.

### Phase 5: CurseForge and 1.0 release
- CurseForge search, install and updates when a key is set. Mods whose authors block third-party downloads show a link to download them manually.
- English strings in language files so others can translate; README, install guide, permission notes, screenshots
- GitHub Actions: tests, build, `p:extension:doctor`, `p:extension:pack`, attach the `.pteroext` to releases

**As built (2026-12-22)**
- CurseForge ids start with `cf-`, so everything else handles both sites the same way. Installed files are looked up on Modrinth first and on CurseForge only if Modrinth does not know them, by CurseForge's own fingerprint.
- The same mod can be on both sites. Quarry matches them by title or file name, so that a dependency from one site counts as installed when the mod came from the other.
- **Not tried with a real key.** Search, install and updates are tested against replies made from CurseForge's documentation. Checked for real: the fingerprints of two published files, the download address, and that a wrong key is explained.
- The gear of a mod or plugin opens its settings files in the panel's file manager. It is found by name, so a mod with unusual file names shows no settings.
- English and French. Panel 2.0.0 cannot show an extension's texts in another language than English: it asks for `fr+en` together and refuses that itself. So Quarry has its own endpoint for them. The language is the one chosen in the panel if that is not English, or else the browser's. Jobs are told the language, so that their errors are in it too.
- Permission descriptions and the label of the key are not translatable yet, because the panel reads them once at start.
- Removing the extension keeps its tables and settings; the panel does this for all extensions.

### Later
Version and loader switching (makes modpacks one-click), Forge/NeoForge, Hangar, mod config forms, proxies.

## Verification

**Automated**
- PHP unit tests: properties round trip, platform detection from real log fixtures, dependency resolution (cycles, conflicts), pack path attacks (`../`, absolute paths, oversized archives)
- PHP feature tests with faked Wings and Modrinth: every route refuses a sub-user without the permission and refuses another user's server; failed downloads keep the old jar; repeated jobs do no harm
- Frontend tests with `@pterodactyl/sdk/testing`: loading, empty, error, busy and no-permission states
- `npm run typecheck`, `npm test`, `npm run build`, `p:extension:doctor`

**End to end, on the local panel with Playwright**
1. Fabric: install a mod with dependencies, start the server, confirm in the console that it loaded, disable it, restart, confirm it is gone
2. Paper: install an older plugin version, update it, confirm a single jar remains and the server starts
3. Change difficulty and MOTD, restart, confirm the values hold in the file and in the game
4. Install a small Fabric modpack, start the server, then restore the backup
5. Repeat step 1 with Wings remote downloads disabled
6. Install the packed `.pteroext` on a clean 2.0.0 panel, then disable and remove it and confirm the panel still works
