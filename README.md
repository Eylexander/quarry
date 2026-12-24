# Quarry

A free Minecraft manager for [Pterodactyl](https://pterodactyl.io) Panel 2. It adds one **Minecraft** page to your servers, where you install and update mods, plugins and modpacks and change the server settings, without going through the file manager.

![The installed mods of a Fabric server](docs/screenshots/installed.png)

## What it does

- **Mods and plugins:** see what is installed, with names, icons and versions. Install from Modrinth together with everything a mod needs, update one or all, turn off, remove, or add a file of your own.
- **Settings of a mod:** the gear next to a mod or plugin opens its settings in the panel's file editor.
- **Modpacks:** install, update, switch and remove Modrinth modpacks on Fabric and Quilt. You see every change before it happens. Mods that are not part of the new modpack are turned off, not deleted, unless you choose to keep them. Removing a modpack leaves your worlds, your own mods and the settings you changed.
- **Server settings:** `server.properties` as a form with explanations, plus the whitelist, operators and bans.
- **CurseForge (optional, experimental):** with an API key, you can also find, install and update mods and plugins from CurseForge.

| Searching for mods | What a modpack changes | Server settings |
|---|---|---|
| ![Search results for Fabric mods](docs/screenshots/browse.png) | ![The list of changes before a modpack is installed](docs/screenshots/modpack.png) | ![The form for the server settings](docs/screenshots/settings.png) |

It works with **Fabric, Quilt, Paper, Purpur and Spigot**, in **English and French**.

It does not switch the Minecraft version or loader, and does not support Forge, NeoForge, proxies such as Velocity, or modpacks from CurseForge.

## Install

You need Pterodactyl Panel 2.0.0 or newer. Wings needs no changes.

1. Download `quarry-x.y.z.pteroext` from the [releases](../../releases).
2. In the panel's admin area, open **Extensions** and choose **Install**. Pick the file and tick **Enable after install**.

Or on the command line, in the folder of the panel:

```sh
php artisan p:extension:install quarry-1.0.2.pteroext
php artisan p:extension:enable quarry
```

If the panel runs in Docker, keep `/app/extensions` on a volume. Otherwise the extension is gone when the container is replaced.

Installing mods happens in the panel's queue worker, so you can close the page while it works.

To remove Quarry, open **Extensions** in the admin area. Your servers keep their mods and settings. The database tables that start with `quarry_` stay too, so nothing is lost if you install it again.

### CurseForge

**This part is experimental.** It was built from CurseForge's documentation and has not been tried with a real API key yet. If you use it, please [report](../../issues) what works and what does not.

1. Get an API key at [console.curseforge.com](https://console.curseforge.com).
2. Enter it in Quarry's settings under **Extensions** in the admin area. Administrators also find a link to it on the Minecraft page.

Some authors do not let other programs download their mods. Quarry shows a link to the download page for those, and you add the file yourself.

### Backups

A modpack changes many files, so Quarry makes a backup first. If you may not create backups, or the server's backup limit is reached, it asks whether to go on without one.

## Permissions

The owner of a server can do everything. For other users, choose:

| Permission | Allows |
|---|---|
| `ext.quarry.view` | Seeing the installed mods and plugins. |
| `ext.quarry.content` | Installing, updating, turning off and removing mods, plugins and modpacks. |
| `ext.quarry.settings` | Seeing and changing the Minecraft settings, including passwords in them, the whitelist, operators and bans. |

**Give `content` only to people you would let upload files.** Mods and plugins are programs, so whoever installs them can run any code on that server. **`settings` is powerful too:** it lets a user make themselves an operator.

A few buttons also need one of the panel's own permissions: `file.read` to open a mod's settings, `file.create` to add a file, and `control.stop` or `control.restart` to stop or restart the server.

## What Quarry sends to others

Quarry has no telemetry. It contacts these services, and none of them get details of your panel, servers or users beyond what is listed:

| Service | When | What it gets |
|---|---|---|
| Modrinth | Listing, searching, installing and updating | Checksums of your mod and plugin files, searches, project ids, and the Minecraft version and loader. |
| CurseForge | The same, only with an API key | Your API key, fingerprints of files that Modrinth does not know, searches, project ids, and the Minecraft version and loader. |
| Mojang | Adding a player to a list while the server is stopped | The name of that player. |
| GitHub and GitLab | Installing a modpack with files hosted there | The download request. |

Requests come from the panel, and downloads from the node or the panel. Icons are loaded by the browser from Modrinth or CurseForge, which therefore see the address of whoever looks at the page.

## Translate

Quarry uses the language of your browser, or the one set for you in the panel if that is not English.

The texts are in [resources/lang/en](resources/lang/en). To add a language, copy that folder to one named after it, such as `de`, and translate the texts. Leave words that start with a colon, such as `:title`, as they are. The PHP tests check that nothing is missing.

The descriptions of the permissions and of the API key are only in English for now.

## Develop

You need Docker, Git and Node.js 22.12 or newer. On Windows, run these in Git Bash.

```sh
sh dev/setup.sh     # fetches the panel, whose SDK is needed to build
npm run build
npm run typecheck
npm test
sh dev/pack.sh      # checks the extension and packs it into build/
```

To try it in a panel on http://localhost:8088:

```sh
docker compose -f dev/compose.yml up -d
docker compose -f dev/compose.yml exec panel php artisan migrate --seed --force
docker compose -f dev/compose.yml exec panel php artisan p:user:make
docker compose -f dev/compose.yml exec panel php artisan p:extension:enable quarry
```

Or fill it with an administrator (`dev`, password `quarry-dev-only`), a node and two servers, instead of making a user yourself:

```sh
docker compose -f dev/compose.yml exec -T panel php < dev/seed.php
```

To manage real game servers there, also start the node with `--profile wings` and connect it in the admin area.

To run the PHP tests:

```sh
docker compose -f dev/compose.yml exec tests composer install    # the first time
docker compose -f dev/compose.yml exec tests sh ../quarry/dev/test.sh
```

To release, set the version in `extension.json` and `package.json`, describe it in [CHANGELOG.md](CHANGELOG.md), commit, and push a tag such as `v1.0.2`. GitHub Actions tests it, packs it and attaches it to a release.

How Quarry works inside, and why, is in [docs/design.md](docs/design.md).

## Contribute

Bug reports, ideas, translations and pull requests are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security problems [privately](SECURITY.md).

## License

[MIT](LICENSE). Quarry is not affiliated with Pterodactyl, Mojang, Modrinth or CurseForge.
