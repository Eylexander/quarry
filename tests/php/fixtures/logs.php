<?php

declare(strict_types=1);

// The first block holds lines captured from real servers. The second holds the documented
// formats of software we could not capture yet.
return [
    'paper 1.21' => ["[23:42:00] [ServerMain/INFO]: [bootstrap] Loading Paper 1.21-130-master@b1b5d4c (2024-08-10T10:02:42Z) for Minecraft 1.21\n[23:42:05] [Server thread/INFO]: Starting minecraft server version 1.21", 'paper', '1.21'],
    'paper 26.3' => ['[05:00:41] [ServerMain/INFO]: [bootstrap] Loading Paper 26.3-277-ver/26.3@1f0289c (2026-12-12T21:58:22Z) for Minecraft 26.3', 'paper', '26.3'],
    'fabric 1.20.1' => ['[05:00:28] [main/INFO]: Loading Minecraft 1.20.1 with Fabric Loader 0.18.6', 'fabric', '1.20.1'],
    'velocity' => ['[05:00:35] [main/INFO] [com.velocitypowered.proxy.VelocityServer]: Booting up Velocity 4.3.2-SNAPSHOT (git-729046f5-b59)...', 'velocity', null],

    'quilt' => ['[12:00:00] [main/INFO]: Loading Minecraft 1.20.2 with Quilt Loader 0.21.0', 'quilt', '1.20.2'],
    'purpur' => ['[12:00:00] [ServerMain/INFO]: [bootstrap] Loading Purpur 1.21.4-2416-HEAD@8f1d2a5 (2025-03-01T00:00:00Z) for Minecraft 1.21.4', 'purpur', '1.21.4'],
    'older paper' => ["[12:00:00] [Server thread/INFO]: Starting minecraft server version 1.18.2\n[12:00:01] [Server thread/INFO]: This server is running Paper version git-Paper-388 (MC: 1.18.2) (Implementing API version 1.18.2-R0.1-SNAPSHOT)", 'paper', '1.18.2'],
    'spigot' => ["[12:00:00] [Server thread/INFO]: Starting minecraft server version 1.20.4\n[12:00:01] [Server thread/INFO]: This server is running CraftBukkit version 4056-Spigot-c198da2-e79a010 (MC: 1.20.4) (Implementing API version 1.20.4-R0.1-SNAPSHOT)", 'spigot', '1.20.4'],
    'forge' => ['[12:00:00] [main/INFO] [cp.mo.mo.Launcher/MODLAUNCHER]: ModLauncher running: args [--launchTarget, forgeserver, --fml.forgeVersion, 47.2.0, --fml.mcVersion, 1.20.1, --fml.forgeGroup, net.minecraftforge]', 'forge', '1.20.1'],
    'neoforge' => ['[12:00:00] [main/INFO] [cp.mo.mo.Launcher/MODLAUNCHER]: ModLauncher running: args [--launchTarget, neoforgeserver, --fml.neoForgeVersion, 21.1.77, --fml.fmlVersion, 4.0.31, --fml.mcVersion, 1.21.1]', 'neoforge', '1.21.1'],
    'bungeecord' => ['[12:00:00 INFO]: Enabled BungeeCord version git:BungeeCord-Bootstrap:1.21-R0.1-SNAPSHOT:abcdef:1800', 'bungeecord', null],
    'vanilla' => ['[12:00:00] [Server thread/INFO]: Starting minecraft server version 1.21.4', 'vanilla', '1.21.4'],
    'nothing useful' => ['[12:00:00] [main/INFO]: Hello', null, null],
    'empty' => ['', null, null],
];
