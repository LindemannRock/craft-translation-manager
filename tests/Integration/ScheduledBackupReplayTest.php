<?php
/**
 * Translation Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\translationmanager\tests\Integration;

use Craft;
use craft\db\Query;
use craft\helpers\FileHelper;
use lindemannrock\translationmanager\records\TranslationRecord;
use lindemannrock\translationmanager\services\ScheduledBackupScheduler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Replay the scheduler's serialized row through independent Craft database workers.
 *
 * @since 5.37.1
 */
final class ScheduledBackupReplayTest extends TestCase
{
    #[DataProvider('workerBoundaries')]
    public function testReplayPreservesPublishedContentsAndAdvancesTheSchedule(string $boundary, string $storage, bool $empty = false): void
    {
        // A fresh connection sees the disposable project's permanent queue behind PHPUnit's temporary queue.
        $db = clone Craft::$app->getDb();
        $jobs = (new Query())->from('{{%queue}}')->where(['like', 'job', ScheduledBackupScheduler::RECURRING_OWNER]);
        self::assertFalse($jobs->exists($db));
        $directory = Craft::getAlias('@storage') . '/backup-replay-' . bin2hex(random_bytes(8));
        $backupRoot = $storage === 'volume' ? $directory . '/assets/customer/translation-manager/backups' : $directory;
        $catalog = TranslationRecord::tableName();
        $rows = (new Query())->from($catalog)->where(['source' => 'Translation Manager disposable fixture source'])->orderBy('id')->all($db);
        self::assertCount(3, $rows);
        self::assertSame(3, (int)(new Query())->from($catalog)->count('*', $db));
        $ids = ['id' => array_column($rows, 'id')];
        $workers = [];
        try {
            FileHelper::createDirectory($directory . '/generated/en');
            FileHelper::createDirectory($directory . '/assets/customer');
            $generated = $directory . '/generated/en/messages.php';
            file_put_contents($generated, "<?php return ['label' => 'first'];");
            $db->createCommand()->update($catalog, ['translation' => 'first'], $ids)->execute();
            $db->createCommand()->update($catalog, ['context' => 'formie.form.fixture'], ['id' => $rows[0]['id']])->execute();
            foreach ([$boundary, 'replay', 'next'] as $mode) {
                $input = new InputStream();
                $worker = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Project/backup-worker.php', $directory, $mode, $storage]);
                $workers[] = [$worker, $input];
                $worker->setInput($input);
                $worker->start();
                $this->awaitOutput($worker, "ready\n");
            }
            [[$first, $firstInput], [$replay, $replayInput], [$next, $nextInput]] = $workers;
            $firstInput->write("admit\n");
            if ($boundary === 'overlap') {
                $this->awaitOutput($first, "published\n");
            } else {
                self::assertSame(75, $first->wait(), $first->getErrorOutput() . $first->getOutput());
            }
            self::assertSame(1, preg_match('/reserved (\d+) 1/', $first->getOutput(), $match));
            $id = $match[1];
            $pending = (clone $jobs)->andWhere(['timeUpdated' => null, 'fail' => false]);
            self::assertSame($boundary === 'after-successor' ? 1 : 0, (int)$pending->count('*', $db));
            $published = !in_array($boundary, ['before-publication', 'partial-promotion'], true);
            if ($boundary === 'partial-promotion') {
                self::assertCount(1, glob($backupRoot . '/scheduled/*/metadata.json'));
                self::assertSame([], glob($backupRoot . '/scheduled/*/php-files/*.php'));
                $original = [];
            } else {
                $original = $this->snapshots($backupRoot, $published ? ['first'] : []);
            }
            self::assertCount($published && $boundary !== 'complete-with-stage' ? 0 : 1, glob($backupRoot . '/scheduled/.*.staging-*'));
            file_put_contents($generated, "<?php return ['label' => 'second'];");
            if ($empty) {
                $db->createCommand()->delete($catalog, $ids)->execute();
            } else {
                $db->createCommand()->update($catalog, ['translation' => 'second'], $ids)->execute();
            }
            $replayInput->write("$id\n");
            if ($boundary === 'overlap') {
                $this->awaitOutput($replay, "reserved $id 2\n");
                $firstInput->write("continue\n");
                self::assertSame(0, $first->wait(), $first->getErrorOutput());
            }
            self::assertSame(0, $replay->wait(), $replay->getErrorOutput() . $replay->getOutput());
            self::assertStringContainsString("reserved $id 2\n", $replay->getOutput());
            self::assertSame(1, (int)$pending->count('*', $db));
            self::assertSame(1, (int)$jobs->count('*', $db));
            $expected = $published ? ['first'] : ($empty ? [] : ['second']);
            $after = $this->snapshots($backupRoot, $expected);
            if ($published) {
                self::assertSame($original, $after);
            }
            self::assertSame([], glob($backupRoot . '/scheduled/.*.staging-*'));
            if ($empty) {
                foreach ($rows as $row) {
                    $row['translation'] = 'second';
                    if ($row['id'] === $rows[0]['id']) {
                        $row['context'] = 'formie.form.fixture';
                    }
                    $db->createCommand()->insert($catalog, $row)->execute();
                }
            }
            $nextId = (string)(clone $pending)->select('id')->scalar($db);
            self::assertNotSame($id, $nextId);
            $nextInput->write("$nextId\n");
            self::assertSame(0, $next->wait(), $next->getErrorOutput());
            $expected[] = 'second';
            $this->snapshots($backupRoot, $expected);
            self::assertSame(1, (int)$pending->count('*', $db));
        } finally {
            foreach ($workers as [$worker, $input]) {
                $worker->stop(0);
                $input->close();
            }
            $db->createCommand()->delete('{{%queue}}', ['id' => (clone $jobs)->select('id')->column($db)])->execute();
            $db->createCommand()->delete($catalog, $ids)->execute();
            foreach ($rows as $row) {
                $db->createCommand()->insert($catalog, $row)->execute();
            }
            FileHelper::removeDirectory($directory);
            self::assertFalse($jobs->exists($db));
            self::assertDirectoryDoesNotExist($directory);
            self::assertSame($rows, (new Query())->from($catalog)->where($ids)->orderBy('id')->all($db));
            $db->close();
        }
    }

    public static function workerBoundaries(): iterable
    {
        foreach (['local', 'volume'] as $storage) {
            foreach (['after-publication', 'before-publication', 'after-successor', 'overlap'] as $boundary) {
                yield "$storage $boundary" => [$boundary, $storage];
            }
            yield "$storage empty before publication" => ['before-publication', $storage, true];
            yield "$storage empty after publication" => ['after-publication', $storage, true];
        }
        yield 'queued before deployment' => ['legacy', 'local'];
        yield 'complete volume before staging cleanup' => ['complete-with-stage', 'volume', true];
        yield 'partial volume promotion' => ['partial-promotion', 'volume'];
        yield 'empty after partial volume promotion' => ['partial-promotion', 'volume', true];
    }

    private function awaitOutput(Process $worker, string $message): void
    {
        self::assertTrue($worker->waitUntil(static fn(string $type, string $output): bool => str_contains($output, $message)), $worker->getErrorOutput() . $worker->getOutput());
    }

    /** @param list<string> $expected @return array<string, array<string, string>> */
    private function snapshots(string $directory, array $expected): array
    {
        $snapshots = [];
        $translations = [];
        foreach (glob($directory . '/scheduled/*', GLOB_ONLYDIR) as $path) {
            $files = [];
            foreach (FileHelper::findFiles($path) as $file) {
                $files[substr($file, strlen($path) + 1)] = (string)file_get_contents($file);
            }
            $metadata = json_decode($files['metadata.json'], true, flags: JSON_THROW_ON_ERROR);
            $formie = $files['formie-translations.json'];
            $site = $files['site-translations.json'];
            $rows = array_merge(json_decode($formie, true, flags: JSON_THROW_ON_ERROR), json_decode($site, true, flags: JSON_THROW_ON_ERROR));
            self::assertCount(3, $rows);
            self::assertSame(3, $metadata['translationCount']);
            self::assertSame('scheduled', $metadata['reason']);
            self::assertSame(hash('sha256', $formie . $site), $metadata['checksum']);
            $values = array_unique(array_column($rows, 'translation'));
            self::assertCount(1, $values);
            $value = reset($values);
            self::assertSame("<?php return ['label' => '$value'];", $files['php-files/en_messages.php']);
            $translations[] = $value;
            $snapshots[$path] = $files;
        }
        sort($translations);
        sort($expected);
        self::assertSame($expected, $translations);
        return $snapshots;
    }
}
