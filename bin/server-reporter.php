<?php
declare(strict_types=1);

// Standalone PHP 8.1+ CLI. Never accept executable paths from a network response.
if ( PHP_SAPI !== 'cli' ) {
    exit;
}

final class ServerReporter {

    private array $runtimes = [];
    private array $tools = [];
    private array $warnings = [];

    public function __construct( private array $options = [] ) {}

    private function run( array $args, int $seconds = 8, array $codes = [ 0 ] ): ?string {

        if ( !function_exists( 'proc_open' ) || !is_resource( $out = @tmpfile() ) ) {
            return null;
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open( $args, [ [ 'file', $null, 'r' ], $out, [ 'file', $null, 'w' ] ],
            $pipes, __DIR__, null, [ 'bypass_shell' => true ] );
        if ( !is_resource( $process ) ) {
            return null;
        }
        $until = microtime( true ) + $seconds;
        while ( ( $status = proc_get_status( $process ) )['running'] ) {
            if ( microtime( true ) > $until || fstat( $out )['size'] > 4194304 ) {
                proc_terminate( $process, 9 );
                proc_close( $process );
                return null;
            }
            usleep( 30000 );
        }
        proc_close( $process );
        rewind( $out );
        return in_array( $status['exitcode'], $codes, true ) ? trim( stream_get_contents( $out, 4194304 ) ) : null;
    }

    private function runtime( string $kind, string $path, string $version, string $ini = '', array $extensions = [], string $npm = '' ): void {

        $id = substr( hash( 'sha256', "$kind\n$path\n$ini" ), 0, 24 );
        ksort( $extensions );
        $this->runtimes[$id] = compact( 'id', 'kind', 'path', 'version', 'ini', 'extensions', 'npm' );
    }

    private function php( string $path, string $ini = '' ): void {

        $args = $ini === '' ? [ $path ] : [ $path, '-c', $ini ];
        if ( str_contains( strtolower( basename( $path ) ), 'fpm' ) ) {
            $version = $this->run( [ ...$args, '-v' ] );
            $modules = $this->run( [ ...$args, '-m' ] );
            if ( $modules && preg_match( '/PHP ([\d.]+)/', $version ?? '', $m ) ) {
                $extensions = [];
                foreach ( preg_split( '/\R/', $modules ) as $module ) {
                    if ( preg_match( '/^[\w -]+$/D', $module ) ) {
                        $extensions[$module] = '';
                    }
                }
                $this->runtime( 'web', $path, $m[1], $ini, $extensions );
            }
            return;
        }
        $probe = <<<'PHP'
            foreach (get_loaded_extensions() as $name) {
                $extensions[$name] = phpversion($name) ?: '';
            }
            return [PHP_VERSION, php_ini_loaded_file() ?: '', $extensions];
            PHP;
        if ( $path === realpath( PHP_BINARY ) && $ini === '' ) {
            $extensions = [];
            foreach ( get_loaded_extensions() as $name ) {
                $extensions[$name] = phpversion( $name ) ?: '';
            }
            $data = [ PHP_VERSION, php_ini_loaded_file() ?: '', $extensions ];
        } else {
            $raw = $this->run( [ ...$args, '-r', 'echo json_encode((function(){' . $probe . '})());' ] );
            $data = json_decode( $raw ?? '', true );
        }
        if ( isset( $data[0], $data[1], $data[2] ) && is_array( $data[2] ) ) {
            $this->runtime( 'php', $path, ...$data );
        }
    }

    private function discover(): void {

        $this->php( realpath( PHP_BINARY ) ?: PHP_BINARY );
        if ( !function_exists( 'proc_open' ) ) {
            $this->warnings[] = 'proc_open';
            return;
        }
        $home = getenv( 'HOME' ) ?: getenv( 'USERPROFILE' );
        $directories = [ dirname( PHP_BINARY ), '/usr/bin', '/usr/sbin', '/usr/local/bin', '/usr/local/sbin' ];
        if ( $home ) {
            foreach ( [ '/.nvm/versions/node/*/bin', '/.local/share/fnm/node-versions/*/installation/bin', '/.nvm/v*' ] as $suffix ) {
                array_push( $directories, ...( glob( str_replace( '\\', '/', $home ) . $suffix ) ?: [] ) );
            }
        }
        $directories = array_merge( $directories, explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) );
        $files = [];
        foreach ( array_unique( $directories ) as $dir ) {
            if ( !preg_match( '~^(?:/|[A-Za-z]:[\\\\/])~', $dir ) || !@is_dir( $dir ) ) {
                continue;
            }
            foreach ( @scandir( $dir ) ?: [] as $file ) {
                if ( !preg_match( '/^(php(?:-fpm)?(?:\d+(?:\.\d+)?)?|node|composer(?:\.phar)?|git|svn|docker)(?:\.exe)?$/iD', $file, $m ) ) {
                    continue;
                }
                $path = @realpath( $dir . DIRECTORY_SEPARATOR . $file );
                if ( $path && is_file( $path ) && ( is_executable( $path ) || $file === 'composer.phar' ) ) {
                    $files[$path] = strtolower( explode( '.', $m[1] )[0] );
                }
            }
        }
        foreach ( $this->options['paths'] ?? [] as $kind => $paths ) {
            foreach ( $paths as $path ) {
                if ( is_file( $path ) ) {
                    $files[realpath( $path )] = $kind;
                }
            }
        }
        foreach ( $files as $path => $kind ) {
            if ( str_starts_with( $kind, 'php' ) ) {
                if ( $path !== realpath( PHP_BINARY ) ) {
                    $this->php( $path );
                }
            } elseif ( $kind === 'node' ) {
                $version = $this->run( [ $path, '--version' ] );
                if ( !preg_match( '/^v([\d.]+)$/D', $version ?? '', $match ) ) {
                    continue;
                }
                $npm = '';
                foreach ( [ '/node_modules/npm/bin/npm-cli.js', '/npm' ] as $suffix ) {
                    $cli = dirname( $path ) . $suffix;
                    if ( is_file( $cli ) ) {
                        $npm = $this->run( [ $path, realpath( $cli ), '--version' ] ) ?? '';
                        if ( $npm ) {
                            break;
                        }
                    }
                }
                $this->runtime( 'node', $path, $match[1], '', [], $npm );
            } else {
                $args = match ( $kind ) {
                    'composer' => [ PHP_BINARY, $path, '--no-plugins', '--no-scripts', '--no-ansi', '--version' ],
                    'svn' => [ $path, '--version', '--quiet' ],
                    default => [ $path, '--version' ],
                };
                if ( preg_match( '/\b(\d+\.\d+(?:\.\d+)?)/', $this->run( $args ) ?? '', $match ) ) {
                    $this->runtime( $kind, $path, $match[1] );
                    $this->tools[$kind] = $path;
                }
            }
        }
        foreach ( $this->options['php_profiles'] ?? [] as $profile ) {
            if ( is_file( $profile['path'] ) && is_file( $profile['ini'] ) ) {
                $this->php( realpath( $profile['path'] ), realpath( $profile['ini'] ) );
            }
        }
    }

    public static function dnfUpdates( string $output ): array {

        $updates = [];
        foreach ( explode( "\n", $output ) as $line ) {
            // Keep the main candidate before repeated obsoletes and skip installed @repo rows.
            if ( preg_match( '/^(\S+\.\w+)\s+(\S+)\s+[^@\s]\S*\s*$/', $line, $m ) ) {
                $updates[$m[1]] ??= $m[2];
            }
        }
        return $updates;
    }

    public static function securityPackages( string $output ): array {

        $packages = [];
        foreach ( explode( "\n", $output ) as $line ) {
            // Split name-version-release.arch from the right, preserving hyphens in names.
            if ( preg_match( '/^\S+\s+(\S+)\s+(\S+)-[^\s-]+-[^\s-]+\.(\w+)\s*$/', $line, $m ) ) {
                $name = $m[2] . '.' . $m[3];
                $levels = [ 'critical', 'high', 'medium', 'low', 'unknown' ];
                $level = match ( strtolower( explode( '/', $m[1] )[0] ) ) {
                    'critical' => 'critical', 'important', 'high' => 'high',
                    'moderate', 'medium' => 'medium', 'low' => 'low', default => 'unknown',
                };
                if ( !isset( $packages[$name] ) || array_search( $level, $levels ) < array_search( $packages[$name], $levels ) ) {
                    $packages[$name] = $level;
                }
            }
        }
        return $packages;
    }

    private function packages( ?int &$securityCount, array &$levels ): array {

        $rows = [];
        $updates = [];
        $available = false;
        if ( PHP_OS_FAMILY === 'Windows' ) {
            $query = <<<'PS'
                [Console]::OutputEncoding = [System.Text.Encoding]::UTF8
                Get-ItemProperty 'HKLM:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*',
                    'HKLM:\Software\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*',
                    'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*' -ErrorAction SilentlyContinue |
                    Where-Object { $_.DisplayName -and $_.DisplayVersion } |
                    ForEach-Object { $_.DisplayName + [char]9 + $_.DisplayVersion }
                PS;
            $list = $this->run( [ 'powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $query ], 20 );
            foreach ( preg_split( '/\R/', $list ?? '' ) as $line ) {
                if ( preg_match( '/^([^\t]+)\t([^\t]+)$/', $line, $m ) ) {
                    $rows[$m[1]] = $m[2];
                }
            }
        } elseif ( is_executable( '/usr/bin/dpkg-query' ) ) {
            $list = $this->run( [ '/usr/bin/dpkg-query', '-W', '-f=${db:Status-Abbrev}\t${binary:Package}\t${Version}\n' ], 20 );
            $upgrades = $this->run( [ '/usr/bin/apt', 'list', '--upgradable' ], 25 );
            foreach ( explode( "\n", $upgrades ?? '' ) as $line ) {
                if ( preg_match( '~^([^/]+)/\S+ (\S+) (\S+) ~', $line, $m ) ) {
                    $updates[$m[1]] = $updates[$m[1] . ':' . $m[3]] = $m[2];
                    if ( preg_match( '~^[^/]+/\S*-security(?:,|\s)~', $line ) ) {
                        $security[$m[1]] = $security[$m[1] . ':' . $m[3]] = 'unknown';
                    }
                }
            }
            $available = $upgrades !== null;
            foreach ( explode( "\n", $list ?? '' ) as $line ) {
                if ( preg_match( '/^.[i].\t([^\t]+)\t(.+)$/', $line, $m ) ) {
                    $rows[$m[1]] = $m[2];
                }
            }
        } elseif ( is_executable( '/usr/bin/rpm' ) ) {
            $list = $this->run( [ '/usr/bin/rpm', '-qa', '--qf', '%{NAME}.%{ARCH}\t%{VERSION}-%{RELEASE}\n' ], 20 );
            foreach ( explode( "\n", $list ?? '' ) as $line ) {
                if ( preg_match( '/^(\S+)\t(\S+)$/', $line, $m ) ) {
                    $rows[$m[1]] = $m[2];
                }
            }
            $upgrades = $this->run( [ '/usr/bin/dnf', '-C', '-q', 'check-update' ], 25, [ 0, 100 ] );
            $available = $upgrades !== null;
            $updates = self::dnfUpdates( $upgrades ?? '' );
            if ( $rows && $upgrades !== null ) {
                $advisories = $this->run( [ '/usr/bin/dnf', '-C', '-q', 'updateinfo', 'list', 'sec' ], 25 );
                if ( $advisories !== null ) {
                    $security = self::securityPackages( $advisories );
                    $securityCount = 0;
                }
            }
        }
        if ( !$rows ) {
            $this->warnings[] = 'packages';
        } elseif ( !$available ) {
            $this->warnings[] = 'updates';
        }
        $result = [];
        foreach ( $rows as $name => $current ) {
            if ( isset( $security[$name], $updates[$name] ) && $current !== $updates[$name] ) {
                $levels[$name] = $security[$name];
                if ( $securityCount !== null ) {
                    $securityCount++;
                }
            }
            $result[] = [ $name, $current, $updates[$name] ?? null ];
        }
        return $result;
    }

    private function services(): array {

        $rows = [];
        if ( PHP_OS_FAMILY === 'Windows' ) {
            $list = $this->run( [ 'sc.exe', 'query', 'type=', 'service', 'state=', 'all', 'bufsize=', '262144' ] );
            preg_match_all( '/SERVICE_NAME: ([^\r\n]+)\R(?:.+\R){1,3}\s*STATE\s*:\s*\d+\s+(\w+)/', $list ?? '', $matches, PREG_SET_ORDER );
        } else {
            $list = $this->run( [ '/usr/bin/systemctl', 'list-units', '--type=service', '--all', '--no-legend', '--plain', '--no-pager' ] );
            preg_match_all( '/^\s*(\S+)\.service\s+loaded\s+(\S+)/m', $list ?? '', $matches, PREG_SET_ORDER );
            // Inactive services can be unloaded. Query installed unit files without starting them.
            if ( $list !== null ) {
                $files = $this->run( [ '/usr/bin/systemctl', 'list-unit-files', '--type=service', '--no-legend', '--no-pager' ] );
                preg_match_all( '/^([\w.-]+)\.service\s+(?!alias\b|masked\b)\S+/m', $files ?? '', $units );
                $missing = array_diff( $units[1], array_column( $matches, 1 ) );
                foreach ( array_chunk( $missing, 100 ) as $chunk ) {
                    $names = array_map( static fn( $name ) => $name . '.service', $chunk );
                    $output = $this->run( [ '/usr/bin/systemctl', 'show', '-p', 'Id,LoadState,ActiveState', '--', ...$names ] );
                    foreach ( explode( "\n\n", $output ?? '' ) as $block ) {
                        if ( preg_match( '/^Id=(\S+)\.service$/m', $block, $id ) && in_array( $id[1], $chunk, true )
                            && preg_match( '/^LoadState=loaded$/m', $block ) && preg_match( '/^ActiveState=(\w+)$/m', $block, $state ) ) {
                            $matches[] = [ '', $id[1], $state[1] ];
                        }
                    }
                }
            }
        }
        foreach ( $matches as $match ) {
            $rows[] = [ $match[1], strtolower( $match[2] ) ];
        }
        if ( !$rows ) {
            $this->warnings[] = 'services';
        }
        return $rows;
    }

    public function collect(): array {

        $this->discover();
        $containers = $images = [];
        if ( $this->options['docker'] ?? false ) {
            $list = isset( $this->tools['docker'] ) ? $this->run( [ $this->tools['docker'], 'ps', '-a', '--format', '{{.Names}}\t{{.Image}}\t{{.State}}' ] ) : null;
            if ( $list === null ) {
                $this->warnings[] = 'docker';
            }
            foreach ( explode( "\n", $list ?? '' ) as $line ) {
                $columns = explode( "\t", $line );
                if ( count( $columns ) === 3 ) {
                    $containers[] = $columns;
                }
            }
            if ( $list !== null ) {
                $imageList = $this->run( [ $this->tools['docker'], 'image', 'ls', '--format', '{{.Repository}}:{{.Tag}}\t{{.ID}}\t{{.Size}}' ] );
                foreach ( explode( "\n", $imageList ?? '' ) as $line ) {
                    $columns = explode( "\t", $line );
                    if ( count( $columns ) === 3 ) {
                        $images[] = $columns;
                    }
                }
            }
        }
        $os = PHP_OS_FAMILY;
        if ( preg_match( '/^PRETTY_NAME="?([^"\r\n]+)"?/m', @file_get_contents( '/etc/os-release' ) ?: '', $m ) ) {
            $os = $m[1];
        }
        $securityCount = null;
        $levels = [];
        $packages = $this->packages( $securityCount, $levels );
        return [
            'server_version' => 1, 'os' => $os, 'kernel' => php_uname( 'r' ), 'arch' => php_uname( 'm' ),
            'component' => [ 'version' => '1.0.0', 'protocol' => 2, 'capabilities' => [ 'inventory', 'security.levels' ] ],
            'runtimes' => array_values( $this->runtimes ), 'packages' => $packages,
            ... ( $securityCount === null ? [] : [ 'security_upgrades' => $securityCount ] ),
            ... ( $levels ? [ 'security_levels' => (object) $levels ] : [] ),
            'units' => $this->services(), 'containers' => $containers, 'docker' => (bool) ( $this->options['docker'] ?? false ),
            'images' => $images, 'warnings' => $this->warnings,
        ];
    }
}

final class ReportSchedule {

    public static function fingerprint( string $config, string $root = '' ): string {

        $files = [ __FILE__, $config ];
        foreach ( [
            '/var/lib/dpkg/status', '/var/lib/apt/lists/*Packages*', '/var/lib/apt/lists/*Release',
            '/var/lib/rpm/Packages', '/var/lib/rpm/Packages.db', '/var/lib/rpm/rpmdb.sqlite',
            '/var/lib/rpm/rpmdb.sqlite-wal', '/usr/lib/sysimage/rpm/rpmdb.sqlite',
            '/usr/lib/sysimage/rpm/rpmdb.sqlite-wal', '/var/cache/dnf/*/repodata/repomd.xml',
            '/var/cache/libdnf5/*/repodata/repomd.xml',
        ] as $pattern ) {
            foreach ( glob( $root . $pattern ) ?: [] as $path ) {
                $files[] = $path;
            }
        }
        $stats = [];
        foreach ( $files as $file ) {
            clearstatcache( true, $file );
            $s = @stat( $file );
            if ( $s ) {
                $stats[$file] = [ $s['ino'], $s['size'], $s['mtime'], $s['ctime'] ];
            }
        }
        return hash( 'sha256', serialize( $stats ) );
    }

    public static function due( string $state, string $fingerprint, int $now ): bool {

        $saved = json_decode( $state, true );
        $sent = $saved['sent'] ?? null;
        return ( $saved['fingerprint'] ?? null ) !== $fingerprint || !is_int( $sent )
            || $sent > $now || $now - $sent >= 21600;
    }
}

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) !== __FILE__ ) {
    return;
}
try {
    $action = $argv[1] ?? 'preview';
    $file = $argv[2] ?? __DIR__ . '/server-reporter.json';
    $options = is_file( $file ) ? json_decode( file_get_contents( $file ), true, 12, JSON_THROW_ON_ERROR ) : [];
    if ( $action === 'preview' ) {
        $report = ( new ServerReporter( $options ) )->collect();
        echo json_encode( $report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ), PHP_EOL;
        exit;
    }
    $url = $options['url'] ?? getenv( 'SERVER_REPORTER_URL' );
    $key = $options['token'] ?? getenv( 'SERVER_REPORTER_TOKEN' );
    if ( !in_array( $action, [ 'test', 'send', 'auto' ], true ) || !is_string( $url ) || !str_starts_with( $url, 'https://' )
        || !is_string( $key ) || !preg_match( '/^[a-f0-9]{64}$/D', $key ) || !function_exists( 'curl_init' ) ) {
        throw new RuntimeException( 'Check HTTPS URL, token, PHP curl and command (preview/test/send/auto).' );
    }
    if ( $action === 'auto' ) {
        umask( 0077 );
        $directory = $argv[3] ?? dirname( $file );
        $state = rtrim( $directory, '/\\' ) . '/.report-' . hash( 'sha256', $url ) . '.json';
        if ( is_link( $state ) || !( $lock = @fopen( $state, 'c+' ) ) ) {
            throw new RuntimeException( 'Auto mode needs a private writable state directory.' );
        }
        if ( !flock( $lock, LOCK_EX | LOCK_NB, $busy ) ) {
            if ( $busy ) {
                exit;
            }
            throw new RuntimeException( 'Cannot lock reporter state.' );
        }
        $fingerprint = ReportSchedule::fingerprint( $file );
        if ( !ReportSchedule::due( (string) stream_get_contents( $lock, 4096 ), $fingerprint, time() ) ) {
            exit;
        }
    }
    $report = ( new ServerReporter( $options ) )->collect();
    $report['validate_only'] = $action === 'test';
    $body = json_encode( $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
    if ( strlen( $body ) > 1048576 ) {
        throw new RuntimeException( 'Inventory exceeds 1 MiB.' );
    }
    $curl = curl_init( $url );
    curl_setopt_array( $curl, [
        CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => [ 'Content-Type: application/json', 'Authorization: Bearer ' . $key ],
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 30, CURLOPT_RETURNTRANSFER => true,
    ] );
    $response = json_decode( curl_exec( $curl ) ?: '', true );
    $status = curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
    if ( $status === 422 ) {
        unset( $report['component'] );
        curl_setopt( $curl, CURLOPT_POSTFIELDS, json_encode( $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) );
        $response = json_decode( curl_exec( $curl ) ?: '', true );
        $status = curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
    }
    if ( $status !== 200 || !( $report['validate_only'] ? ( $response['validated'] ?? false ) : isset( $response['reported_at'] ) ) ) {
        throw new RuntimeException( "Dashboard HTTP $status." );
    }
    if ( $action === 'auto' ) {
        $data = json_encode( [ 'fingerprint' => $fingerprint, 'sent' => time() ], JSON_THROW_ON_ERROR );
        rewind( $lock );
        if ( !ftruncate( $lock, 0 ) || fwrite( $lock, $data ) !== strlen( $data ) || !fflush( $lock ) ) {
            throw new RuntimeException( 'Cannot save reporter state.' );
        }
    } else {
        echo "OK $action", PHP_EOL;
    }
} catch ( Throwable $e ) {
    fwrite( STDERR, $e instanceof RuntimeException ? $e->getMessage() . PHP_EOL : "Server report failed.\n" );
    exit( 1 );
}
