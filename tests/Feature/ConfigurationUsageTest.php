<?php

use App\Models\Inventory;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the favicons configured in the application config', function () {
    config()->set('app.branding.favicon_svg', 'images/custom-favicon.svg');
    config()->set('app.branding.apple_touch_icon', 'images/custom-touch.png');

    $html = view('filament.components.brand-assets-head')->render();

    expect($html)->toContain(asset('images/custom-favicon.svg'))
        ->toContain(asset('images/custom-touch.png'));
});

it('pads automatic inventory numbers with the configured number of digits', function () {
    config()->set('app.inventory_number_zero_fill', 4);

    $inventory = Inventory::factory()->create();

    expect($inventory->fresh()->inventory_number)->toBe(str_pad((string) $inventory->id, 4, '0', STR_PAD_LEFT));
});

/**
 * Evaluates a config file with the given environment variables (null unsets them).
 *
 * @param  array<string, string|null>  $variables
 * @return array<string, mixed>
 */
function configWithEnvironment(string $file, array $variables): array
{
    $original = [];

    foreach ($variables as $name => $value) {
        $original[$name] = [
            'env' => array_key_exists($name, $_ENV) ? $_ENV[$name] : false,
            'server' => array_key_exists($name, $_SERVER) ? $_SERVER[$name] : false,
            'getenv' => getenv($name),
        ];

        $value === null ? putenv($name) : putenv("{$name}={$value}");
        unset($_ENV[$name], $_SERVER[$name]);

        if ($value !== null) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }

    try {
        return require config_path("{$file}.php");
    } finally {
        foreach ($original as $name => $previous) {
            $previous['getenv'] === false ? putenv($name) : putenv("{$name}={$previous['getenv']}");
            unset($_ENV[$name], $_SERVER[$name]);

            if ($previous['env'] !== false) {
                $_ENV[$name] = $previous['env'];
            }

            if ($previous['server'] !== false) {
                $_SERVER[$name] = $previous['server'];
            }
        }
    }
}

it('uses the configured timezone for the whole application', function (?string $value, string $expected) {
    expect(configWithEnvironment('app', ['CALENDAR_TIMEZONE' => $value])['timezone'])->toBe($expected);
})->with([
    'unset' => [null, 'Europe/Rome'],
    'empty' => ['', 'Europe/Rome'],
    'custom' => ['America/New_York', 'America/New_York'],
]);

it('expires api tokens after one year unless configured otherwise', function (?string $value, ?int $expected) {
    expect(configWithEnvironment('sanctum', ['SANCTUM_TOKEN_EXPIRATION' => $value])['expiration'])->toBe($expected);
})->with([
    'unset' => [null, 525600],
    'empty' => ['', 525600],
    'custom' => ['1440', 1440],
    'never' => ['0', null],
]);

it('sends the session cookie over https only when the application url uses https', function (?string $secure, string $url, bool $expected) {
    $config = configWithEnvironment('session', ['SESSION_SECURE_COOKIE' => $secure, 'APP_URL' => $url]);

    expect($config['secure'])->toBe($expected);
})->with([
    'automatic on https' => [null, 'https://zephyr.example.com', true],
    'automatic on http' => ['', 'http://localhost:8000', false],
    'forced on' => ['true', 'http://localhost:8000', true],
    'forced off' => ['false', 'https://zephyr.example.com', false],
]);

it('verifies the server certificate of database dumps only against the configured CA', function (string $connection, ?string $ca, string $option) {
    $config = configWithEnvironment('database', ['MYSQL_ATTR_SSL_CA' => $ca]);

    expect($config['connections'][$connection]['dump']['add_extra_option'])->toBe($option);
})->with(['mariadb', 'mysql'])->with([
    'no CA' => [null, '--skip-ssl-verify-server-cert'],
    'CA' => ['/var/www/html/storage/app/db-ca.pem', "--ssl-ca='/var/www/html/storage/app/db-ca.pem'"],
]);

it('reads committed data in mysql transactions so locked stock recalculations see concurrent movements', function (string $connection, ?string $level, string $expected) {
    $config = configWithEnvironment('database', ['DB_ISOLATION_LEVEL' => $level]);

    expect($config['connections'][$connection]['isolation_level'])->toBe($expected);
})->with(['mariadb', 'mysql'])->with([
    'default' => [null, 'READ COMMITTED'],
    'custom' => ['SERIALIZABLE', 'SERIALIZABLE'],
]);

arch('environment variables are only read in the config directory')
    ->expect('env')
    ->not->toBeUsedIn(['App', 'Database\Seeders']);

it('copies the backups to the configured external services and always keeps them on the server', function (?string $ftpHost, ?string $bucket, array $expected) {
    $config = configWithEnvironment('backup', ['BACKUP_FTP_HOST' => $ftpHost, 'BACKUP_S3_BUCKET' => $bucket]);

    expect($config['backup']['destination']['disks'])->toBe($expected)
        ->and($config['monitor_backups'][0]['disks'])->toBe($expected);
})->with([
    'unset' => [null, null, ['local']],
    'empty' => ['', '', ['local']],
    'ftp' => ['ftp.example.com', null, ['local', 'backup_ftp']],
    's3' => [null, 'backups', ['local', 'backup_s3']],
    'both' => ['ftp.example.com', 'backups', ['local', 'backup_ftp', 'backup_s3']],
]);

it('sends the backups over unencrypted ftp only on request', function (?string $value, bool $expected) {
    expect(configWithEnvironment('filesystems', ['BACKUP_FTP_SSL' => $value])['disks']['backup_ftp']['ssl'])->toBe($expected);
})->with([
    'unset' => [null, true],
    'empty' => ['', true],
    'enabled' => ['true', true],
    'disabled' => ['false', false],
]);
