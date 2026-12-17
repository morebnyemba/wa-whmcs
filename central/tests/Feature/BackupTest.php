<?php

namespace Tests\Feature;

use App\Console\Commands\PruneCommand;
use App\Console\Commands\ReplayCommand;
use App\Console\Commands\RunCommand;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Message;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Operations\BackupEncryptor;
use App\Domain\Operations\BackupService;
use App\Domain\Operations\Dump\DatabaseDumper;
use App\Domain\Operations\Dump\MysqlDumper;
use App\Domain\Operations\Dump\SqliteDumper;
use App\Domain\Operations\Offsite\OffsiteTarget;
use App\Domain\Operations\Pruner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PharData;
use RuntimeException;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/**
 * T-22 (FR-18, §10.6, §7.6): encrypted backups with rotation and off-site copy, batched prune, post-restore replay.
 * The verify command filters on "BackupTest", so prune and replay tests live here too.
 */
class BackupTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private const PASSPHRASE = 'test-only-backup-passphrase-0123456789';

    private const DUMP = "-- fake dump\nINSERT INTO t VALUES ('secret-row');\n";

    private string $dir;

    private string $mediaDir;

    protected function setUp(): void
    {
        parent::setUp();
        $base = storage_path('framework/testing/wagw-backup-'.Str::random(8));
        $this->dir = $base.'/backups';
        $this->mediaDir = $base.'/media';
        config([
            'wagw.backup.path' => $this->dir,
            'wagw.backup.passphrase' => self::PASSPHRASE,
            'wagw.backup.offsite.driver' => 'none',
            'wagw.media.path' => $this->mediaDir,
            'wagw.retention.sleep_ms' => 0,
        ]);
        $this->app->instance(DatabaseDumper::class, new class(self::DUMP) implements DatabaseDumper
        {
            public function __construct(private string $content) {}

            public function extension(): string
            {
                return 'sql';
            }

            public function dump(string $path): void
            {
                file_put_contents($path, str_repeat($this->content, 50));
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->dir));
        parent::tearDown();
    }

    // ---------------------------------------------------------------- encryption format

    public function test_encryption_round_trips_in_the_openssl_enc_format(): void
    {
        foreach ([0, 15, 16, 17, 1048576 * 2 + 5] as $size) {
            $plain = $size === 0 ? '' : random_bytes($size);
            $in = $this->stream($plain);
            $enc = fopen('php://temp', 'w+b');
            BackupEncryptor::encryptStream($in, $enc, self::PASSPHRASE);
            rewind($enc);
            $cipher = stream_get_contents($enc);
            $this->assertStringStartsWith('Salted__', $cipher);
            $this->assertSame(0, (strlen($cipher) - 16) % 16);

            $out = fopen('php://temp', 'w+b');
            BackupEncryptor::decryptStream($this->stream($cipher), $out, self::PASSPHRASE);
            rewind($out);
            $this->assertSame($plain, stream_get_contents($out), "size {$size}");
        }
    }

    public function test_wrong_passphrase_or_short_passphrase_is_rejected(): void
    {
        $enc = fopen('php://temp', 'w+b');
        BackupEncryptor::encryptStream($this->stream(self::DUMP), $enc, self::PASSPHRASE);
        rewind($enc);

        try {
            BackupEncryptor::decryptStream($enc, fopen('php://temp', 'w+b'), 'another-passphrase-of-length');
            $this->fail('Decrypting with the wrong passphrase must fail.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(RuntimeException::class);
        BackupEncryptor::encryptStream($this->stream('x'), fopen('php://temp', 'w+b'), 'short');
    }

    public function test_backups_are_compatible_with_the_openssl_cli(): void
    {
        $probe = Process::run(['openssl', 'version']);
        if (! $probe->successful()) {
            $this->markTestSkipped('openssl CLI not available.');
        }
        File::ensureDirectoryExists($this->dir);
        $plain = $this->dir.'/plain.sql';
        file_put_contents($plain, str_repeat(self::DUMP, 1000));

        // Ours -> openssl CLI (decrypt) -> gunzip.
        BackupEncryptor::encryptFile($plain, $this->dir.'/ours.enc', self::PASSPHRASE);
        $cli = Process::run(['openssl', 'enc', '-d', '-aes-256-cbc', '-pbkdf2', '-iter', '10000', '-md', 'sha256',
            '-in', $this->dir.'/ours.enc', '-out', $this->dir.'/ours.gz', '-pass', 'pass:'.self::PASSPHRASE]);
        $this->assertTrue($cli->successful(), $cli->errorOutput());
        $this->assertSame(file_get_contents($plain), gzdecode(file_get_contents($this->dir.'/ours.gz')));

        // openssl CLI (encrypt, no gzip) -> ours.
        $cli = Process::run(['openssl', 'enc', '-aes-256-cbc', '-pbkdf2', '-iter', '10000', '-md', 'sha256',
            '-in', $plain, '-out', $this->dir.'/cli.enc', '-pass', 'pass:'.self::PASSPHRASE]);
        $this->assertTrue($cli->successful(), $cli->errorOutput());
        BackupEncryptor::decryptFile($this->dir.'/cli.enc', $this->dir.'/cli.sql', self::PASSPHRASE, gunzip: false);
        $this->assertFileEquals($plain, $this->dir.'/cli.sql');
    }

    // ---------------------------------------------------------------- database backup

    public function test_backup_writes_an_encrypted_dump_and_records_success(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 02:30:00'));

        $this->artisan('wagw:backup')->assertExitCode(0);

        $file = $this->dir.'/wagw-db-20261216-023000.sql.gz.enc';
        $this->assertFileExists($file);
        $raw = file_get_contents($file);
        $this->assertStringStartsWith('Salted__', $raw);
        $this->assertStringNotContainsString('secret-row', $raw);
        $this->assertSame(['wagw-db-20261216-023000.sql.gz.enc'], $this->listDir(), 'no plain dump or partial file is left behind');

        app(BackupService::class)->decrypt($file, $this->dir.'/restored.sql');
        $this->assertSame(str_repeat(self::DUMP, 50), file_get_contents($this->dir.'/restored.sql'));

        $status = SystemStatus::query()->find(BackupService::STATUS_SUCCESS)->value;
        $this->assertSame('wagw-db-20261216-023000.sql.gz.enc', $status['file']);
        $this->assertSame(BackupService::OFFSITE_NOT_CONFIGURED, $status['offsite']);
        $this->assertSame('none', $status['target']);
    }

    public function test_backup_without_a_passphrase_fails_and_writes_nothing(): void
    {
        config(['wagw.backup.passphrase' => null]);

        $this->artisan('wagw:backup')->assertExitCode(1);

        $this->assertSame([], $this->listDir());
        $this->assertNotNull(SystemStatus::query()->find(BackupService::STATUS_ERROR));
        $this->assertNull(SystemStatus::query()->find(BackupService::STATUS_SUCCESS));
    }

    public function test_a_failing_dump_leaves_no_files_behind(): void
    {
        $this->app->instance(DatabaseDumper::class, new class implements DatabaseDumper
        {
            public function extension(): string
            {
                return 'sql';
            }

            public function dump(string $path): void
            {
                file_put_contents($path, 'half a dump');
                throw new RuntimeException('dump crashed');
            }
        });

        $this->artisan('wagw:backup')->assertExitCode(1);

        $this->assertSame([], $this->listDir());
    }

    public function test_rotation_keeps_seven_daily_and_four_weekly_copies(): void
    {
        File::ensureDirectoryExists($this->dir);
        $today = Carbon::parse('2026-12-16 02:30:00'); // a Wednesday, ISO week 51
        for ($i = 0; $i < 60; $i++) {
            $at = $today->copy()->subDays($i);
            touch($this->dir.'/wagw-db-'.$at->format('Ymd-His').'.sql.gz.enc');
            if ($i > 0) { // an extra, older run on the same day: never the one kept
                touch($this->dir.'/wagw-db-'.$at->copy()->subHours(1)->format('Ymd-His').'.sql.gz.enc');
            }
        }
        touch($this->dir.'/unrelated.txt');

        $result = app(BackupService::class)->rotate();

        $expected = ['20261216', '20261215', '20261214', '20261213', '20261212', '20261211', '20261210', // 7 daily
            '20261206', '20261129']; // newest of ISO weeks 49 and 48 (weeks 51 and 50 are already kept as dailies)
        $expected = array_map(fn ($d) => "wagw-db-{$d}-023000.sql.gz.enc", $expected);
        $this->assertSame($expected, $result['kept']);
        $this->assertEqualsCanonicalizing(array_merge($expected, ['unrelated.txt']), $this->listDir());
        $this->assertCount(60 + 59 - 9, $result['deleted']);
    }

    public function test_backup_is_copied_off_site_through_the_configured_disk(): void
    {
        Storage::fake('offsite_test');
        config(['wagw.backup.offsite.driver' => 'disk', 'wagw.backup.offsite.target' => 'offsite_test']);
        $this->travelTo(Carbon::parse('2026-12-16 02:30:00'));

        $this->artisan('wagw:backup')->assertExitCode(0);

        $name = 'wagw-db-20261216-023000.sql.gz.enc';
        Storage::disk('offsite_test')->assertExists('wagw/'.$name);
        $this->assertSame(file_get_contents($this->dir.'/'.$name), Storage::disk('offsite_test')->get('wagw/'.$name));
        $status = SystemStatus::query()->find(BackupService::STATUS_SUCCESS)->value;
        $this->assertSame(BackupService::OFFSITE_COPIED, $status['offsite']);
        $this->assertSame('disk:offsite_test', $status['target']);
    }

    public function test_an_off_site_failure_keeps_the_local_copy_and_exits_with_an_error(): void
    {
        $this->app->instance(OffsiteTarget::class, new class implements OffsiteTarget
        {
            public function name(): string
            {
                return 'broken';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function put(string $localPath, string $remoteName): void
            {
                throw new RuntimeException('connection refused');
            }
        });

        $this->artisan('wagw:backup')->assertExitCode(1);

        $this->assertCount(1, $this->listDir());
        $this->assertSame(BackupService::OFFSITE_FAILED, SystemStatus::query()->find(BackupService::STATUS_SUCCESS)->value['offsite']);
    }

    public function test_an_unimplemented_off_site_driver_is_reported_not_guessed(): void
    {
        config(['wagw.backup.offsite.driver' => 's3']);
        $this->app->forgetInstance(BackupService::class);

        $this->artisan('wagw:backup')->assertExitCode(1);
    }

    public function test_decrypt_option_restores_the_plain_dump(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 02:30:00'));
        $this->artisan('wagw:backup')->assertExitCode(0);
        $file = $this->dir.'/wagw-db-20261216-023000.sql.gz.enc';

        $this->artisan('wagw:backup', ['--decrypt' => $file, '--output' => $this->dir.'/out.sql'])->assertExitCode(0);
        $this->assertSame(str_repeat(self::DUMP, 50), file_get_contents($this->dir.'/out.sql'));

        $this->artisan('wagw:backup', ['--decrypt' => $file, '--output' => $this->dir.'/out.sql'])->assertExitCode(2);
        config(['wagw.backup.passphrase' => 'a-different-passphrase-entirely']);
        $this->artisan('wagw:backup', ['--decrypt' => $file, '--output' => $this->dir.'/bad.sql'])->assertExitCode(1);
        $this->assertFileDoesNotExist($this->dir.'/bad.sql');
    }

    public function test_mysql_dumper_uses_single_transaction_and_keeps_the_password_off_the_command_line(): void
    {
        $seen = null;
        Process::fake(function (PendingProcess $process) use (&$seen) {
            $seen = $process->command;
            foreach ($process->command as $arg) {
                if (str_starts_with($arg, '--result-file=')) {
                    file_put_contents(substr($arg, 14), "-- MySQL dump\n");
                }
                if (str_starts_with($arg, '--defaults-extra-file=')) {
                    $this->assertStringContainsString('password="p@ss\"word"', file_get_contents(substr($arg, 22)));
                }
            }

            return Process::result('');
        });
        File::ensureDirectoryExists($this->dir);
        $dumper = new MysqlDumper(['database' => 'wagw', 'username' => 'wagw_user', 'password' => 'p@ss"word',
            'host' => '127.0.0.1', 'port' => 3306], 'mysqldump', 60);

        $dumper->dump($this->dir.'/dump.sql');

        $this->assertSame('mysqldump', $seen[0]);
        $this->assertStringStartsWith('--defaults-extra-file=', $seen[1]);
        $this->assertContains('--single-transaction', $seen);
        $this->assertSame('wagw', end($seen));
        $this->assertStringNotContainsString('p@ss', implode(' ', $seen));
        $this->assertSame(['dump.sql'], $this->listDir(), 'the options file with the password is deleted');
        Process::assertRan(fn (PendingProcess $p) => $p->timeout === 60);
    }

    public function test_mysql_dumper_failure_does_not_leak_error_output(): void
    {
        Process::fake(fn () => Process::result('', 'Access denied for user wagw_user@10.0.0.5', 2));
        File::ensureDirectoryExists($this->dir);

        try {
            (new MysqlDumper(['database' => 'wagw', 'password' => 'x']))->dump($this->dir.'/dump.sql');
            $this->fail('Expected failure.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('wagw_user', $e->getMessage());
            $this->assertStringContainsString('exit code 2', $e->getMessage());
        }
    }

    public function test_sqlite_dumper_writes_a_consistent_copy(): void
    {
        File::ensureDirectoryExists($this->dir);
        config(['database.connections.backup_probe' => ['driver' => 'sqlite', 'database' => $this->dir.'/probe.sqlite', 'prefix' => '']]);
        touch($this->dir.'/probe.sqlite');
        $probe = DB::connection('backup_probe');
        $probe->statement('CREATE TABLE t (v TEXT)');
        $probe->table('t')->insert(['v' => 'row-1']);

        (new SqliteDumper($probe))->dump($this->dir.'/copy.sqlite');
        DB::purge('backup_probe');

        $copy = new \PDO('sqlite:'.$this->dir.'/copy.sqlite');
        $this->assertSame('row-1', $copy->query('SELECT v FROM t')->fetchColumn());
        $copy = null;
    }

    // ---------------------------------------------------------------- media backup

    public function test_media_backup_is_incremental_and_encrypted(): void
    {
        File::ensureDirectoryExists($this->mediaDir.'/2026/12');
        file_put_contents($this->mediaDir.'/2026/12/a.jpg', 'image-a');
        file_put_contents($this->mediaDir.'/2026/12/b.pdf', 'doc-b');
        touch($this->mediaDir.'/2026/12/a.jpg', time() - 3600);
        touch($this->mediaDir.'/2026/12/b.pdf', time() - 3600);

        $this->artisan('wagw:backup', ['--media' => true])->assertExitCode(0);
        $first = $this->mediaArchives();
        $this->assertCount(1, $first);
        $this->assertSame(['2026/12/a.jpg', '2026/12/b.pdf'], $this->tarEntries($first[0]));

        // Nothing changed: no new archive.
        $this->artisan('wagw:backup', ['--media' => true])->expectsOutputToContain('No media changed')->assertExitCode(0);

        // Only the new file goes into the next archive.
        file_put_contents($this->mediaDir.'/2026/12/c.png', 'image-c');
        touch($this->mediaDir.'/2026/12/c.png', time() + 120);
        $this->travel(2)->seconds();
        $this->artisan('wagw:backup', ['--media' => true])->assertExitCode(0);
        $archives = $this->mediaArchives();
        $this->assertCount(2, $archives);
        $this->assertSame(['2026/12/c.png'], $this->tarEntries(end($archives)));
    }

    // ---------------------------------------------------------------- prune

    public function test_prune_applies_every_retention_rule_in_batches(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 03:30:00'));
        $inst = $this->makeInstallation();
        $conv = $this->makeConversation($inst);

        // webhook_events: 30 days, processed/dead only.
        $oldWebhooks = [$this->webhook(now()->subDays(31), 'processed'), $this->webhook(now()->subDays(40), 'dead'),
            $this->webhook(now()->subDays(45), 'processed')];
        $keptWebhooks = [$this->webhook(now()->subDays(31), 'received'), $this->webhook(now()->subDays(5), 'processed')];

        // whmcs_events: payload stripped after 90 days for finished events.
        $strip = $this->event($inst, now()->subDays(91), 'processed');
        $keepFailed = $this->event($inst, now()->subDays(91), 'failed');
        $keepNew = $this->event($inst, now()->subDays(10), 'processed');

        // used_nonces: 5 expired, 1 live.
        for ($i = 0; $i < 5; $i++) {
            DB::table('used_nonces')->insert(['scope' => 'api', 'installation_id' => $inst->id, 'nonce' => "n{$i}", 'expires_at' => now()->subMinutes($i + 1)]);
        }
        DB::table('used_nonces')->insert(['scope' => 'api', 'installation_id' => $inst->id, 'nonce' => 'live', 'expires_at' => now()->addMinutes(5)]);

        // media: files and rows older than a year are expired; the message stays.
        $recent = $this->makeOutboundMessage($conv, 'queued');
        File::ensureDirectoryExists($this->mediaDir.'/2025/11');
        file_put_contents($this->mediaDir.'/2025/11/old.jpg', 'x');
        file_put_contents($this->mediaDir.'/2025/11/new.jpg', 'y');
        file_put_contents(dirname($this->mediaDir).'/outside.txt', 'must survive');
        $oldMedia = $this->media($recent, now()->subDays(400), '2025/11/old.jpg');
        $evilMedia = $this->media($recent, now()->subDays(400), '../outside.txt');
        $newMedia = $this->media($recent, now()->subDays(10), '2025/11/new.jpg');

        // messages: older than 3 years go, with their media and status events; unsent ones never.
        $ancient = $this->agedMessage($conv, 'accepted', now()->subYears(3)->subDay());
        $ancientMedia = $this->media($ancient, now()->subYears(3)->subDay(), null);
        DB::table('message_status_events')->insert(['message_id' => $ancient->id, 'wamid' => 'wamid.OLD', 'status' => 'delivered',
            'occurred_at' => now()->subYears(3), 'webhook_event_id' => 1]);
        $ancientQueued = $this->agedMessage($conv, 'queued', now()->subYears(4));

        // audit_logs: 2 years.
        DB::table('audit_logs')->insert([['action' => 'old', 'created_at' => now()->subYears(2)->subDay()], ['action' => 'new', 'created_at' => now()->subYear()]]);

        $result = (new Pruner(batchSize: 2, sleepMs: 0))->prune();

        $this->assertSame(3, $result['webhook_events']);
        $this->assertSame(0, DB::table('webhook_events')->whereIn('id', $oldWebhooks)->count());
        $this->assertSame(2, DB::table('webhook_events')->whereIn('id', $keptWebhooks)->count());

        $this->assertSame(1, $result['whmcs_event_payloads']);
        $this->assertSame([], json_decode(DB::table('whmcs_events')->where('id', $strip)->value('payload'), true));
        $this->assertNotSame([], json_decode(DB::table('whmcs_events')->where('id', $keepFailed)->value('payload'), true));
        $this->assertNotSame([], json_decode(DB::table('whmcs_events')->where('id', $keepNew)->value('payload'), true));

        $this->assertSame(5, $result['used_nonces']);
        $this->assertSame(['live'], DB::table('used_nonces')->pluck('nonce')->all());

        $this->assertSame(3, $result['media_expired'], 'old.jpg, the unsafe path and the 3-year-old message\'s media');
        $this->assertFileDoesNotExist($this->mediaDir.'/2025/11/old.jpg');
        $this->assertFileExists($this->mediaDir.'/2025/11/new.jpg');
        $this->assertFileExists(dirname($this->mediaDir).'/outside.txt', 'paths outside the media root are never deleted');
        $this->assertSame('expired', DB::table('media')->where('id', $oldMedia)->value('status'));
        $this->assertNull(DB::table('media')->where('id', $oldMedia)->value('storage_path'));
        $this->assertSame('expired', DB::table('media')->where('id', $evilMedia)->value('status'));
        $this->assertSame('stored', DB::table('media')->where('id', $newMedia)->value('status'));
        $this->assertTrue(Message::query()->whereKey($recent->id)->exists());

        $this->assertSame(1, $result['messages']);
        $this->assertFalse(Message::query()->whereKey($ancient->id)->exists());
        $this->assertFalse(DB::table('media')->where('id', $ancientMedia)->exists());
        $this->assertSame(0, DB::table('message_status_events')->where('message_id', $ancient->id)->count());
        $this->assertTrue(Message::query()->whereKey($ancientQueued->id)->exists());

        $this->assertSame(1, $result['audit_logs']);
        $this->assertSame(['new'], DB::table('audit_logs')->pluck('action')->all());
        $this->assertGreaterThan(6, $result['batches'], 'batch size 2 forces several batches');
    }

    public function test_prune_command_records_its_run(): void
    {
        $this->artisan('wagw:prune')->assertExitCode(0);

        $status = SystemStatus::query()->find(PruneCommand::STATUS_KEY)->value;
        $this->assertTrue($status['ok']);
        $this->assertArrayHasKey('webhook_events', $status);
    }

    public function test_backup_and_prune_are_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events());
        $find = fn (string $needle) => $events->first(fn ($e) => str_ends_with((string) $e->command, $needle));

        $this->assertSame('30 2 * * *', $find('wagw:backup')?->expression);
        $this->assertSame('30 3 * * *', $find('wagw:prune')?->expression);
        $this->assertSame('0 4 * * 0', $find('wagw:backup --media')?->expression);
    }

    // ---------------------------------------------------------------- replay

    public function test_replay_skips_events_whose_messages_meta_already_accepted(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $dumpTime = '2026-12-16 02:30:00';
        $inst = $this->makeInstallation();
        $conv = $this->makeConversation($inst);

        // Restored from the dump as queued, but sent at 02:31 before the crash: Meta redelivers its statuses.
        $sentEvent = $this->event($inst, Carbon::parse('2026-12-16 02:00:00'), 'processed');
        $restoredQueued = $this->eventMessage($conv, $sentEvent, 'queued');
        $restoredDeferred = $this->eventMessage($conv, null, 'deferred');
        $restoredUnknown = $this->eventMessage($conv, null, 'unknown');
        $neverSent = $this->eventMessage($conv, null, 'queued');
        $metaFailed = $this->eventMessage($conv, null, 'queued');
        $this->statusWebhook(now()->subHour(), [
            ['id' => 'wamid.A', 'status' => 'delivered', 'timestamp' => (string) Carbon::parse('2026-12-16 02:32:00')->timestamp, 'biz_opaque_callback_data' => $restoredQueued->uuid],
            ['id' => 'wamid.A', 'status' => 'sent', 'timestamp' => (string) Carbon::parse('2026-12-16 02:31:00')->timestamp, 'biz_opaque_callback_data' => $restoredQueued->uuid],
            ['id' => 'wamid.B', 'status' => 'read', 'timestamp' => (string) now()->subHours(2)->timestamp, 'biz_opaque_callback_data' => $restoredDeferred->uuid],
            ['id' => 'wamid.C', 'status' => 'sent', 'timestamp' => (string) now()->subHours(2)->timestamp, 'biz_opaque_callback_data' => $restoredUnknown->uuid],
            ['id' => 'wamid.D', 'status' => 'failed', 'timestamp' => (string) now()->subHours(2)->timestamp, 'biz_opaque_callback_data' => $metaFailed->uuid],
        ]);
        // A webhook from before the dump is not evidence for this restore.
        $staleProof = $this->eventMessage($conv, null, 'queued');
        $this->statusWebhook(Carbon::parse('2026-12-16 01:00:00'), [
            ['id' => 'wamid.E', 'status' => 'sent', 'timestamp' => '1765846800', 'biz_opaque_callback_data' => $staleProof->uuid],
        ]);

        // Events since the dump: one failed with its message accepted (skip), one dead without (re-open).
        $failedButSent = $this->event($inst, Carbon::parse('2026-12-16 03:00:00'), 'failed');
        $this->eventMessage($conv, $failedButSent, 'queued', resolvedWamid: 'wamid.F');
        $deadEvent = $this->event($inst, Carbon::parse('2026-12-16 04:00:00'), 'dead');
        $oldFailed = $this->event($inst, Carbon::parse('2026-12-15 20:00:00'), 'failed');

        $this->artisan('wagw:replay', ['--from' => $dumpTime])->assertExitCode(0);

        $restoredQueued->refresh();
        $this->assertSame('accepted', $restoredQueued->status);
        $this->assertSame('wamid.A', $restoredQueued->wamid);
        $this->assertSame('2026-12-16 02:31:00', $restoredQueued->accepted_at->format('Y-m-d H:i:s'), 'earliest evidence wins');
        $this->assertSame('accepted', $restoredDeferred->refresh()->status);
        $this->assertSame('accepted', $restoredUnknown->refresh()->status);
        $this->assertSame('wamid.C', $restoredUnknown->wamid);
        $this->assertSame('queued', $neverSent->refresh()->status, 'no evidence: the runner will send it');
        $this->assertSame('queued', $metaFailed->refresh()->status, 'a failed status is not proof of acceptance');
        $this->assertSame('queued', $staleProof->refresh()->status);

        $this->assertSame('failed', DB::table('whmcs_events')->where('id', $failedButSent)->value('status'), 'skipped: its message was accepted');
        $dead = DB::table('whmcs_events')->where('id', $deadEvent)->first();
        $this->assertSame('received', $dead->status);
        $this->assertSame(0, (int) $dead->attempts);
        $this->assertSame('failed', DB::table('whmcs_events')->where('id', $oldFailed)->value('status'), 'outside the window');

        $status = SystemStatus::query()->find(ReplayCommand::STATUS_KEY)->value;
        $this->assertSame(3, $status['messages_resolved']);
        $this->assertSame(1, $status['events_skipped_accepted']);
        $this->assertSame(1, $status['events_requeued']);
    }

    public function test_replay_dry_run_changes_nothing(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $inst = $this->makeInstallation();
        $conv = $this->makeConversation($inst);
        $message = $this->eventMessage($conv, null, 'queued');
        $this->statusWebhook(now()->subHour(), [['id' => 'wamid.X', 'status' => 'sent', 'timestamp' => (string) now()->subHour()->timestamp, 'biz_opaque_callback_data' => $message->uuid]]);
        $dead = $this->event($inst, now()->subHour(), 'dead');

        $this->artisan('wagw:replay', ['--from' => '2026-12-16 02:30:00', '--dry-run' => true])
            ->expectsOutputToContain('messages_resolved: 1')
            ->expectsOutputToContain('events_requeued: 1')
            ->assertExitCode(0);

        $this->assertSame('queued', $message->refresh()->status);
        $this->assertSame('dead', DB::table('whmcs_events')->where('id', $dead)->value('status'));
        $this->assertNull(SystemStatus::query()->find(ReplayCommand::STATUS_KEY));
    }

    public function test_replay_refuses_to_run_alongside_the_runner_or_without_from(): void
    {
        $this->artisan('wagw:replay')->assertExitCode(2);
        $this->artisan('wagw:replay', ['--from' => 'not a date'])->assertExitCode(2);
        $this->artisan('wagw:replay', ['--from' => now()->addDay()->toDateTimeString()])->assertExitCode(2);

        $lock = Cache::lock(RunCommand::LOCK_NAME, 60);
        $this->assertTrue($lock->get());
        $this->artisan('wagw:replay', ['--from' => now()->subHour()->toDateTimeString()])->assertExitCode(1);
        $lock->release();

        $this->artisan('wagw:replay', ['--from' => now()->subHour()->toDateTimeString()])->assertExitCode(0);
    }

    public function test_pruning_an_old_message_deletes_its_media_file_after_the_rows(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 03:30:00'));
        $conv = $this->makeConversation($this->makeInstallation());
        $ancient = $this->agedMessage($conv, 'read', now()->subYears(3)->subDay());
        File::ensureDirectoryExists($this->mediaDir.'/2023');
        file_put_contents($this->mediaDir.'/2023/ancient.jpg', 'z');
        // Recent media row (not expired by the 1-year rule), so only the message prune touches it.
        $mediaId = $this->media($ancient, now()->subDays(10), '2023/ancient.jpg');

        $result = (new Pruner(batchSize: 10, sleepMs: 0))->prune();

        $this->assertSame(1, $result['messages']);
        $this->assertFalse(DB::table('media')->where('id', $mediaId)->exists());
        $this->assertFileDoesNotExist($this->mediaDir.'/2023/ancient.jpg');
    }

    public function test_restore_drill_and_disaster_replay_are_documented(): void
    {
        $runbook = base_path('../docs/runbooks/restore-drill.md');
        $this->assertFileExists($runbook);
        $text = (string) file_get_contents($runbook);

        foreach (['wagw:backup --decrypt', 'openssl enc -d -aes-256-cbc -pbkdf2', 'wagw:doctor', 'five conversations',
            'RTO', 'wagw:replay --from', '--dry-run', 'WAGW_BACKUP_PASSPHRASE'] as $needle) {
            $this->assertStringContainsString($needle, $text, "the runbook must cover: {$needle}");
        }
    }

    // ---------------------------------------------------------------- helpers

    /** @return resource */
    private function stream(string $data)
    {
        $s = fopen('php://temp', 'w+b');
        fwrite($s, $data);
        rewind($s);

        return $s;
    }

    /** @return list<string> */
    private function listDir(): array
    {
        if (! is_dir($this->dir)) {
            return [];
        }

        return array_values(array_diff(scandir($this->dir), ['.', '..']));
    }

    /** @return list<string> */
    private function mediaArchives(): array
    {
        $files = array_values(array_filter($this->listDir(), fn ($f) => str_starts_with($f, BackupService::MEDIA_PREFIX)));
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private function tarEntries(string $archive): array
    {
        $tar = $this->dir.'/check-'.Str::random(6).'.tar';
        BackupEncryptor::decryptFile($this->dir.'/'.$archive, $tar, self::PASSPHRASE);
        $entries = [];
        foreach (new \RecursiveIteratorIterator(new PharData($tar)) as $file) {
            $entries[] = str_replace('\\', '/', substr($file->getPathname(), strlen('phar://'.$tar) + 1));
        }
        sort($entries);

        return $entries;
    }

    private function webhook(Carbon $receivedAt, string $status, array $payload = ['object' => 'test']): int
    {
        return DB::table('webhook_events')->insertGetId([
            'payload_sha256' => hash('sha256', Str::random(16)),
            'payload' => json_encode($payload),
            'status' => $status,
            'next_attempt_at' => $receivedAt,
            'received_at' => $receivedAt,
        ]);
    }

    /** @param list<array<string, string>> $statuses */
    private function statusWebhook(Carbon $receivedAt, array $statuses): int
    {
        return $this->webhook($receivedAt, 'received', ['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => '100000000000001',
            'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'statuses' => $statuses]]],
        ]]]);
    }

    private function event($inst, Carbon $at, string $status): int
    {
        return DB::table('whmcs_events')->insertGetId([
            'installation_id' => $inst->id,
            'event_key' => (string) Str::ulid(),
            'event_type' => 'invoice.created',
            'schema_version' => 1,
            'occurred_at' => $at,
            'payload' => json_encode(['invoice_id' => 1]),
            'status' => $status,
            'attempts' => in_array($status, ['failed', 'dead'], true) ? 5 : 1,
            'next_attempt_at' => $at,
            'received_at' => $at,
        ]);
    }

    private function eventMessage(Conversation $conv, ?int $eventId, string $status, ?string $resolvedWamid = null): Message
    {
        $message = $this->makeOutboundMessage($conv, in_array($status, ['queued', 'deferred'], true) ? $status : 'queued');
        $updates = ['whmcs_event_id' => $eventId];
        if ($status === 'unknown') {
            $updates += ['status' => 'unknown', 'status_rank' => 1];
        }
        if ($resolvedWamid !== null) {
            $updates += ['status' => 'accepted', 'status_rank' => 2, 'wamid' => $resolvedWamid, 'accepted_at' => now()];
        }
        DB::table('messages')->where('id', $message->id)->update($updates);

        return $message->refresh();
    }

    private function agedMessage(Conversation $conv, string $status, Carbon $createdAt): Message
    {
        $message = $this->makeOutboundMessage($conv, 'queued');
        DB::table('messages')->where('id', $message->id)->update(['status' => $status,
            'status_rank' => $status === 'accepted' ? 2 : 0, 'created_at' => $createdAt, 'updated_at' => $createdAt]);

        return $message->refresh();
    }

    private function media(Message $message, Carbon $createdAt, ?string $path): int
    {
        return DB::table('media')->insertGetId([
            'message_id' => $message->id,
            'meta_media_id' => (string) Str::ulid(),
            'storage_path' => $path,
            'status' => 'stored',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
