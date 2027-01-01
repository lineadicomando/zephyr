<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Events\BackupHasFailed;

function scheduledBackupEvent(string $command): mixed
{
    return collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_ends_with((string) $event->command, $command));
}

it('schedules backups, their cleanup and their monitoring', function (string $command, string $expression) {
    $event = scheduledBackupEvent($command);

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe($expression);
})->with([
    'backup' => ['backup:run', '0 * * * *'],
    'cleanup' => ['backup:clean', '30 1 * * *'],
    'monitor' => ['backup:monitor', '0 3 * * *'],
]);

it('does not overlap backup runs', function () {
    expect(scheduledBackupEvent('backup:run')->withoutOverlapping)->toBeTrue();
});

it('sends backup notifications to the configured recipient', function () {
    expect(config('backup.notifications.mail.to'))->not->toBe('your@example.com');
});

it('runs the scheduled backups only when they are enabled', function (bool $enabled, string $command) {
    config()->set('backup.enabled', $enabled);

    expect(scheduledBackupEvent($command)->filtersPass(app()))->toBe($enabled);
})->with([true, false])->with(['backup:run', 'backup:clean', 'backup:monitor']);

it('keeps the other scheduled commands when backups are disabled', function () {
    config()->set('backup.enabled', false);

    expect(scheduledBackupEvent('scopes:purge-pending')->filtersPass(app()))->toBeTrue();
});

it('backs up the application files and the environment file only', function () {
    expect(config('backup.backup.source.files.include'))->toBe([
        storage_path('app'),
        base_path('.env'),
    ]);
});

it('keeps the backup on the server when an external copy fails', function () {
    Storage::fake('local');
    Event::fake([BackupHasFailed::class]);
    // Nothing listens on the port: the connection is refused.
    config()->set('filesystems.disks.backup_ftp', [...config('filesystems.disks.backup_ftp'), 'host' => '127.0.0.1', 'port' => 1]);
    config()->set('backup.backup.destination.disks', ['backup_ftp', 'local']);
    config()->set('backup.backup.source.files.include', [base_path('composer.json')]);

    $this->artisan('backup:run', ['--only-files' => true, '--disable-notifications' => true])->assertSuccessful();

    expect(Storage::disk('local')->allFiles(config('backup.backup.name')))->toHaveCount(1);
    Event::assertDispatched(BackupHasFailed::class, fn (BackupHasFailed $event): bool => $event->diskName === 'backup_ftp');
});
