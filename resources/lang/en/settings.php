<?php

declare(strict_types=1);

// The settings in server.properties. In their names, dots and colons are written as underscores.
return [
    'motd' => [
        'label' => 'Message in the server list',
        'help' => 'Up to two lines. Colours are written with §, such as §a for green.',
    ],
    'max-players' => ['label' => 'Most players at once'],
    'difficulty' => [
        'label' => 'Difficulty',
        'options' => [
            'peaceful' => 'Peaceful',
            'easy' => 'Easy',
            'normal' => 'Normal',
            'hard' => 'Hard',
        ],
    ],
    'gamemode' => [
        'label' => 'Game mode for new players',
        'options' => [
            'survival' => 'Survival',
            'creative' => 'Creative',
            'adventure' => 'Adventure',
            'spectator' => 'Spectator',
        ],
    ],
    'force-gamemode' => [
        'label' => 'Reset the game mode when joining',
        'help' => 'Players get the game mode above each time they join.',
    ],
    'hardcore' => [
        'label' => 'Hardcore',
        'help' => 'Players who die can only watch.',
    ],
    'pvp' => ['label' => 'Players can hurt each other'],
    'allow-flight' => [
        'label' => 'Allow flying in survival',
        'help' => 'For mods that let players fly. When off, players in the air for 5 seconds are kicked.',
    ],
    'view-distance' => [
        'label' => 'View distance',
        'help' => 'In chunks. A lower number makes the server faster.',
    ],
    'simulation-distance' => [
        'label' => 'Simulation distance',
        'help' => 'How many chunks around players keep moving and growing. A lower number makes the server faster.',
    ],
    'pause-when-empty-seconds' => [
        'label' => 'Pause when empty',
        'help' => 'Seconds without players before the world stops. 0 or less never pauses it.',
    ],
    'server-port' => ['label' => 'Port'],
    'server-ip' => [
        'label' => 'Address to listen on',
        'help' => 'Leave this alone unless you know that you need it. A wrong address makes the server unreachable.',
    ],

    'level-name' => [
        'label' => 'World folder',
        'help' => 'Another name starts another world. The old one stays in its folder.',
    ],
    'level-seed' => [
        'label' => 'Seed',
        'help' => 'Only used when a new world is made.',
    ],
    'level-type' => [
        'label' => 'World type',
        'help' => 'Only used when a new world is made.',
        'options' => [
            'minecraft_normal' => 'Normal',
            'minecraft_flat' => 'Flat',
            'minecraft_large_biomes' => 'Large biomes',
            'minecraft_amplified' => 'Amplified',
        ],
    ],
    'generator-settings' => [
        'label' => 'World type options',
        'help' => 'Only used when a new world is made.',
    ],
    'generate-structures' => [
        'label' => 'Generate structures',
        'help' => 'Villages, temples and so on, in areas nobody has visited yet.',
    ],
    'allow-nether' => ['label' => 'Nether'],
    'spawn-monsters' => ['label' => 'Monsters'],
    'spawn-animals' => ['label' => 'Animals'],
    'spawn-npcs' => ['label' => 'Villagers'],
    'spawn-protection' => [
        'label' => 'Protected area around the spawn',
        'help' => 'In blocks. Only operators can build there. 0 turns it off.',
    ],
    'max-world-size' => [
        'label' => 'World border',
        'help' => 'The distance from the centre, in blocks.',
    ],
    'enable-command-block' => ['label' => 'Command blocks'],

    'white-list' => ['label' => 'Only let in players on the whitelist'],
    'enforce-whitelist' => ['label' => 'Kick players who are taken off the whitelist'],
    'online-mode' => [
        'label' => 'Check Minecraft accounts',
        'help' => 'When off, anyone can join under any name, also that of an operator. Only turn it off behind a proxy that does the check.',
    ],
    'enforce-secure-profile' => [
        'label' => 'Require signed chat messages',
        'help' => 'Players need a Minecraft account that can sign messages.',
    ],
    'prevent-proxy-connections' => ['label' => 'Refuse players who use a VPN or proxy'],
    'player-idle-timeout' => [
        'label' => 'Kick idle players',
        'help' => 'After this many minutes. 0 never does.',
    ],
    'op-permission-level' => [
        'label' => 'What operators can do',
        'options' => [
            'level_1' => '1: build in the protected area',
            'level_2' => '2: also cheats and command blocks',
            'level_3' => '3: also kick, ban and make operators',
            'level_4' => '4: everything, also stop the server',
        ],
    ],
    'hide-online-players' => ['label' => 'Hide who is online in the server list'],

    'resource-pack' => [
        'label' => 'Resource pack address',
        'help' => 'A link to a .zip file that players are offered.',
    ],
    'resource-pack-sha1' => ['label' => 'Resource pack SHA-1'],
    'resource-pack-id' => ['label' => 'Resource pack id'],
    'resource-pack-prompt' => ['label' => 'Resource pack message'],
    'require-resource-pack' => ['label' => 'Kick players who refuse the resource pack'],
    'entity-broadcast-range-percentage' => [
        'label' => 'How far away creatures are visible',
        'help' => 'In percent of what is normal.',
    ],
    'max-tick-time' => [
        'label' => 'Stop the server when it hangs',
        'help' => 'After this many milliseconds. -1 never does.',
    ],
    'network-compression-threshold' => [
        'label' => 'Compress messages from',
        'help' => 'In bytes. -1 turns compression off.',
    ],
    'rate-limit' => [
        'label' => 'Most messages per second and player',
        'help' => 'Players who send more are kicked. 0 sets no limit.',
    ],
    'function-permission-level' => [
        'label' => 'What functions can do',
        'help' => 'The operator level of data packs.',
    ],
    'broadcast-console-to-ops' => ['label' => 'Show console commands to operators'],
    'broadcast-rcon-to-ops' => ['label' => 'Show remote console commands to operators'],
    'enable-status' => ['label' => 'Show up in the server list'],
    'enable-query' => [
        'label' => 'Answer status queries',
        'help' => 'For websites and tools that show who is online.',
    ],
    'enable-rcon' => [
        'label' => 'Remote console (RCON)',
        'help' => 'Lets programs that know the password run any command. The password is sent unencrypted.',
    ],
    'rcon_password' => ['label' => 'RCON password'],
    'rcon_port' => ['label' => 'RCON port'],
    'query_port' => ['label' => 'Query port'],
    'accepts-transfers' => ['label' => 'Accept players sent by other servers'],
    'log-ips' => ['label' => 'Write players\' addresses to the log'],
    'max-chained-neighbor-updates' => [
        'label' => 'Longest chain of block updates',
        'help' => 'Stops machines that would crash the server. Below 0 sets no limit.',
    ],
    'enable-jmx-monitoring' => [
        'label' => 'Monitoring over JMX',
        'help' => 'For Java tools that measure how fast the server runs.',
    ],
    'use-native-transport' => ['label' => 'Faster networking on Linux'],
    'sync-chunk-writes' => [
        'label' => 'Write chunks to disk at once',
        'help' => 'Safer when the machine loses power, but slower.',
    ],

    'difficulty_live' => 'Change this while the server is running, or it only counts for new worlds. It then works at once.',
];
