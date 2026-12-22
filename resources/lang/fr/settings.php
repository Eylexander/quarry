<?php

declare(strict_types=1);

// The settings in server.properties. In their names, dots and colons are written as underscores.
return [
    'motd' => [
        'label' => 'Message dans la liste des serveurs',
        'help' => 'Deux lignes au maximum. Les couleurs s’écrivent avec §, par exemple §a pour le vert.',
    ],
    'max-players' => ['label' => 'Nombre maximal de joueurs'],
    'difficulty' => [
        'label' => 'Difficulté',
        'options' => [
            'peaceful' => 'Paisible',
            'easy' => 'Facile',
            'normal' => 'Normal',
            'hard' => 'Difficile',
        ],
    ],
    'gamemode' => [
        'label' => 'Mode de jeu des nouveaux joueurs',
        'options' => [
            'survival' => 'Survie',
            'creative' => 'Créatif',
            'adventure' => 'Aventure',
            'spectator' => 'Spectateur',
        ],
    ],
    'force-gamemode' => [
        'label' => 'Rétablir le mode de jeu à la connexion',
        'help' => 'Les joueurs reçoivent le mode de jeu ci-dessus chaque fois qu’ils rejoignent le serveur.',
    ],
    'hardcore' => [
        'label' => 'Hardcore',
        'help' => 'Les joueurs qui meurent ne peuvent plus que regarder.',
    ],
    'pvp' => ['label' => 'Les joueurs peuvent se blesser entre eux'],
    'allow-flight' => [
        'label' => 'Autoriser le vol en survie',
        'help' => 'Pour les mods qui permettent de voler. Si c’est désactivé, les joueurs qui restent 5 secondes en l’air sont expulsés.',
    ],
    'view-distance' => [
        'label' => 'Distance d’affichage',
        'help' => 'En chunks. Un nombre plus petit rend le serveur plus rapide.',
    ],
    'simulation-distance' => [
        'label' => 'Distance de simulation',
        'help' => 'Le nombre de chunks autour des joueurs où tout bouge et pousse. Un nombre plus petit rend le serveur plus rapide.',
    ],
    'pause-when-empty-seconds' => [
        'label' => 'Pause quand le serveur est vide',
        'help' => 'Secondes sans joueur avant que le monde s’arrête. 0 ou moins : jamais de pause.',
    ],
    'server-port' => ['label' => 'Port'],
    'server-ip' => [
        'label' => 'Adresse d’écoute',
        'help' => 'N’y touchez que si vous savez que c’est nécessaire. Une mauvaise adresse rend le serveur injoignable.',
    ],

    'level-name' => [
        'label' => 'Dossier du monde',
        'help' => 'Un autre nom commence un autre monde. L’ancien reste dans son dossier.',
    ],
    'level-seed' => [
        'label' => 'Graine (seed)',
        'help' => 'Ne sert qu’à la création d’un nouveau monde.',
    ],
    'level-type' => [
        'label' => 'Type de monde',
        'help' => 'Ne sert qu’à la création d’un nouveau monde.',
        'options' => [
            'minecraft_normal' => 'Normal',
            'minecraft_flat' => 'Plat',
            'minecraft_large_biomes' => 'Grands biomes',
            'minecraft_amplified' => 'Amplifié',
        ],
    ],
    'generator-settings' => [
        'label' => 'Options du type de monde',
        'help' => 'Ne servent qu’à la création d’un nouveau monde.',
    ],
    'generate-structures' => [
        'label' => 'Générer les structures',
        'help' => 'Villages, temples, etc., dans les zones que personne n’a encore visitées.',
    ],
    'allow-nether' => ['label' => 'Nether'],
    'spawn-monsters' => ['label' => 'Monstres'],
    'spawn-animals' => ['label' => 'Animaux'],
    'spawn-npcs' => ['label' => 'Villageois'],
    'spawn-protection' => [
        'label' => 'Zone protégée autour du point d’apparition',
        'help' => 'En blocs. Seuls les opérateurs peuvent y construire. 0 la désactive.',
    ],
    'max-world-size' => [
        'label' => 'Bordure du monde',
        'help' => 'La distance depuis le centre, en blocs.',
    ],
    'enable-command-block' => ['label' => 'Blocs de commande'],

    'white-list' => ['label' => 'N’accepter que les joueurs de la liste blanche'],
    'enforce-whitelist' => ['label' => 'Expulser les joueurs retirés de la liste blanche'],
    'online-mode' => [
        'label' => 'Vérifier les comptes Minecraft',
        'help' => 'Si c’est désactivé, n’importe qui peut entrer sous n’importe quel nom, même celui d’un opérateur. Ne le désactivez que derrière un proxy qui fait la vérification.',
    ],
    'enforce-secure-profile' => [
        'label' => 'Exiger des messages signés',
        'help' => 'Les joueurs doivent avoir un compte Minecraft capable de signer ses messages.',
    ],
    'prevent-proxy-connections' => ['label' => 'Refuser les joueurs qui utilisent un VPN ou un proxy'],
    'player-idle-timeout' => [
        'label' => 'Expulser les joueurs inactifs',
        'help' => 'Après ce nombre de minutes. 0 : jamais.',
    ],
    'op-permission-level' => [
        'label' => 'Pouvoirs des opérateurs',
        'options' => [
            'level_1' => '1 : construire dans la zone protégée',
            'level_2' => '2 : aussi la triche et les blocs de commande',
            'level_3' => '3 : aussi expulser, bannir et nommer des opérateurs',
            'level_4' => '4 : tout, y compris arrêter le serveur',
        ],
    ],
    'hide-online-players' => ['label' => 'Cacher les joueurs connectés dans la liste des serveurs'],

    'resource-pack' => [
        'label' => 'Adresse du pack de ressources',
        'help' => 'Un lien vers un fichier .zip proposé aux joueurs.',
    ],
    'resource-pack-sha1' => ['label' => 'SHA-1 du pack de ressources'],
    'resource-pack-id' => ['label' => 'Identifiant du pack de ressources'],
    'resource-pack-prompt' => ['label' => 'Message du pack de ressources'],
    'require-resource-pack' => ['label' => 'Expulser les joueurs qui refusent le pack de ressources'],
    'entity-broadcast-range-percentage' => [
        'label' => 'Distance à laquelle les créatures sont visibles',
        'help' => 'En pourcentage de la normale.',
    ],
    'max-tick-time' => [
        'label' => 'Arrêter le serveur quand il se bloque',
        'help' => 'Après ce nombre de millisecondes. -1 : jamais.',
    ],
    'network-compression-threshold' => [
        'label' => 'Compresser les messages à partir de',
        'help' => 'En octets. -1 désactive la compression.',
    ],
    'rate-limit' => [
        'label' => 'Messages maximum par seconde et par joueur',
        'help' => 'Les joueurs qui en envoient plus sont expulsés. 0 : aucune limite.',
    ],
    'function-permission-level' => [
        'label' => 'Pouvoirs des fonctions',
        'help' => 'Le niveau d’opérateur des packs de données.',
    ],
    'broadcast-console-to-ops' => ['label' => 'Montrer les commandes de la console aux opérateurs'],
    'broadcast-rcon-to-ops' => ['label' => 'Montrer les commandes de la console distante aux opérateurs'],
    'enable-status' => ['label' => 'Apparaître dans la liste des serveurs'],
    'enable-query' => [
        'label' => 'Répondre aux requêtes d’état',
        'help' => 'Pour les sites et outils qui montrent qui est connecté.',
    ],
    'enable-rcon' => [
        'label' => 'Console distante (RCON)',
        'help' => 'Permet aux programmes qui connaissent le mot de passe d’exécuter n’importe quelle commande. Le mot de passe est envoyé en clair.',
    ],
    'rcon_password' => ['label' => 'Mot de passe RCON'],
    'rcon_port' => ['label' => 'Port RCON'],
    'query_port' => ['label' => 'Port des requêtes d’état'],
    'accepts-transfers' => ['label' => 'Accepter les joueurs envoyés par d’autres serveurs'],
    'log-ips' => ['label' => 'Écrire l’adresse des joueurs dans le journal'],
    'max-chained-neighbor-updates' => [
        'label' => 'Plus longue chaîne de mises à jour de blocs',
        'help' => 'Bloque les machines qui feraient planter le serveur. En dessous de 0 : aucune limite.',
    ],
    'enable-jmx-monitoring' => [
        'label' => 'Surveillance par JMX',
        'help' => 'Pour les outils Java qui mesurent la vitesse du serveur.',
    ],
    'use-native-transport' => ['label' => 'Réseau plus rapide sous Linux'],
    'sync-chunk-writes' => [
        'label' => 'Écrire les chunks sur le disque immédiatement',
        'help' => 'Plus sûr en cas de coupure de courant, mais plus lent.',
    ],

    'difficulty_live' => 'Changez ce réglage pendant que le serveur est en marche, sinon il ne compte que pour les nouveaux mondes. Il agit alors aussitôt.',
];
