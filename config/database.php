<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
            
            'read' => [
                'host' => [
                    env('DB_HOST_READ_ONLY_SLAVE', '199.167.19.91'),
                ],
            ],
            'write' => [
                'host' => [
                    env('DB_HOST', '127.0.0.1'),
                ],
            ],
            // 

        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
            /*
            'read' => [
                'host' => [
                    '192.168.1.1',
                ],
            ],
            'write' => [
                'host' => [
                    '196.168.1.3',
                ],
            ],
            // */

        ],

        /* AS-BCCH1 -- [BEGINS] -- */

        'mysql' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => null,
            
            'read' => [
                'host' => [
                    env('DB_HOST_READ_ONLY_SLAVE', '199.167.19.91'),
                ],
            ],
            'write' => [
                'host' => [
                    env('DB_HOST', '127.0.0.1'),
                ],
            ],
            // */


        ],

        'mysql_pixi360' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST_PIXILINK', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE_PIXILINK360', 'forge'),
            'username' => env('DB_USERNAME_PIXILINK', 'forge'),
            'password' => env('DB_PASSWORD_PIXILINK', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => null,
                
            'read' => [
                'host' => [
                     env('DB_HOST_READ_ONLY_SLAVE', '199.167.19.91'),
                ],
            ],
            'write' => [
                'host' => [
                    env('DB_HOST_PIXILINK', '127.0.0.1'),
                ],
            ],
            
            // */

        ],

        'mysql_boards' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST_PIXILINK', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE_BOARDS', 'forge'),
            'username' => env('DB_USERNAME_PIXILINK', 'forge'),
            'password' => env('DB_PASSWORD_PIXILINK', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'read' => [
                'host' => [
                    env('DB_HOST_READ_ONLY_SLAVE', '199.167.19.91'),
                ],
            ],
            'write' => [
                'host' => [
                    env('DB_HOST_PIXILINK', '127.0.0.1'),
                ],
            ],


        ],

        // refresh suite flags (suite-flags:refresh): writes bccondosandhomes.mlsr_suite_flags from
        // pixilink_mlsr. Was a hardcoded login in the loose ~/refresh_suite_flags.php.
        'mysql_suite_flags' => [
            'driver' => 'mysql',
            'host' => env('SUITE_FLAGS_DB_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('DB_PORT', '3306'),
            'database' => 'bccondosandhomes',
            'username' => env('SUITE_FLAGS_DB_USERNAME', env('DB_USERNAME', 'forge')),
            'password' => env('SUITE_FLAGS_DB_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => 'utf8',
            'collation' => 'utf8_general_ci',
            'prefix' => '',
            'strict' => false,
            'engine' => null,
        ],

        'mysql_mlsr' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST_PIXILINK', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE_MLSR', 'forge'),
            'username' => env('DB_USERNAME_PIXILINK', 'forge'),
            'password' => env('DB_PASSWORD_PIXILINK', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            
            // slave not fully replicated for this DB — re-enable after vu_pivot_building_listings created on slave
            // 'read'  => ['host' => [env('DB_HOST_READ_ONLY_SLAVE', '199.167.19.91')]],
            // 'write' => ['host' => [env('DB_HOST_PIXILINK', '127.0.0.1')]],
            

        ],

        'mysql_boards_2' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST_PIXILINK', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE_BOARDS_2', 'forge'),
            'username' => env('DB_USERNAME_PIXILINK', 'forge'),
            'password' => env('DB_PASSWORD_PIXILINK', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            
            'read' => [
                'host' => [
                    env('DB_HOST_READ_ONLY_SLAVE', '199.167.19.91'),
                ],
            ],
            'write' => [
                'host' => [
                    env('DB_HOST_PIXILINK', '127.0.0.1'),
                ],
            ],
            

        ],

        /* AS-BCCH1 -- [ENDS] -- */

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
            /*
            'read' => [
                'host' => [
                    '192.168.1.1',
                ],
            ],
            'write' => [
                'host' => [
                    '196.168.1.3',
                ],
            ],
            // */

        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),

        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_database_'),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

    ],

];
